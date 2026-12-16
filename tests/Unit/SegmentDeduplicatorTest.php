<?php

declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Tests\Unit;

use CloudCatch\StatamicTranslator\Dto\Segment;
use CloudCatch\StatamicTranslator\Support\SegmentDeduplicator;
use CloudCatch\StatamicTranslator\Support\Sha256Hasher;
use CloudCatch\StatamicTranslator\Support\TextNormalizer;
use PHPUnit\Framework\TestCase;

/**
 * @covers \CloudCatch\StatamicTranslator\Support\SegmentDeduplicator
 */
final class SegmentDeduplicatorTest extends TestCase
{
    private SegmentDeduplicator $dedup;

    protected function setUp(): void
    {
        $this->dedup = new SegmentDeduplicator(new Sha256Hasher, new TextNormalizer);
    }

    public function test_identical_sources_collapse_to_one_entry(): void
    {
        $segments = [
            new Segment('Add to cart'),
            new Segment('Add to cart'),
            new Segment('Checkout'),
        ];

        $unique = $this->dedup->unique($segments, 'en');

        $this->assertCount(2, $unique);
    }

    public function test_whitespace_variants_share_identity(): void
    {
        $segments = [
            new Segment('Add   to   cart'),
            new Segment('Add to cart'),
        ];

        $unique = $this->dedup->unique($segments, 'en');

        $this->assertCount(1, $unique);
    }

    public function test_entries_are_keyed_by_hash_and_carry_source(): void
    {
        $segments = [new Segment('Hello world')];

        $unique = $this->dedup->unique($segments, 'en');
        $entry = reset($unique);

        $this->assertSame('Hello world', $entry['source']);
        $this->assertSame('Hello world', $entry['normalized']);
        $this->assertArrayHasKey($entry['hash'], $unique);
    }

    public function test_empty_normalized_is_skipped(): void
    {
        $segments = [new Segment('   ')];
        $this->assertCount(0, $this->dedup->unique($segments, 'en'));
    }

    public function test_context_separates_identity(): void
    {
        $segments = [
            new Segment('Post', ''),
            new Segment('Post', 'button'),
        ];

        $this->assertCount(2, $this->dedup->unique($segments, 'en'));
    }

    public function test_identity_matches_unique_for_the_same_source(): void
    {
        $unique = $this->dedup->unique([new Segment('Add to cart')], 'en');
        $entry = reset($unique);

        $this->assertSame($entry, $this->dedup->identity('Add to cart', 'en'));
    }

    public function test_identity_skips_empty_normalized(): void
    {
        $this->assertNull($this->dedup->identity('   ', 'en'));
    }
}
