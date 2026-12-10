<?php
declare( strict_types=1 );

namespace CloudCatch\StatamicTranslator\Tests\Unit;

use CloudCatch\StatamicTranslator\Dto\TranslationBatchResult;
use CloudCatch\StatamicTranslator\Dto\TranslationResult;
use PHPUnit\Framework\TestCase;

/**
 * @covers \CloudCatch\StatamicTranslator\Dto\TranslationBatchResult
 */
final class TranslationBatchResultTest extends TestCase {

	public function test_failure_marks_every_requested_id(): void {
		$result = TranslationBatchResult::failure( 'deepl', array( 'a', 'b' ), 'http_429: rate limited', 1, 12 );

		$this->assertSame( array( 'a', 'b' ), $result->failed );
		$this->assertFalse( $result->hasResults() );
		$this->assertNull( $result->get( 'a' ) );
		$this->assertSame( 'http_429: rate limited', $result->error );
		$this->assertSame( 'deepl', $result->provider_id );
	}

	public function test_merge_lets_a_fallback_fill_the_gaps(): void {
		$first = new TranslationBatchResult(
			array( 'a' => new TranslationResult( 'a', 'Hola', 'deepl' ) ),
			array( 'b' ),
			'deepl',
			1,
			30,
			'http_456: partial'
		);

		$second = new TranslationBatchResult(
			array( 'b' => new TranslationResult( 'b', 'Adiós', 'google-translate' ) ),
			array(),
			'google-translate',
			1,
			20
		);

		$merged = $first->merge( $second );

		$this->assertSame( 'Hola', $merged->get( 'a' )->text );
		$this->assertSame( 'Adiós', $merged->get( 'b' )->text );
		$this->assertSame( array(), $merged->failed );
		$this->assertSame( 2, $merged->request_count );
		$this->assertSame( 50, $merged->duration_ms );
		$this->assertSame( 'http_456: partial', $merged->error, 'The first error is preserved for diagnosis.' );
	}

	public function test_merge_keeps_the_earlier_translation(): void {
		$first = new TranslationBatchResult(
			array( 'a' => new TranslationResult( 'a', 'Primero', 'deepl' ) ),
			array()
		);

		$second = new TranslationBatchResult(
			array( 'a' => new TranslationResult( 'a', 'Segundo', 'google-translate' ) ),
			array()
		);

		$this->assertSame( 'Primero', $first->merge( $second )->get( 'a' )->text );
	}
}
