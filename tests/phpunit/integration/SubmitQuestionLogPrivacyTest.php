<?php

namespace MediaWiki\Extension\KZChatbot\Tests\Integration;

use MediaWiki\Extension\KZChatbot\ApiKZChatbotSubmitQuestion;
use MediaWiki\Extension\KZChatbot\KZChatbot;
use MediaWiki\Extension\KZChatbot\Slugs;
use MediaWiki\Logger\LoggerFactory;
use MediaWiki\Rest\RequestData;
use MediaWiki\Tests\Rest\Handler\HandlerTestTrait;
use MediaWikiIntegrationTestCase;
use MockHttpTrait;
use ReflectionProperty;
use TestLogger;

/**
 * When the RAG backend fails, the question route logs the failure. A reader's
 * question can carry personal details, so that log line must not hold the
 * question text: not when the backend answers without an answer (#94), and not
 * when its error or unparseable body echoes the question
 * (kolzchut/kz-infrastructure#2900).
 *
 * @covers \MediaWiki\Extension\KZChatbot\ApiKZChatbotSubmitQuestion
 * @group Database
 */
class SubmitQuestionLogPrivacyTest extends MediaWikiIntegrationTestCase {
	use HandlerTestTrait;
	use MockHttpTrait;

	private const UUID = '0123abcd-0123-4abc-8def-0123456789ab';

	/** Reader content a log must never hold. */
	private const QUESTION = 'My ID number is 987654321, am I entitled to a grant?';

	protected function setUp(): void {
		parent::setUp();
		$this->clearCaches();
		// BannedWord, on the question path, still reads through wfGetDB().
		$this->filterDeprecated( '/Use of wfGetDB was deprecated/' );
		$this->overrideConfigValue( 'KZChatbotLlmApiUrl', 'http://backend.test' );
		$this->overrideConfigValue( 'KZChatbotReplaceAnswerWhenNoLinks', false );
		$this->getDb()->newInsertQueryBuilder()
			->insertInto( 'kzchatbot_settings' )
			->rows( [
				// Slugs::getSlugs() substitutes both limits into the slugs.
				[ 'kzcbs_name' => 'question_character_limit', 'kzcbs_value' => '500' ],
				[ 'kzcbs_name' => 'feedback_character_limit', 'kzcbs_value' => '500' ],
				[ 'kzcbs_name' => 'questions_daily_limit', 'kzcbs_value' => '10' ],
			] )
			->caller( __METHOD__ )
			->execute();
		$this->getDb()->newInsertQueryBuilder()
			->insertInto( 'kzchatbot_users' )
			->row( [
				'kzcbu_uuid' => KZChatbot::rawUuidFromFormatted( self::UUID ),
				'kzcbu_ip_address' => inet_pton( '127.0.0.1' ),
				'kzcbu_cookie_expiry' => wfTimestamp( TS_MW, time() + 86400 ),
				'kzcbu_last_active' => wfTimestampNow(),
				'kzcbu_questions_last_active_day' => 0,
			] )
			->caller( __METHOD__ )
			->execute();
	}

	protected function tearDown(): void {
		$this->clearCaches();
		parent::tearDown();
	}

	/**
	 * Slugs, the general settings and the logger are memoised in static
	 * properties, which survive between tests in the same PHP process.
	 */
	private function clearCaches(): void {
		foreach ( [ [ Slugs::class, 'slugsRaw' ], [ KZChatbot::class, 'generalSettings' ] ] as [ $class, $prop ] ) {
			$cache = new ReflectionProperty( $class, $prop );
			$cache->setAccessible( true );
			$cache->setValue( null, null );
		}
	}

