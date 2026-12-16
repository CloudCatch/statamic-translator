<?php

declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Tests\Unit;

use CloudCatch\StatamicTranslator\Support\TextNormalizer;
use PHPUnit\Framework\TestCase;

/**
 * @covers \CloudCatch\StatamicTranslator\Support\TextNormalizer
 */
final class TextNormalizerTest extends TestCase
{
    private TextNormalizer $normalizer;

    protected function setUp(): void
    {
        $this->normalizer = new TextNormalizer;
    }

    public function test_collapses_and_trims_whitespace(): void
    {
        $this->assertSame('Hello world', $this->normalizer->normalize("  Hello \n\t world  "));
    }

    public function test_normalizes_non_breaking_spaces(): void
    {
        $this->assertSame('a b', $this->normalizer->normalize("a\xC2\xA0b"));
    }

    public function test_preserves_internal_punctuation(): void
    {
        $this->assertSame('Free shipping over $50.', $this->normalizer->normalize('Free shipping over $50.'));
    }

    public function test_distinct_content_stays_distinct(): void
    {
        $a = $this->normalizer->normalize('Free shipping over $50');
        $b = $this->normalizer->normalize('Free shipping over $100');
        $this->assertNotSame($a, $b);
    }

    public function test_is_translatable_detects_letters(): void
    {
        $this->assertTrue($this->normalizer->isTranslatable('Add to cart'));
        $this->assertTrue($this->normalizer->isTranslatable('Añadir'));
    }

    public function test_is_translatable_rejects_amounts_with_a_magnitude_letter(): void
    {
        $this->assertFalse($this->normalizer->isTranslatable('$375B'));
        $this->assertFalse($this->normalizer->isTranslatable('$1.2M'));
        $this->assertFalse($this->normalizer->isTranslatable('€2bn'));
        $this->assertFalse($this->normalizer->isTranslatable('13.50 USD'));
        $this->assertFalse($this->normalizer->isTranslatable('USD 500K'));
        $this->assertTrue($this->normalizer->isTranslatable('$375B in services'), 'Words next to a sum are still words.');
        $this->assertTrue($this->normalizer->isTranslatable('$5Beta'), 'A letter that starts a word is not a magnitude.');
    }

    public function test_is_translatable_rejects_non_text(): void
    {
        $this->assertFalse($this->normalizer->isTranslatable('   '));
        $this->assertFalse($this->normalizer->isTranslatable('20%'));
        $this->assertFalse($this->normalizer->isTranslatable('$50.00'));
        $this->assertFalse($this->normalizer->isTranslatable('—'));
    }
}
