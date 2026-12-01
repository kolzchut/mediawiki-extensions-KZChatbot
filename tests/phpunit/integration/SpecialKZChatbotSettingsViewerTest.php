<?php

namespace MediaWiki\Extension\KZChatbot\Tests\Integration;

use MediaWiki\Extension\KZChatbot\SpecialKZChatbotSettings;
use SpecialPageTestBase;

/**
 * A settings viewer gets the form with no submit button. The form used to be
 * given a null action for that, which HTMLForm does not accept: OOUI raised a
 * PHP deprecation on every view and rendered the action as './'.
 *
 * @covers \MediaWiki\Extension\KZChatbot\SpecialKZChatbotSettings::execute
 * @group Database
 */
class SpecialKZChatbotSettingsViewerTest extends SpecialPageTestBase {

	protected function newSpecialPage() {
		return new SpecialKZChatbotSettings();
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

		$this->assertMatchesRegularExpression(
			"/<form id='KZChatbotSettingsForm' action='[^']*Special:KZChatbotSettings'/",
			$html
		);
		$this->assertStringNotContainsString( "type='submit'", $html );
	}
}