	/**
	 * Ask QUESTION with the backend mocked, and return the one log record.
	 *
	 * @param string $body The backend's response body
	 * @param int $status The backend's HTTP status
	 * @return array [ level, message, context ]
	 */
	private function askAndGetLogRecord( string $body, int $status = 200 ): array {
		$this->installMockHttp( $this->makeFakeHttpRequest( $body, $status ) );

		$logger = new TestLogger( true, null, true );
		$cached = new ReflectionProperty( KZChatbot::class, 'logger' );
		$cached->setAccessible( true );
		$cached->setValue( null, $logger );
		try {
			$e = $this->executeHandlerAndGetHttpException(
				new ApiKZChatbotSubmitQuestion(),
				new RequestData( [
					'method' => 'POST',
					'headers' => [ 'Content-Type' => 'application/json' ],
					'bodyContents' => json_encode( [
						'query' => self::QUESTION,
						'uuid' => self::UUID,
						'referrer' => 0,
					] ),
				] )
			);
		} finally {
			$cached->setValue( null, LoggerFactory::getInstance( 'KZChatbot' ) );
		}
		$this->assertSame( 500, $e->getCode() );

		$buffer = $logger->getBuffer();
		$this->assertCount( 1, $buffer, 'The failure is logged once' );
		return $buffer[0];
	}

	/**
	 * @param array $record [ level, message, context ]
	 */
	private function assertNoQuestionText( array $record ): void {
		[ , $message, $context ] = $record;
		$logged = $message . json_encode( $context, JSON_UNESCAPED_UNICODE );
		foreach ( [ self::QUESTION, '987654321', 'entitled' ] as $needle ) {
			$this->assertStringNotContainsString( $needle, $logged );
		}
	}

	public function testNullAnswerLogCarriesNoQuestionText() {
		// A well-formed RAG response with no llm_answer: the null-answer path.
		$record = $this->askAndGetLogRecord( json_encode( [
			'docs' => [ [ 'title' => 'Some page', 'url' => 'https://example.test/Some_page' ] ],
			'conversation_id' => 'conv-1',
		] ) );
		$this->assertNoQuestionText( $record );
		$context = $record[2];
		// What is logged instead is enough to find the exchange.
		$this->assertSame( mb_strlen( self::QUESTION ), $context['question_length'] ?? null );
		$this->assertSame( 'conv-1', $context['conversation_id'] ?? null );
		$this->assertStringStartsWith( self::UUID . ':', $context['thread_id'] ?? '' );
	}

	public function testValidationErrorLogCarriesNoQuestionText() {
		// FastAPI's 422 echoes the refused request, question and all.
		$body = json_encode( [ 'detail' => [ [
			'type' => 'string_too_long',
			'loc' => [ 'body', 'query' ],
			'msg' => 'String should have at most 10 characters',
			'input' => self::QUESTION,
			'ctx' => [ 'max_length' => 10 ],
		], [
			'type' => 'missing',
			'loc' => [ 'body', 'asked_from' ],
			'msg' => 'Field required',
			'input' => [ 'query' => self::QUESTION, 'thread_id' => self::UUID . ':x' ],
		] ] ], JSON_UNESCAPED_UNICODE );
		$this->assertStringContainsString( self::QUESTION, $body, 'The fixture echoes the question' );

		$record = $this->askAndGetLogRecord( $body, 422 );
		$this->assertNoQuestionText( $record );
		// What is logged instead says what the backend refused.
		$context = $record[2];
		$this->assertSame( 422, $context['code'] ?? null );
		$this->assertSame( [ 'http-bad-status' ], $context['errors'] ?? null );
		$this->assertSame( strlen( $body ), $context['body_length'] ?? null );
		$this->assertSame(
			[ 'string_too_long@body.query', 'missing@body.asked_from' ],
			$context['body_errors'] ?? null
		);
	}

	public function testUnparseableBodyLogCarriesNoQuestionText() {
		// A 200 whose body is not a JSON object, here a bare JSON string that
		// repeats the question.
		$body = json_encode( 'You asked: ' . self::QUESTION, JSON_UNESCAPED_UNICODE );

		$record = $this->askAndGetLogRecord( $body );
		$this->assertNoQuestionText( $record );
		$context = $record[2];
		$this->assertSame( 'JSON string', $context['body_kind'] ?? null );
		$this->assertSame( strlen( $body ), $context['body_length'] ?? null );
	}
}
