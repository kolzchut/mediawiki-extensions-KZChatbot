<?php

namespace MediaWiki\Extension\KZChatbot;

use JsonException;
use LogicException;
use MediaWiki\Extension\ChatbotRagContent\ChatbotRagContent;
use MediaWiki\MediaWikiServices;
use MediaWiki\Rest\Handler;
use MediaWiki\Rest\HttpException;
use MWException;
use RequestContext;
use Throwable;
use Title;
use Wikimedia\ParamValidator\ParamValidator;
use Wikimedia\Rdbms\DBReadOnlyError;

class ApiKZChatbotSubmitQuestion extends Handler {

	/**
	 * HTTP status for a question refused because the wiki is read-only.
	 *
	 * 503 would be the textbook code for a maintenance window, but the React
	 * client shows the server's message only for a 4xx, and replaces anything
	 * else with its own general error. The reader should see why the question
	 * failed, so this is 423 Locked, which matches MediaWiki's own wording for a
	 * read-only wiki ("the database is locked").
	 */
	private const READ_ONLY_STATUS = 423;

	/**
	 * @var string The UUID associated with the user.
	 */
	private string $uuid;

	/**
	 * @var string The question to be submitted to the RAG backend.
	 */
	private string $question;

	/**
	 * @var string currently the referring page
	 */
	private string $referrer;

	/**
	 * @var string The continuous-conversation thread id (uuid-prefixed).
	 */
	private $threadId;

	/**
	 * Pass user question to RAG backend, checking first that user hasn't exceeded daily limit.
	 * Return answer from RAG backend.
	 *
	 * Acts as this endpoint's error boundary. An uncaught Throwable here would be
	 * turned by MediaWiki's REST layer into a 500 whose body reads
	 * `Error: exception of type <Class>` (core's wording when
	 * $wgShowExceptionDetails is false), and the React client renders the response
	 * message verbatim into the chat window — so a PHP bug reaches the reader as
	 * an English class name. Everything unexpected is therefore logged on our own
	 * channel and re-thrown as the operator-authored `general_error` slug.
	 *
	 * @return array
	 * @throws HttpException
	 * @throws MWException
	 */
	public function execute(): array {
		try {
			return $this->answerQuestion();
		} catch ( HttpException $e ) {
			// Deliberate: the message is an operator-authored slug, meant for the
			// reader (daily limit, banned word, character limit, read-only, general error).
			throw $e;
		} catch ( DBReadOnlyError $e ) {
			// The wiki went read-only after answerQuestion() checked. Counting the
			// question is the write that threw. It runs before the RAG call, so no
			// answer was thrown away, and the reader can be told why.
			KZChatbot::getLogger()->warning(
				'Chatbot question refused: the wiki became read-only mid-request',
				[ 'exception' => $e ]
			);
			throw $this->readOnlyException();
		} catch ( Throwable $e ) {
			KZChatbot::getLogger()->error(
				'Unhandled error answering a chatbot question: {exception_class}: {exception_message}',
				[
					'exception' => $e,
					'exception_class' => get_class( $e ),
					'exception_message' => $e->getMessage(),
				]
			);
			throw new HttpException( $this->generalErrorMessage(), 500 );
		}
	}

	/**
	 * The reader-facing refusal for a question asked while the wiki is read-only.
	 *
	 * @return HttpException
	 */
	private function readOnlyException(): HttpException {
		return new HttpException( $this->reliableSlug( 'read_only' ), self::READ_ONLY_STATUS );
	}

	/**
	 * The reader-facing text for an error we did not plan for.
	 *
	 * @return string
	 */
	private function generalErrorMessage(): string {
		return $this->reliableSlug( 'general_error' );
	}

