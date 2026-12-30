<?php

namespace MediaWiki\Extension\KZChatbot\Tests\Integration;

use MediaWiki\Context\DerivativeContext;
use MediaWiki\Context\RequestContext;
use MediaWiki\Extension\KZChatbot\SpecialKZChatbotRagSettings;
use MediaWiki\Extension\KZChatbot\SpecialKZChatbotTesting;
use MediaWiki\Output\OutputPage;
use MediaWikiIntegrationTestCase;

/**
 * The RAG settings and testing pages frame the RAG admin UI, so a browser must
 * not keep a copy of either. Up to MediaWiki 1.39 that was asked for with
 * enableClientCache( false ). Since 1.40 the method takes no argument and
 * ignores one, so that call left the client cache on, and disableClientCache()
 * is the API.
 *
 * @covers \MediaWiki\Extension\KZChatbot\SpecialKZChatbotRagSettings::execute
 * @covers \MediaWiki\Extension\KZChatbot\SpecialKZChatbotTesting::execute
 * @group Database
 */
class RagPagesClientCacheTest extends MediaWikiIntegrationTestCase {

	public static function provideRagPages(): array {
		return [
			'rag settings' => [ SpecialKZChatbotRagSettings::class, null ],
			'validation dashboard' => [ SpecialKZChatbotRagSettings::class, 'validator' ],
			'testing' => [ SpecialKZChatbotTesting::class, null ],
			'batch testing' => [ SpecialKZChatbotTesting::class, 'batch' ],
		];
	}

	/**
	 * @dataProvider provideRagPages
	 */
	public function testPageDisablesClientCache( string $class, ?string $subPage ) {
		$admin = $this->getTestUser( [ 'chatbot-admin' ] )->getUser();
		$context = new DerivativeContext( RequestContext::getMain() );
		$context->setUser( $admin );
		$context->setAuthority( $admin );
		$output = new OutputPage( $context );
		$context->setOutput( $output );

		$page = new $class();
		$page->setContext( $context );
		$output->setTitle( $page->getPageTitle() );
		$page->execute( $subPage );

		// Before this, couldBePublicCached() is true whatever the page asked for.
		$output->considerCacheSettingsFinal();
		$this->assertFalse( $output->couldBePublicCached() );
	}
}
