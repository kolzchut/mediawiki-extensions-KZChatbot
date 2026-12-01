<?php

namespace MediaWiki\Extension\KZChatbot;

use ErrorPageError;
use Html;
use HTMLForm;
use MediaWiki\Message\Message;
use MediaWiki\Session\CsrfTokenSet;
use SpecialPage;
use StringUtils;

/**
 * Management interface for banned words/patterns in the Kol-Zchut chatbot.
 *
 * @ingroup SpecialPage
 */
class SpecialKZChatbotBannedWords extends SpecialPage {

	/**
	 * @inheritDoc
	 */
	public function __construct() {
		parent::__construct( 'KZChatbotBannedWords', 'kzchatbot-edit-settings' );
	}

	/**
	 * @inheritDoc
	 */
	public function getDescription(): Message {
		return $this->msg( 'kzchatbot-desc' );
	}

	/**
	 * CSRF tokens for the request being handled.
	 *
	 * Deliberately not $this->getContext()->getCsrfTokenSet(): DerivativeContext
	 * does not override that method, so it delegates to the context it wraps and
	 * reads whatever request is global rather than the one this page was given.
	 *
	 * @return CsrfTokenSet
	 */
	private function getCsrfTokenSet(): CsrfTokenSet {
		return new CsrfTokenSet( $this->getRequest() );
	}