	/**
	 * A slug's text, for the error paths.
	 *
	 * Deliberately does not trust the database. `Slugs::getSlug()` reads
	 * `kzchatbot_text` and the general settings, so on the one fault most likely
	 * to reach the catch-all above — a database failure — looking the slug up
	 * would throw a second time, escape execute(), and hand the reader the raw
	 * `Error: exception of type DBQueryError` this boundary exists to prevent.
	 * `Slugs::getDefaultSlugs()` is a compiled-in array, so it always answers.
	 *
	 * @param string $slugName A key of Slugs::getDefaultSlugs()
	 * @return string
	 */
	private function reliableSlug( string $slugName ): string {
		try {
			$slug = Slugs::getSlug( $slugName );
			if ( is_string( $slug ) && $slug !== '' ) {
				return $slug;
			}
		} catch ( Throwable $e ) {
			// Log rather than fall through in silence. This helper is reached on
			// paths that previously let the fault escape to the catch-all in
			// execute(), which logged it; swallowing it here would trade a
			// reader-facing bug for an invisible operator-facing one, and a
			// failing slug lookup means the database is in trouble.
			KZChatbot::getLogger()->warning(
				'{slug} slug lookup failed; using the compiled-in default',
				[ 'exception' => $e, 'slug' => $slugName ]
			);
		}

		return Slugs::getDefaultSlugs()[$slugName];
	}

	/**
	 * @return array
	 * @throws HttpException
	 * @throws MWException
	 */
	private function answerQuestion(): array {
		// Each question is counted against the reader's daily limit, a write to
		// kzchatbot_users, so none can be answered while the wiki is read-only.
		// Refuse up front: before the RAG call, and with a message the reader sees.
		if ( KZChatbot::isReadOnly() ) {
			throw $this->readOnlyException();
		}

		$body = $this->getValidatedBody();
		if ( !is_array( $body ) ) {
			// validate() always leaves an array here, built from
			// getBodyParamSettings(); null means it was never called.
			throw new LogicException( 'The request body was not validated' );
		}
		$this->uuid = $body['uuid'];
		$this->validateUser();
		$this->question = $body['query'];
		$this->referrer = $body['referrer'];
		$this->threadId = $this->resolveThreadId( $body['thread_id'] ?? '' );

		$questionCharacterLimit = KZChatbot::getGeneralSettings()['question_character_limit'];
		if ( mb_strlen( $this->question ) > $questionCharacterLimit ) {
			// A known slug name, and kzcbt_text is NOT NULL, so this is never null.
			throw new HttpException( (string)Slugs::getSlug( 'question_character_limit' ), 413 );
		}
		$bannedWords = BannedWord::getAll();
		foreach ( $bannedWords as $word ) {
			$pattern = (string)$word->getPattern();
			if ( $pattern === '' ) {
				continue;
			}
			// A pattern starting with '/' is a delimited regex (validated on save).
			// Any other value is a literal word; quote it into a regex so a plain or
			// multibyte word isn't misread as a delimiter/modifier (which 500'd before).
			$regex = $pattern[0] === '/'
				? $pattern . 'u'
				: '/' . preg_quote( $pattern, '/' ) . '/u';
			if ( preg_match( $regex, $this->question ) === 1 ) {
				$message = $word->getReplyMessage() ?: Slugs::getSlug( 'banned_word_found' );
				throw new HttpException( $message, 403 );
			}
		}
		$answer = $this->generateAnswer();
		if ( $answer['llmResult'] === null ) {
			// The question is reader content and can carry personal details, so
			// it is never logged (#94). Its length, the thread id (which starts
			// with the reader's uuid) and the RAG's conversation id are enough to
			// find the exchange.
			KZChatbot::getLogger()->error(
				'RAG backend returned no answer: thread {thread_id}, conversation {conversation_id}, '
					. 'question length {question_length}, {doc_count} docs',
				[
					'thread_id' => $answer['threadId'],
					'conversation_id' => $answer['conversationId'],
					'question_length' => mb_strlen( $this->question ),
					'doc_count' => count( $answer['docs'] ),
				]
			);
			throw new HttpException( $this->generalErrorMessage(), 500 );
		}
		return $answer;
	}

