<?php

namespace MediaWiki\Extension\KZChatbot;

use Html;
use HTMLForm;
use MediaWiki\MediaWikiServices;
use MediaWiki\Message\Message;
use PermissionsError;
use SpecialPage;

/**
 * General settings management interface for the Kol-Zchut chatbot.
 *
 * @ingroup SpecialPage
 */
class SpecialKZChatbotSettings extends SpecialPage {

	/** @var bool */
	private bool $isAllowedEdit;

	/** @var bool */
	private bool $isAllowedView;

	/**
	 * @inheritDoc
	 */
	public function __construct() {
		parent::__construct( 'KZChatbotSettings' );
	}

	/**
	 * @inheritDoc
	 */
	public function getDescription(): Message {
		return $this->msg( 'kzchatbot-desc' );
	}

	/**
	 * Special page: General configuration settings for the Kol-Zchut chatbot.
	 * @param string|null $subPage Parameters passed to the page
	 * @throws PermissionsError
	 */
	public function execute( $subPage ): void {
		$permissionManager = MediaWikiServices::getInstance()->getPermissionManager();
		$this->isAllowedView = $permissionManager->userHasRight( $this->getUser(), 'kzchatbot-view-settings' );
		$this->isAllowedEdit = $permissionManager->userHasRight( $this->getUser(), 'kzchatbot-edit-settings' );

		// Check if user can at least view
		if ( !$this->isAllowedView && !$this->isAllowedEdit ) {
			throw new PermissionsError( 'kzchatbot-view-settings' );
		}

		parent::execute( $subPage );
		$output = $this->getOutput();

		// Show view-only notice if user can't manage
		if ( !$this->isAllowedEdit ) {
			$output->addWikiMsg( 'kzchatbot-settings-view-only' );
		}

		// Successful save? If so, show status message.
		$session = $this->getRequest()->getSession();
		if ( $session->get( 'kzChatbotSettingsSaveSuccess' ) ) {
			// Remove session data for the success message
			$session->remove( 'kzChatbotSettingsSaveSuccess' );
			$output->addModules( 'ext.KZChatbot.form' );
			$output->addModuleStyles( 'mediawiki.notification.convertmessagebox.styles' );
			$output->addHTML(
				Html::rawElement(
					'div',
					[
						'class' => 'mw-preferences-messagebox mw-notify-success successbox',
						'id' => 'mw-preferences-success',
						'data-mw-autohide' => 'false',
					],
					Html::element( 'p', [], $this->msg( 'kzchatbot-settings-status-save-success' )->text() )
				)
			);
		}

		// Provide links to other admin pages.
		$bannedWordsPage = SpecialPage::getTitleFor( 'KZChatbotBannedWords' );
		$output->addHTML(
			Html::rawElement(
				'p',
				[
					'class' => 'kzc-banned-words-link',
				],
				Html::element(
					'a',
					[ 'href' => $bannedWordsPage ],
					$this->msg( 'kzchatbot-toplink-banned-words' )->text()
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

		// Build form.
		$output->setPageTitleMsg( $this->msg( 'kzchatbot-settings-title' ) );
		$htmlForm = HTMLForm::factory( 'ooui', $this->getSettingsForm(), $this->getContext() );
		$htmlForm->setId( 'KZChatbotSettingsForm' )
			->setFormIdentifier( 'KZChatbotSettingsForm' );

		// The callback is set for viewers too. Without one, a crafted POST with a
		// valid token reaches HTMLForm's "no submit callback" LogicException, a
		// 500; with one, handleSettingsSave() refuses it as a permission error.
		$htmlForm->setSubmitCallback( [ $this, 'handleSettingsSave' ] );

		// If user only has view permission, make form read-only
		if ( $this->isAllowedEdit ) {
			$htmlForm->setSubmitName( "kzcSubmit" )
				->setSubmitTextMsg( 'kzchatbot-settings-submit' );
		} else {
			$htmlForm->suppressDefaultSubmit();
		}

		$htmlForm->show();
	}

	/**
	 * @return array
	 */
	private function getFormNameToDbNameMapping(): array {
		return [
			'kzcNewUsersChatbotRate' => 'new_users_chatbot_rate',
			'kzcActiveUsersLimit' => 'active_users_limit',
			'kzcActiveUsersLimitDays' => 'active_users_limit_days',
			'kzcQuestionsDailyLimit' => 'questions_daily_limit',
			'kzcQuestionCharacterLimit' => 'question_character_limit',
			'kzcFeedbackCharacterLimit' => 'feedback_character_limit',
			'kzcCookieExpiryDays' => 'cookie_expiry_days',
			'kzcUUIDRequestLimit' => 'uuid_request_limit',
			'kzcUsageHelpUrl' => 'usage_help_url',
			'kzcTermsOfServiceUrl' => 'terms_of_service_url',
			'kzcMaxQuestionsPerConversation' => 'max_questions_per_conversation',
			'kzcConversationSessionTtlHours' => 'conversation_session_ttl_hours',
			'kzcEnableCrossTabSync' => 'enable_cross_tab_sync',
			'kzcHistoryStorageMode' => 'history_storage_mode'
		];
	}

	/**
	 * Define settings form structure
	 * @return array
	 */
	private function getSettingsForm(): array {
		$form = [
			'kzcNewUsersChatbotRate' => [
				'type' => 'int',
				'label-message' => 'kzchatbot-settings-label-new-users-chatbot-rate',
				'help-message' => 'kzchatbot-settings-help-new-users-chatbot-rate',
				'section' => 'kzchatbot-settings-section-throttle',
				'required' => true,
				// Min/Max values
				'min' => 0,
				'max' => 100,
			],
			'kzcActiveUsersLimit' => [
				'type' => 'int',
				'label-message' => 'kzchatbot-settings-label-active-users-limit',
				'help-message' => 'kzchatbot-settings-help-active-users-limit',
				'section' => 'kzchatbot-settings-section-throttle',
				'required' => false,
				'min' => 0,
			],
			'kzcCurrentActiveUsers' => [
				'type' => 'info',
				'label-message' => 'kzchatbot-settings-label-current-active-users',
				'section' => 'kzchatbot-settings-section-throttle',
				'default' => (string)KZChatbot::getCurrentActiveUsersCount(),
			],
			'kzcActiveUsersLimitDays' => [
				'type' => 'int',
				'label-message' => 'kzchatbot-settings-label-active-users-limit-days',
				'help-message' => 'kzchatbot-settings-help-active-users-limit-days',
				'section' => 'kzchatbot-settings-section-throttle',
				'required' => true,
			],
			'kzcQuestionsDailyLimit' => [
				'type' => 'int',
				'label-message' => 'kzchatbot-settings-label-questions-daily-limit',
				'section' => 'kzchatbot-settings-section-per-user',
				'required' => true,
			],
			'kzcQuestionCharacterLimit' => [
				'type' => 'int',
				'label-message' => 'kzchatbot-settings-label-question-character-limit',
				'section' => 'kzchatbot-settings-section-per-user',
				'required' => true,
			],
			'kzcFeedbackCharacterLimit' => [
				'type' => 'int',
				'label-message' => 'kzchatbot-settings-label-feedback-character-limit',
				'section' => 'kzchatbot-settings-section-per-user',
				'required' => true,
				'min' => 0
			],
			'kzcCookieExpiryDays' => [
				'type' => 'int',
				'label-message' => 'kzchatbot-settings-label-cookie-expiry-days',
				'help-message' => 'kzchatbot-settings-help-cookie-expiry-days',
				'section' => 'kzchatbot-settings-section-per-user',
				'required' => true,
			],
			'kzcUUIDRequestLimit' => [
				'type' => 'int',
				'label-message' => 'kzchatbot-settings-label-uuid-request-limit',
				'help-message' => 'kzchatbot-settings-help-uuid-request-limit',
				'section' => 'kzchatbot-settings-section-per-user',
				'required' => true,
				'min' => 0,
			],
			'kzcTermsOfServiceUrl' => [
				'type' => 'url',
				'label-message' => 'kzchatbot-settings-label-terms-of-service-url',
				'section' => 'kzchatbot-settings-section-general',
				'required' => true,
				'validation-callback' => [ self::class, 'validateHttpUrl' ],
			],
			'kzcUsageHelpUrl' => [
				'type' => 'url',
				'label-message' => 'kzchatbot-settings-label-usage-help-url',
				'section' => 'kzchatbot-settings-section-general',
				'required' => true,
				'validation-callback' => [ self::class, 'validateHttpUrl' ],
			],
			'kzcMaxQuestionsPerConversation' => [
				'type' => 'int',
				'label-message' => 'kzchatbot-settings-label-max-questions-per-conversation',
				'help-message' => 'kzchatbot-settings-help-max-questions-per-conversation',
				'section' => 'kzchatbot-settings-section-continuous-conversation',
				'required' => true,
				'min' => 1,
				'default' => 8,
			],
			'kzcConversationSessionTtlHours' => [
				'type' => 'int',
				'label-message' => 'kzchatbot-settings-label-conversation-session-ttl-hours',
				'help-message' => 'kzchatbot-settings-help-conversation-session-ttl-hours',
				'section' => 'kzchatbot-settings-section-continuous-conversation',
				'required' => true,
				'min' => 1,
				'default' => 24,
			],
			'kzcEnableCrossTabSync' => [
				'type' => 'check',
				'label-message' => 'kzchatbot-settings-label-enable-cross-tab-sync',
				'help-message' => 'kzchatbot-settings-help-enable-cross-tab-sync',
				'section' => 'kzchatbot-settings-section-continuous-conversation',
				'default' => true,
			],
			'kzcHistoryStorageMode' => [
				'type' => 'select',
				'label-message' => 'kzchatbot-settings-label-history-storage-mode',
				'help-message' => 'kzchatbot-settings-help-history-storage-mode',
				'section' => 'kzchatbot-settings-section-continuous-conversation',
				'options-messages' => [
					'kzchatbot-settings-history-storage-mode-local' => 'local',
					'kzchatbot-settings-history-storage-mode-redis' => 'redis',
					'kzchatbot-settings-history-storage-mode-hybrid' => 'hybrid',
				],
				'default' => 'local',
			],
		];

		// Determine form defaults from current settings.
		$settings = KZChatbot::getGeneralSettings();
		$formNameToDbName = $this->getFormNameToDbNameMapping();
		foreach ( $form as $inputName => &$attribs ) {
			$valueName = $formNameToDbName[ $inputName ] ?? null;
			if ( isset( $settings[$valueName] ) ) {
				$attribs['default'] = $settings[$valueName];
			} elseif ( $attribs['type'] === 'int' && !isset( $attribs['default'] ) ) {
				$attribs['default'] = 0;
			}

			if ( !$this->isAllowedEdit ) {
				$attribs['disabled'] = true;
			}
		}

		return $form;
	}

	/**
	 * HTMLForm validation callback for the URL fields. The 'url' field type
	 * is checked only by the browser, so the server checks the scheme itself:
	 * the value is rendered as a link on every page that shows the chatbot.
	 *
	 * An empty value is left to the field's 'required' check.
	 *
	 * @param mixed $value
	 * @param array $allData
	 * @param HTMLForm|null $form
	 * @return bool|Message true when the value is acceptable
	 */
	public static function validateHttpUrl( $value, array $allData, ?HTMLForm $form ): bool|Message {
		if ( $value === null || $value === '' || KZChatbot::isHttpUrl( $value ) ) {
			return true;
		}
		return $form
			? $form->msg( 'kzchatbot-settings-error-url-not-http' )
			: wfMessage( 'kzchatbot-settings-error-url-not-http' );
	}

	/**
	 * Handle settings form submission
	 * @param array $postData Form submission data
	 * @return true
	 */
	public function handleSettingsSave( array $postData ): bool {
		// A viewer's form has no submit button, but a POST can still be made.
		$permissionManager = MediaWikiServices::getInstance()->getPermissionManager();
		if ( !$permissionManager->userHasRight( $this->getUser(), 'kzchatbot-edit-settings' ) ) {
			throw new PermissionsError( 'kzchatbot-edit-settings' );
		}
		// Refuse with core's "database is locked" page rather than a 500.
		$this->checkReadOnly();
		// Save new values to database.
		$formNameToDbName = $this->getFormNameToDbNameMapping();
		$data = array_map(
			static fn ( $formName ) => $postData[$formName],
			array_flip( $formNameToDbName )
		);
		KZChatbot::saveGeneralSettings( $data );

		// Set session data for the success message
		$this->getRequest()->getSession()->set( 'kzChatbotSettingsSaveSuccess', 1 );

		// Return to form.
		$url = $this->getPageTitle()->getFullUrlForRedirect();
		$this->getOutput()->redirect( $url );
		return true;
	}

}