	/**
	 * Special page: Banned words/patterns in the Kol-Zchut chatbot.
	 * @param string|null $subPage Parameters passed to the page
	 */
	public function execute( $subPage ) {
		parent::execute( $subPage );
		$output = $this->getOutput();
		$output->addModules( 'ext.KZChatbot.form' );

		// Delete operation?
		$params = $this->getRequest()->getQueryValues();
		$editId = isset( $params['edit'] ) && is_numeric( $params['edit'] ) ? intval( $params['edit'] ) : null;

		if ( isset( $params['delete'] ) && is_numeric( $params['delete'] )
			&& $params['delete'] == intval( $params['delete'] )
		) {
			// Deleting is reached by following a link, so it arrives as a GET that
			// changes state. Any page an admin merely visits could otherwise fire
			// one off by embedding this URL. The token ties the request to the
			// session that was shown the link; core's rollback links do the same.
			if ( !$this->getCsrfTokenSet()->matchTokenField( 'token' ) ) {
				throw new ErrorPageError( 'sessionfailure-title', 'sessionfailure' );
			}
			$this->handleBannedWordDelete( $params['delete'] );
			return;
		}

		// Successful operation? If so, show status message.
		$session = $this->getRequest()->getSession();
		$savedWord = $session->get( 'kzBannedWordSaved' );
		$deletedWord = $session->get( 'kzBannedWordDeleted' );
		if ( $savedWord || $deletedWord ) {
			// Remove session data for the success message
			$session->remove( $savedWord ? 'kzBannedWordSaved' : 'kzBannedWordDeleted' );
			$output->addModuleStyles( 'mediawiki.notification.convertmessagebox.styles' );
			$message = $savedWord ? 'kzchatbot-banned-words-status-save-success'
				: 'kzchatbot-banned-words-status-delete-success';
			$output->addHTML(
				Html::rawElement(
					'div',
					[
						'class' => 'mw-preferences-messagebox mw-notify-success successbox',
						'id' => 'mw-preferences-success',
						'data-mw-autohide' => 'false',
					],
					Html::element(
						'p', [],
						$this->msg( $message, $savedWord ?: $deletedWord )->text()
					)
				)
			);
		}

		// Provide links to other admin pages.
		$settingsPage = SpecialPage::getTitleFor( 'KZChatbotSettings' );
		$output->addHTML(
			Html::rawElement(
				'p',
				[
					'class' => 'kzc-settings-link',
				],
				Html::element(
					'a',
					[ 'href' => $settingsPage ],
					$this->msg( 'kzchatbot-toplink-general-settings' )->text()
				)
			)
		);
		$slugsPage = SpecialPage::getTitleFor( 'KZChatbotSlugs' );
		$output->addHTML(
			Html::rawElement(
				'p',
				[
					'class' => 'kzc-slugs-link',
				],
				Html::element(
					'a',
					[ 'href' => $slugsPage ],
					$this->msg( 'kzchatbot-toplink-slugs' )->text()
				)
			)
		);

		// Build table of existing banned words/patterns.
		$bannedWords = BannedWord::getAll();
		if ( $bannedWords ) {
			$output->addModuleStyles( 'jquery.tablesorter.styles' );
			$output->addModules( 'jquery.tablesorter' );
			$output->addHTML(
				Html::openElement(
					'table',
					[ 'class' => 'mw-datatable sortable', 'id' => 'kzchatbot-banned-words-table' ]
				)
				. Html::openElement( 'thead' ) . Html::openElement( 'tr' )
				. Html::element( 'th', [], $this->msg( 'kzchatbot-banned-words-label-banned-word' )->text() )
				. Html::element( 'th', [], $this->msg( 'kzchatbot-banned-words-label-banned-word-desc' )->text() )
				. Html::element( 'th', [], $this->msg( 'kzchatbot-banned-words-label-reply-message' )->text() )
				. Html::element( 'th' )
				. Html::closeElement( 'tr' ) . Html::closeElement( 'thead' )
				. Html::openElement( 'tbody' )
			);
			$deleteLabel = $this->msg( 'kzchatbot-banned-words-op-delete' )->text();
			$editLabel = $this->msg( 'kzchatbot-banned-words-op-edit' )->text();
			// One token for every row: it authenticates the session, not the word.
			$csrfToken = $this->getCsrfTokenSet()->getToken()->toString();
			for ( $i = 0; $i < count( $bannedWords ); $i++ ) {
				$word = $bannedWords[$i];
				$deleteUrl = $output->getTitle()->getLocalURL(
					[ 'delete' => $word->getId(), 'token' => $csrfToken ]
				);
				$editUrl = $output->getTitle()->getLocalURL( [ 'edit' => $word->getId() ] );
				// Description and reply message are nullable columns.
				$output->addHTML(
					Html::openElement( 'tr' )
					. Html::element( 'td', [], $word->getPattern() ?? '' )
					. Html::element( 'td', [], $word->getDescription() ?? '' )
					. Html::element( 'td', [], $word->getReplyMessage() ?? '' )
					. Html::rawElement( 'td', [],
						Html::element( 'a', [ 'href' => $editUrl ], $editLabel ) . ' | ' .
						Html::element( 'a', [ 'href' => $deleteUrl ], $deleteLabel )
					)
					. Html::closeElement( 'tr' )
				);
			}
			$output->addHTML(
				Html::closeElement( 'tbody' ) . Html::closeElement( 'table' )
			);
		} else {
			// No banned words. Provide status message instead of table.
			$output->addHtml(
				Html::element(
					'p',
					[ 'class' => 'kzc-banned-words-empty' ],
					$this->msg( 'kzchatbot-banned-words-status-empty' )->text()
				)
			);
		}

		// Build form.
		$output->setPageTitle( $this->msg( 'kzchatbot-banned-words-title' ) );
		$legendMsg = $editId ? 'kzchatbot-banned-words-form-edit-word' : 'kzchatbot-banned-words-form-new-word';

		$htmlForm = HTMLForm::factory( 'ooui', $this->getBannedWordForm( $editId ), $this->getContext() );
		$htmlForm->setId( 'KZChatbotBannedWordForm' )
			->setFormIdentifier( 'KZChatbotBannedWordForm' )
			->setSubmitName( "kzcSubmit" )
			->setSubmitTextMsg( 'kzchatbot-banned-word-submit' )
			->setSubmitCallback( [ $this, 'handleBannedWordSave' ] )
			->setWrapperLegendMsg( $legendMsg );

		if ( $editId ) {
			$htmlForm->setCancelTarget( $this->getPageTitle() )->showCancel();
		}

		$htmlForm->show();
	}