	/**
	 * @return array
	 * @throws HttpException
	 * @throws MWException
	 */
	private function generateAnswer(): array {
		$config = MediaWikiServices::getInstance()->getConfigFactory()->makeConfig( 'KZChatbot' );
		$question = $this->question;
		$uuid = $this->uuid;
		KZChatbot::useQuestion( $uuid );
		$apiUrl = $config->get( 'KZChatbotLlmApiUrl' ) . '/search';
		$params = [
			'query' => $question,
			'asked_from' => $this->referrer,
			// Continuous conversation: the RAG keys its Redis session on thread_id
			// and echoes it back for the client to carry on subsequent turns.
			'thread_id' => $this->threadId,
			// Mirror the React client: no debug payload, snippet-level context only.
			// execution_flags is omitted so the RAG applies its all-enabled default.
			'include_debug_data' => false,
			'send_complete_pages_to_llm' => false,
		];

		$sendPageId = $config->get( 'KZChatbotSendPageId' );
		if ( $sendPageId ) {
			$relevantPageId = $this->getRelevantPageId();
			if ( $relevantPageId !== null ) {
				$params['page_id'] = strval( $relevantPageId );
			}
		}

		// The LLM judge + answer can exceed core's default HTTP timeout, so allow
		// more, but never past the edge's own limit (see BackendTimeouts); and
		// fail fast when the backend cannot be reached at all.
		$timeout = BackendTimeouts::total( $config->get( 'KZChatbotLlmApiTimeout' ) );
		$httpRequestFactory = MediaWikiServices::getInstance()->getHttpRequestFactory();
		$req = $httpRequestFactory->create( $apiUrl, [
			'method' => 'POST',
			'postData' => json_encode( $params ),
			'timeout' => $timeout,
			'connectTimeout' => BackendTimeouts::connect(
				$config->get( 'KZChatbotLlmApiConnectTimeout' ), $timeout
			),
			'originalRequest' => RequestContext::getMain()->getRequest(),
		], __METHOD__ );
		$req->setHeader( 'Content-Type', 'application/json' );
		$req->setHeader( 'X-Forwarded-For', RequestContext::getMain()->getRequest()->getIP() );

		$status = $req->execute();
		$rawBody = (string)$req->getContent();
		// Neither failure log carries the response body, only a description of
		// it (see describeBackendBody()): the body can echo the reader's question.
		if ( !$status->isOK() ) {
			KZChatbot::getLogger()->error(
				'RAG backend request failed (HTTP {code}): {errors}; body: {body}',
				[
					'code' => $req->getStatus(),
					// Message keys only, as on the rating route: the status's
					// text carries what the HTTP client was given, which is not
					// ours to log.
					'errors' => array_map(
						static fn ( $message ) => $message->getKey(),
						$status->getMessages()
					),
				] + self::describeBackendBody( $rawBody )
			);
			throw new HttpException( $this->generalErrorMessage(), 500 );
		}

		// Guard against an unparseable body so a malformed RAG response is logged
		// to the KZChatbot channel rather than escaping as an uncaught error.
		$response = json_decode( $rawBody );
		if ( !is_object( $response ) ) {
			KZChatbot::getLogger()->error(
				'RAG backend returned an unparseable response (HTTP {code}); body: {body}',
				[ 'code' => $req->getStatus() ] + self::describeBackendBody( $rawBody )
			);
			throw new HttpException( $this->generalErrorMessage(), 500 );
		}

		$rawDocs = is_array( $response->docs ?? null ) ? $response->docs : [];
		$docs = self::normaliseDocs( $rawDocs );

		// Check config to determine behavior when no links are found
		$replaceAnswerWhenNoLinks = $config->get( 'KZChatbotReplaceAnswerWhenNoLinks' );
		$answer = ( $replaceAnswerWhenNoLinks && !$docs )
			? Slugs::getSlug( 'returning_links_empty' )
			: ( $response->llm_answer ?? null );

		return [
			'llmResult' => $answer,
			'docs' => $docs,
			'conversationId' => $response->conversation_id ?? null,
			// Echo the thread id so the client carries it on subsequent turns.
			'threadId' => $response->thread_id ?? $this->threadId,
		];
	}

	/** Most validation errors, and top-level keys, that a log line describes. */
	private const BODY_DESCRIPTION_LIMIT = 10;

