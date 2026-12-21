<?php

namespace MediaWiki\Extension\KZChatbot\Tests\Integration;

use MediaWiki\Extension\KZChatbot\KZChatbot;
use MediaWiki\Extension\KZChatbot\Slugs;
use MediaWiki\Extension\KZChatbot\SpecialKZChatbotSettings;
use MediaWiki\Request\FauxRequest;
use MediaWiki\Session\CsrfTokenSet;
use MediaWiki\SpecialPage\SpecialPage;
use MediaWiki\User\User;
use PermissionsError;
use ReflectionProperty;
use SpecialPageTestBase;

/**
 * A settings viewer gets the form with no submit button, and cannot save it.
 *
 * The form used to be given a null action for that, which HTMLForm does not
 * accept: OOUI raised a PHP deprecation on every view and rendered the action
 * as './'. And with no submit callback, a viewer's POST that carried a valid
 * token reached HTMLForm's "no submit callback" LogicException, a 500, rather
 * than a permission error.
 *
 * @covers \MediaWiki\Extension\KZChatbot\SpecialKZChatbotSettings::execute
 * @covers \MediaWiki\Extension\KZChatbot\SpecialKZChatbotSettings::handleSettingsSave
 * @group Database
 */
class SpecialKZChatbotSettingsViewerTest extends SpecialPageTestBase {

	protected function setUp(): void {
		parent::setUp();
		$this->clearCaches();
	}

	protected function tearDown(): void {
		$this->clearCaches();
		parent::tearDown();
	}

	protected function newSpecialPage() {
		return new SpecialKZChatbotSettings();
	}

	/**
	 * Slugs and the general settings are memoised in static properties, which
	 * survive between tests in the same PHP process.
	 */
	private function clearCaches(): void {
		foreach ( [ [ Slugs::class, 'slugsRaw' ], [ KZChatbot::class, 'generalSettings' ] ] as [ $class, $prop ] ) {
			$cache = new ReflectionProperty( $class, $prop );
			$cache->setAccessible( true );
			$cache->setValue( null, null );
		}
	}

	private function storedSettingCount(): int {
		return (int)$this->getDb()->newSelectQueryBuilder()
			->select( 'COUNT(*)' )
			->from( 'kzchatbot_settings' )
			->caller( __METHOD__ )
			->fetchField();
	}

	/**
	 * A complete, valid submission of the settings form, with a real CSRF
	 * token minted for $user's session.
	 *
	 * @param User $user
	 * @return FauxRequest
	 */
	private function submissionBy( User $user ): FauxRequest {
		$request = new FauxRequest( [
			'wpFormIdentifier' => 'KZChatbotSettingsForm',
			'wpkzcNewUsersChatbotRate' => '50',
			'wpkzcActiveUsersLimit' => '',
			'wpkzcActiveUsersLimitDays' => '30',
			'wpkzcQuestionsDailyLimit' => '10',
			'wpkzcQuestionCharacterLimit' => '150',
			'wpkzcFeedbackCharacterLimit' => '150',
			'wpkzcCookieExpiryDays' => '365',
			'wpkzcUUIDRequestLimit' => '20',
			'wpkzcTermsOfServiceUrl' => 'https://www.kolzchut.org.il/he/terms',
			'wpkzcUsageHelpUrl' => 'https://www.kolzchut.org.il/he/help',
			'wpkzcMaxQuestionsPerConversation' => '8',
			'wpkzcConversationSessionTtlHours' => '24',
			'wpkzcEnableCrossTabSync' => '1',
			'wpkzcHistoryStorageMode' => 'local',
		], true, [] );
		// The token is checked against the session's user, so the session gets
		// the user before the token is minted from it.
		$request->getSession()->setUser( $user );
		$request->setVal( 'wpEditToken', ( new CsrfTokenSet( $request ) )->getToken()->toString() );
		$this->setRequest( $request );
		return $request;
	}

	/**
	 * The control: an admin's form has the button the viewer's must not.
	 */
	public function testAdminGetsASubmitButton() {
		$admin = $this->getTestUser( [ 'chatbot-admin' ] )->getUser();

		[ $html ] = $this->executeSpecialPage( '', null, 'qqx', $admin );

		$this->assertStringContainsString( "type='submit'", $html );
	}

	public function testViewerGetsTheFormWithoutASubmitButton() {
		$viewer = $this->getTestUser( [ 'chatbot-settings-viewer' ] )->getUser();

		[ $html ] = $this->executeSpecialPage( '', null, 'qqx', $viewer );

		// The page's own URL, whose name and namespace follow the wiki's
		// content language.
		$action = SpecialPage::getTitleFor( 'KZChatbotSettings' )->getLocalURL();
		$this->assertStringContainsString(
			"<form id='KZChatbotSettingsForm' action='" . htmlspecialchars( $action, ENT_QUOTES ) . "'",
			$html
		);
		$this->assertStringNotContainsString( "type='submit'", $html );
	}

	/**
	 * The control: the same submission from an admin is saved, so the refusal
	 * below is the permission check and not a broken fixture.
	 */
	public function testAdminSubmissionIsSaved() {
		$admin = $this->getTestUser( [ 'chatbot-admin' ] )->getUser();
		$this->assertSame( 0, $this->storedSettingCount() );

		$this->executeSpecialPage( '', $this->submissionBy( $admin ), 'qqx', $admin );

		$this->assertGreaterThan( 0, $this->storedSettingCount() );
	}

	public function testViewerSubmissionIsRefusedAndNotSaved() {
		$viewer = $this->getTestUser( [ 'chatbot-settings-viewer' ] )->getUser();
		$request = $this->submissionBy( $viewer );

		// The viewer holds the view right, so this is the save being refused,
		// not the page.
		$refused = false;
		try {
			$this->executeSpecialPage( '', $request, 'qqx', $viewer );
		} catch ( PermissionsError ) {
			$refused = true;
		}
		$this->assertTrue( $refused, 'A viewer\'s submission was not refused' );
		$this->assertSame( 0, $this->storedSettingCount() );
	}
}