	/**
	 * Define new banned word form structure
	 * @param int|null $editId
	 * @return array
	 */
	private function getBannedWordForm( ?int $editId = null ): array {
		$form = [
			'kzcNewBannedWord' => [
				'type' => 'text',
				'label-message' => 'kzchatbot-banned-words-label-banned-word',
				'help-message' => 'kzchatbot-banned-words-help-banned-word',
				'required' => true
			],
			'kzcBannedWordDescription' => [
				'type' => 'text',
				'label-message' => 'kzchatbot-banned-words-label-banned-word-desc',
				'help-message' => 'kzchatbot-banned-words-help-banned-word-desc'
			],
			'kzcBannedWordReplyMessage' => [
				'type' => 'text',
				'label-message' => 'kzchatbot-banned-words-label-reply-message',
				'help-message' => 'kzchatbot-banned-words-help-reply-message'
			],
			'kzcBannedWordID' => [
				'type' => 'hidden',
				'default' => $editId
			]
		];

		if ( $editId ) {
			$word = new BannedWord( $editId );
			$form['kzcNewBannedWord']['default'] = $word->getPattern();
			$form['kzcBannedWordDescription']['default'] = $word->getDescription();
			$form['kzcBannedWordReplyMessage']['default'] = $word->getReplyMessage();
		}

		return $form;
	}

	/**
	 * Handle new banned word form submission
	 * @param array $postData Form submission data
	 * @return string|bool Return true on success, error message on failure
	 */
	public function handleBannedWordSave( $postData ) {
		// Refuse with core's "database is locked" page rather than a 500.
		$this->checkReadOnly();
		$pattern = $postData['kzcNewBannedWord'];
		if ( !$pattern ) {
			return 'kzchatbot-banned-words-error-empty-string';
		}
		if ( $pattern[0] === '/' && !self::validateRegexPattern( $pattern ) ) {
			return 'kzchatbot-banned-words-error-invalid-regex';
		}

		$newWordDesc = $postData['kzcBannedWordDescription'];
		$replyMessage = $postData['kzcBannedWordReplyMessage'];
		$editId = $this->getRequest()->getIntOrNull( 'wpkzcBannedWordID' );

		$word = new BannedWord( $editId, $pattern, $newWordDesc, $replyMessage );

		// Save word/pattern.
		$result = $word->save();

		if ( $result ) {
			// Set session data for the success message
			$this->getRequest()->getSession()->set( 'kzBannedWordSaved', $pattern );
			// Return to form.
			$url = $this->getPageTitle()->getFullUrlForRedirect();
			$this->getOutput()->redirect( $url );
			return true;
		}

		return false;
	}

	/**
	 * Handle banned word deletion
	 * @param int $id ID of the word to be deleted
	 * @return string|bool Return true on success, error message on failure
	 * @throws \MWException
	 */
	public function handleBannedWordDelete( $id ) {
		// Refuse with core's "database is locked" page rather than a 500.
		$this->checkReadOnly();
		$doomedWord = new BannedWord( $id );
		if ( !$doomedWord->exists() ) {
			throw new \MWException( "No banned word with id $id  was found" );
		}

		$result = $doomedWord->delete();
		if ( !$result ) {
			// @todo i18n
			return 'Failed to delete banned word with id ' . $id;
		}

		// Set session data for the success message
		$this->getRequest()->getSession()->set( 'kzBannedWordDeleted', $doomedWord->getPattern() );

		// Return to form.
		$url = $this->getPageTitle()->getFullUrlForRedirect();
		$this->getOutput()->redirect( $url );
		return true;
	}

	/**
	 * Validate a regular expression.
	 * In our case, regular expressions should not be empty or contain any modifiers.
	 *
	 * @param string $pattern
	 * @return bool
	 */
	private static function validateRegexPattern( $pattern ) {
		// Check if the pattern is a non-empty string
		if ( !is_string( $pattern ) || !$pattern ) {
			return false;
		}

		// Check if the pattern starts and ends with delimiters
		if ( $pattern[0] !== $pattern[strlen( $pattern ) - 1] ) {
			return false;
		}

		// Get the delimiter
		$delimiter = $pattern[0];

		// Split the pattern into parts
		$parts = explode( $delimiter, $pattern );

		// Check if there are exactly 3 parts (empty start, pattern, modifiers)
		if ( count( $parts ) !== 3 ) {
			return false;
		}

		// Do not allow an empty pattern
		if ( $parts[1] === '' ) {
			return false;
		}

		// Check if there are any modifiers
		if ( !empty( $parts[2] ) ) {
			return false;
		}

		// Compile it the way the question handler will run it, which appends the
		// 'u' modifier to a '/'-delimited pattern: \x{05D0} needs it, and some
		// constructs that compile without it do not compile with it. preg_match()
		// reports a bad pattern with a warning and a false return, not an
		// exception, so the result has to be checked.
		return StringUtils::isValidPCRERegex( $pattern . 'u' );
	}

}
