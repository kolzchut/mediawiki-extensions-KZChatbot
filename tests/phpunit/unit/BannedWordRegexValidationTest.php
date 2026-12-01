<?php

namespace MediaWiki\Extension\KZChatbot\Tests\Unit;

use MediaWiki\Extension\KZChatbot\SpecialKZChatbotBannedWords;
use MediaWikiUnitTestCase;
use Wikimedia\TestingAccessWrapper;

/**
 * A banned-word pattern that starts with '/' is saved as a regex, so it must
 * compile. preg_match() reports a pattern that does not with a warning and a
 * false return, never an exception. PHPUnit turns that warning into an
 * exception, which used to hide the fault here; MediaWiki's own error handler
 * only logs it, so on the site the check let every such pattern through.
 * The tests below swallow warnings the way the site does. The pattern must
 * compile as the question handler runs it, with the 'u' modifier appended.
 *
 * @covers \MediaWiki\Extension\KZChatbot\SpecialKZChatbotBannedWords::validateRegexPattern
 */
class BannedWordRegexValidationTest extends MediaWikiUnitTestCase {

	private function isValid( string $pattern ): bool {
		$page = TestingAccessWrapper::newFromClass( SpecialKZChatbotBannedWords::class );
		set_error_handler( static fn () => true );
		try {
			return $page->validateRegexPattern( $pattern );
		} finally {
			restore_error_handler();
		}
	}

	public static function provideAccepted(): iterable {
		yield 'plain' => [ '/foo/' ];
		yield 'quantifier' => [ '/fo+o/' ];
		yield 'alternation' => [ '/(foo|bar)/' ];
		yield 'Hebrew' => [ '/שלום/' ];
		// Code points above 255 compile only with the 'u' the question handler adds.
		yield 'Hebrew range' => [ '/[\x{0590}-\x{05FF}]+/' ];
		yield 'Hebrew code point' => [ '/\x{05D0}/' ];
	}

	/**
	 * @dataProvider provideAccepted
	 */
	public function testAccepted( string $pattern ) {
		$this->assertTrue( $this->isValid( $pattern ) );
	}

	public static function provideRefused(): iterable {
		yield 'unclosed group' => [ '/(foo/' ];
		yield 'unclosed class' => [ '/[a-/' ];
		yield 'nothing to repeat' => [ '/*foo/' ];
		yield 'modifier' => [ '/foo/i' ];
		yield 'empty' => [ '//' ];
		yield 'unmatched delimiters' => [ '/foo#' ];
		// Compiles without 'u', but not with it, so it would fail at question time.
		yield 'byte escape in lookbehind' => [ '/(?<=\C)a/' ];
	}

	/**
	 * @dataProvider provideRefused
	 */
	public function testRefused( string $pattern ) {
		$this->assertFalse( $this->isValid( $pattern ) );
	}
}
