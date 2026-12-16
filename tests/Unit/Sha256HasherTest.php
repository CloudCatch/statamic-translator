<?php

declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Tests\Unit;

use CloudCatch\StatamicTranslator\Support\Sha256Hasher;
use PHPUnit\Framework\TestCase;

/**
 * @covers \CloudCatch\StatamicTranslator\Support\Sha256Hasher
 */
final class Sha256HasherTest extends TestCase
{
    private Sha256Hasher $hasher;

    protected function setUp(): void
    {
        $this->hasher = new Sha256Hasher;
    }

    public function test_hash_is_stable(): void
    {
        $a = $this->hasher->hash('en', 'Add to cart', '');
        $b = $this->hasher->hash('en', 'Add to cart', '');
        $this->assertSame($a, $b);
        $this->assertSame(64, strlen($a));
    }

    public function test_different_text_produces_different_hash(): void
    {
        $this->assertNotSame(
            $this->hasher->hash('en', 'Add to cart', ''),
            $this->hasher->hash('en', 'Remove from cart', '')
        );
    }

    public function test_context_changes_identity(): void
    {
        $this->assertNotSame(
            $this->hasher->hash('en', 'Post', ''),
            $this->hasher->hash('en', 'Post', 'button')
        );
    }

    public function test_source_locale_changes_identity(): void
    {
        $this->assertNotSame(
            $this->hasher->hash('en', 'Post', ''),
            $this->hasher->hash('fr', 'Post', '')
        );
    }

    public function test_delimiter_prevents_collisions(): void
    {
        // Without a delimiter, ("ab","c") and ("a","bc") could collide.
        $this->assertNotSame(
            $this->hasher->hash('en', 'ab', 'c'),
            $this->hasher->hash('en', 'a', 'bc')
        );
    }
}
