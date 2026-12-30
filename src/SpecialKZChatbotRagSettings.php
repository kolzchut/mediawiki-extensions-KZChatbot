<?php

namespace MediaWiki\Extension\KZChatbot;

use MediaWiki\Extension\KZChatbot\Rest\RagUiHandler;
use MediaWiki\Message\Message;
use SpecialPage;

/**
 * Embeds the RAG backend's own admin interfaces in an iframe:
 *  - Special:KZChatbotRagSettings           -> admin.html     (configuration)
 *  - Special:KZChatbotRagSettings/validator -> validator.html (answer-validation dashboard)
 *
 * The interfaces are served (and their API calls proxied + permission-checked) by the
 * REST handlers under /kzchatbot/v0/ragui and /kzchatbot/v0/ragproxy. This page
 * gates access, hosts the sandboxed frame and relays its endpoint calls
 * (ext.KZChatbot.ragui). Edit-level and destructive controls are hidden by the
 * UI handler for users who lack the corresponding right.
 */
class SpecialKZChatbotRagSettings extends SpecialPage {

	public function __construct() {
		// Viewing requires view-rag-settings; the chatbot-admin group is granted
		// that right too, so editors can reach the page. Editing/destructive
		// controls are gated separately by their own rights.
		parent::__construct( 'KZChatbotRagSettings', 'kzchatbot-view-rag-settings' );
	}

	/** @inheritDoc */
	public function execute( $par ) {
		parent::execute( $par );

		$out = $this->getOutput();
		$out->disableClientCache();
		$out->addModuleStyles( 'ext.KZChatbot.ragui.styles' );

		$isValidator = ( $par === 'validator' );
		$title = $this->msg( $isValidator ? 'kzchatbot-validation-title' : 'kzchatbot-rag-settings' );
		$out->setPageTitleMsg( $title );

		$out->addSubtitle( $this->buildNavLinks( $isValidator ) );

		$out->addModules( 'ext.KZChatbot.ragui' );
		$out->addHTML( RagUiHandler::buildIframe(
			$isValidator ? 'validator' : 'admin',
			$this->getConfig()->get( 'RestPath' ),
			$title->text()
		) );
	}

	/**
	 * Build the subtitle navigation: a link to the other admin interface plus a
	 * link to the testing interface.
	 *
	 * @param bool $isValidator Whether the validation dashboard is currently shown
	 * @return string HTML
	 */
	private function buildNavLinks( bool $isValidator ): string {
		$linkRenderer = $this->getLinkRenderer();

		$otherLink = $isValidator ?
			$linkRenderer->makeLink(
				self::getTitleFor( 'KZChatbotRagSettings' ),
				$this->msg( 'kzchatbot-testing-nav-to-rag-settings' )->text()
			) :
			$linkRenderer->makeLink(
				self::getTitleFor( 'KZChatbotRagSettings', 'validator' ),
				$this->msg( 'kzchatbot-rag-settings-nav-to-validation' )->text()
			);

		$testingLink = $linkRenderer->makeLink(
			self::getTitleFor( 'KZChatbotTesting' ),
			$this->msg( 'kzchatbot-rag-settings-nav-to-testing' )->text()
		);

		return $this->getLanguage()->pipeList( [ $otherLink, $testingLink ] );
	}

	/** @inheritDoc */
	public function getDescription(): Message {
		return $this->msg( 'kzchatbot-rag-settings' );
	}
}