	/**
	 * What the log may say about a RAG backend response body: never the body.
	 *
	 * A validation error (FastAPI's 422) echoes the request it refused, and that
	 * request carries the reader's question, which can hold personal details and
	 * is never logged (#94, kolzchut/kz-infrastructure#2900). So this keeps the
	 * body's length and kind and, for a JSON object, its top-level keys and each
	 * validation error's type and field path (`detail[].type` and `.loc`). Those
	 * name the backend's schema, not anything the reader wrote. Free-text fields
	 * (`msg`, `input`, a string `detail`) are left out, and a key, type or path
	 * part that does not look like an identifier is logged as `?`.
	 *
	 * @param string $rawBody The response body as received
	 * @return array Log context: body (a one-line summary), body_length (bytes),
	 *  body_kind, body_keys (string[]) and body_errors (string[], `type@loc`)
	 */
	public static function describeBackendBody( string $rawBody ): array {
		$keys = [];
		$errors = [];
		if ( trim( $rawBody ) === '' ) {
			$kind = 'empty';
		} else {
			try {
				$decoded = json_decode( $rawBody, false, 512, JSON_THROW_ON_ERROR );
				$kind = 'JSON ' . ( is_object( $decoded ) ? 'object' : get_debug_type( $decoded ) );
			} catch ( JsonException ) {
				$decoded = null;
				$kind = 'not JSON';
			}
			if ( is_object( $decoded ) ) {
				$keys = array_map(
					[ self::class, 'logSafeToken' ],
					array_slice( array_keys( get_object_vars( $decoded ) ), 0, self::BODY_DESCRIPTION_LIMIT )
				);
				$detail = $decoded->detail ?? null;
				$detail = is_array( $detail ) ? array_slice( $detail, 0, self::BODY_DESCRIPTION_LIMIT ) : [];
				foreach ( $detail as $error ) {
					if ( !is_object( $error ) ) {
						continue;
					}
					$loc = is_array( $error->loc ?? null ) ? $error->loc : [];
					$errors[] = self::logSafeToken( $error->type ?? null ) . '@'
						. implode( '.', array_map( [ self::class, 'logSafeToken' ], $loc ) );
				}
			}
		}

		$summary = strlen( $rawBody ) . ' bytes, ' . $kind;
		if ( $keys ) {
			$summary .= '; keys: ' . implode( ', ', $keys );
		}
		if ( $errors ) {
			$summary .= '; errors: ' . implode( ', ', $errors );
		}
		return [
			'body' => $summary,
			'body_length' => strlen( $rawBody ),
			'body_kind' => $kind,
			'body_keys' => $keys,
			'body_errors' => $errors,
		];
	}

	/**
	 * A schema name as it may be logged: an integer (a list index in a
	 * validation error's path), or a string that looks like an identifier.
	 * Anything else might be text the reader wrote, and becomes `?`.
	 *
	 * @param mixed $value
	 * @return string
	 */
	private static function logSafeToken( $value ): string {
		if ( is_int( $value ) ) {
			return (string)$value;
		}
		if ( is_string( $value ) && preg_match( '/^[A-Za-z_][A-Za-z0-9_.-]{0,63}$/D', $value ) ) {
			return $value;
		}
		return '?';
	}

	/**
	 * The answer's source documents as the client renders them: a title and a
	 * link. Each is shown as a link, so a document whose url is not an
	 * absolute http(s) URL is dropped. That includes one with no url at all,
	 * which has nothing to link to.
	 *
	 * @param array $rawDocs The backend's docs, decoded as objects
	 * @return array[] List of [ 'title' => string, 'url' => string ]
	 */
	public static function normaliseDocs( array $rawDocs ): array {
		$docs = [];
		foreach ( $rawDocs as $doc ) {
			$url = is_object( $doc ) ? ( $doc->url ?? null ) : null;
			if ( !KZChatbot::isHttpUrl( $url ) ) {
				continue;
			}
			$title = $doc->title ?? '';
			$docs[] = [
				'title' => is_scalar( $title ) ? (string)$title : '',
				'url' => trim( $url, "\x00..\x20" ),
			];
		}
		return $docs;
	}

