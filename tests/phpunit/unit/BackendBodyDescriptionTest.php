<?php

namespace MediaWiki\Extension\KZChatbot\Tests\Unit;

use MediaWiki\Extension\KZChatbot\ApiKZChatbotSubmitQuestion;
use MediaWikiUnitTestCase;

/**
 * The question route logs a description of a failed RAG response's body, not
 * the body, because the body can echo the reader's question
 * (kolzchut/kz-infrastructure#2900).
 *
 * @covers \MediaWiki\Extension\KZChatbot\ApiKZChatbotSubmitQuestion::describeBackendBody
 */
class BackendBodyDescriptionTest extends MediaWikiUnitTestCase {

	/** Reader content a log must never hold. */
	private const QUESTION = 'מספר הזהות שלי 987654321, האם מגיע לי מענק?';

	/**
	 * @param array $description
	 */
	private function assertNoQuestionText( array $description ): void {
		$logged = json_encode( $description, JSON_UNESCAPED_UNICODE );
		foreach ( [ self::QUESTION, '987654321', 'מענק' ] as $needle ) {
			$this->assertStringNotContainsString( $needle, $logged );
		}
	}

	public function testValidationErrorKeepsTypesAndPathsOnly() {
		// FastAPI's 422: each error echoes the refused input.
		$body = json_encode( [ 'detail' => [ [
			'type' => 'string_too_long',
			'loc' => [ 'body', 'query' ],
			'msg' => 'String should have at most 10 characters',
			'input' => self::QUESTION,
			'ctx' => [ 'max_length' => 10 ],
			'url' => 'https://errors.pydantic.dev/2.9/v/string_too_long',
		], [
			'type' => 'missing',
			'loc' => [ 'body', 'docs', 0, 'url' ],
			'msg' => 'Field required',
			'input' => [ 'query' => self::QUESTION ],
		] ] ], JSON_UNESCAPED_UNICODE );

		$description = ApiKZChatbotSubmitQuestion::describeBackendBody( $body );

		$this->assertNoQuestionText( $description );
		$this->assertSame( strlen( $body ), $description['body_length'] );
		$this->assertSame( 'JSON object', $description['body_kind'] );
		$this->assertSame( [ 'detail' ], $description['body_keys'] );
		$this->assertSame(
			[ 'string_too_long@body.query', 'missing@body.docs.0.url' ],
			$description['body_errors']
		);
		$this->assertSame(
			strlen( $body ) . ' bytes, JSON object; keys: detail; '
				. 'errors: string_too_long@body.query, missing@body.docs.0.url',
			$description['body']
		);
	}

	public static function provideBodiesThatEchoTheQuestion() {
		yield 'plain text' => [ 'Bad request: ' . self::QUESTION, 'not JSON' ];
		yield 'JSON string' => [ json_encode( self::QUESTION ), 'JSON string' ];
		yield 'JSON list' => [ json_encode( [ self::QUESTION ] ), 'JSON array' ];
		yield 'string detail' => [ json_encode( [ 'detail' => self::QUESTION ] ), 'JSON object' ];
		yield 'question as a key' => [ json_encode( [ self::QUESTION => 1 ] ), 'JSON object' ];
		yield 'question in an error type and path' => [
			json_encode( [ 'detail' => [ [ 'type' => self::QUESTION, 'loc' => [ 'body', self::QUESTION ] ] ] ] ),
			'JSON object',
		];
		yield 'question past the old 500-character cut' => [
			json_encode( [ 'detail' => [ [ 'input' => str_repeat( 'x', 600 ) . self::QUESTION ] ] ] ),
			'JSON object',
		];
	}

	/**
	 * @dataProvider provideBodiesThatEchoTheQuestion
	 */
	public function testNoShapeOfBodyLeaksTheQuestion( string $body, string $kind ) {
		$description = ApiKZChatbotSubmitQuestion::describeBackendBody( $body );

		$this->assertNoQuestionText( $description );
		$this->assertSame( $kind, $description['body_kind'] );
		$this->assertSame( strlen( $body ), $description['body_length'] );
	}

	public function testUnrecognisedNamesAreMasked() {
		$body = json_encode( [
			'detail' => [ [ 'type' => 'value error', 'loc' => [ 'body', 'query' ] ] ],
			'the question' => 1,
		] );

		$description = ApiKZChatbotSubmitQuestion::describeBackendBody( $body );

		$this->assertSame( [ 'detail', '?' ], $description['body_keys'] );
		$this->assertSame( [ '?@body.query' ], $description['body_errors'] );
	}

	public function testEmptyBody() {
		$description = ApiKZChatbotSubmitQuestion::describeBackendBody( '' );

		$this->assertSame( '0 bytes, empty', $description['body'] );
		$this->assertSame( [], $description['body_keys'] );
		$this->assertSame( [], $description['body_errors'] );
	}

	public function testDescriptionIsBounded() {
		$errors = array_fill( 0, 50, [ 'type' => 'missing', 'loc' => [ 'body', 'query' ] ] );
		$body = json_encode( [ 'detail' => $errors ] + array_fill_keys( range( 'a', 'z' ), 1 ) );

		$description = ApiKZChatbotSubmitQuestion::describeBackendBody( $body );

		$this->assertCount( 10, $description['body_errors'] );
		$this->assertCount( 10, $description['body_keys'] );
	}
}