	/**
	 * Body schema. JSON-only, which is the core default for
	 * getSupportedRequestTypes(), so core answers any other Content-Type with 415.
	 *
	 * MediaWiki 1.43 rejects a request whose body carries a field not declared
	 * here (rest-extraneous-body-fields, HTTP 400) — 1.35 ignored them. The React
	 * client sends three fields this handler does not act on, so they are declared
	 * as optional and then deliberately ignored: generateAnswer() sets
	 * include_debug_data and send_complete_pages_to_llm itself and omits
	 * execution_flags, so the server — not the reader's browser — decides whether
	 * the RAG returns debug data or full pages.
	 *
	 * @return array[]
	 */
	public function getBodyParamSettings(): array {
		return [
			'query' => [
				self::PARAM_SOURCE => 'body',
				ParamValidator::PARAM_TYPE => 'string',
				ParamValidator::PARAM_REQUIRED => true,
			],
			'uuid' => [
				self::PARAM_SOURCE => 'body',
				ParamValidator::PARAM_TYPE => 'string',
				ParamValidator::PARAM_REQUIRED => true,
			],
			'referrer' => [
				self::PARAM_SOURCE => 'body',
				ParamValidator::PARAM_TYPE => 'integer',
				ParamValidator::PARAM_REQUIRED => true,
			],
			'thread_id' => [
				self::PARAM_SOURCE => 'body',
				ParamValidator::PARAM_TYPE => 'string',
				ParamValidator::PARAM_REQUIRED => false,
			],
			// Accepted from the client and ignored; see the docblock.
			'include_debug_data' => [
				self::PARAM_SOURCE => 'body',
				ParamValidator::PARAM_TYPE => 'boolean',
				ParamValidator::PARAM_REQUIRED => false,
			],
			'send_complete_pages_to_llm' => [
				self::PARAM_SOURCE => 'body',
				ParamValidator::PARAM_TYPE => 'boolean',
				ParamValidator::PARAM_REQUIRED => false,
			],
			'execution_flags' => [
				self::PARAM_SOURCE => 'body',
				ParamValidator::PARAM_TYPE => 'array',
				ParamValidator::PARAM_REQUIRED => false,
			],
		];
	}

	/** @inheritDoc */
	public function needsWriteAccess(): bool {
		return true;
	}

	/**
	 * Validate the request parameters.
	 * @throws HttpException
	 */
	private function validateUser(): void {
		$uuid = $this->uuid;
		$userData = KZChatbot::getUserData( $uuid );
		if ( $userData === false ) {
			throw new HttpException( 'User not found', 404 );
		}

		if ( KZChatbot::getQuestionsPermitted( $uuid ) <= 0 ) {
			// A known slug name, and kzcbt_text is NOT NULL, so this is never null.
			throw new HttpException( (string)Slugs::getSlug( 'questions_daily_limit' ), 429 );
		}
	}

	/**
	 * Resolve the continuous-conversation thread id.
	 *
	 * On the first turn the client sends an empty thread id and we mint one,
	 * namespaced with the user's uuid (`uuid:random`) so the unguessable random
	 * component can't be used to attach to another user's thread. On later turns
	 * the client echoes the thread id back; we verify its uuid prefix matches the
	 * requesting user before forwarding it to the RAG.
	 *
	 * @param string $clientThreadId Thread id sent by the client ('' on first turn)
	 * @return string
	 * @throws HttpException
	 */
	private function resolveThreadId( string $clientThreadId ): string {
		if ( $clientThreadId === '' ) {
			return $this->uuid . ':' . bin2hex( random_bytes( 16 ) );
		}
		$prefix = explode( ':', $clientThreadId, 2 )[0];
		if ( $prefix !== $this->uuid ) {
			// Localized + generic on purpose: this is effectively never reachable for
			// a legitimate user, and the client renders 4xx messages verbatim.
			throw new HttpException( $this->generalErrorMessage(), 403 );
		}
		return $clientThreadId;
	}

	/**
	 * Check if referrer contains a page ID and if it's relevant for RAG content
	 * @return int|null Page ID if relevant, null otherwise
	 */
	private function getRelevantPageId(): ?int {
		$services = MediaWikiServices::getInstance();
		if ( !$services->getExtensionRegistry()->isLoaded( 'ChatbotRagContent' ) ) {
			return null;
		}

		// Check if referrer is a page ID
		if ( !is_numeric( $this->referrer ) || (int)$this->referrer <= 0 ) {
			return null;
		}
		$pageId = (int)$this->referrer;
		$title = Title::newFromID( $pageId );
		if ( !$title ) {
			return null;
		}

		// Page context is an optional enrichment for the RAG backend, and
		// ChatbotRagContent is a separate extension whose signature we do not
		// control. Never let it take the answer down with it: log and ask the
		// question without page context.
		try {
			$isRelevant = ChatbotRagContent::isRelevantTitle(
				$title,
				$services->getPageProps(),
				$services->getMainConfig(),
				$services->getContentLanguage()
			);
		} catch ( Throwable $e ) {
			KZChatbot::getLogger()->error(
				'ChatbotRagContent::isRelevantTitle() failed for page {page_id}; '
					. 'asking without page context',
				[ 'exception' => $e, 'page_id' => $pageId ]
			);
			return null;
		}

		return $isRelevant ? $pageId : null;
	}
}
