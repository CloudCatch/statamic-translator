<?php

declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Tests\Unit;

use CloudCatch\StatamicTranslator\Dto\TranslationRequest;
use CloudCatch\StatamicTranslator\Providers\TranslationBatcher;
use PHPUnit\Framework\TestCase;

/**
 * @covers \CloudCatch\StatamicTranslator\Providers\TranslationBatcher
 */
final class TranslationBatcherTest extends TestCase
{
    private TranslationBatcher $batcher;

    protected function setUp(): void
    {
        $this->batcher = new TranslationBatcher;
    }

    /**
     * Build n requests of a given text length.
     *
     * @param  int  $count  Number of requests.
     * @param  int  $length  Source text length.
     * @return array<string, TranslationRequest>
     */
    private function requests(int $count, int $length = 5): array
    {
        $requests = [];
        for ($i = 0; $i < $count; $i++) {
            $id = 'hash-'.$i;
            $requests[$id] = new TranslationRequest($id, str_repeat('a', $length));
        }

        return $requests;
    }

    public function test_everything_fits_in_one_request_when_within_limits(): void
    {
        $chunks = $this->batcher->chunk($this->requests(40), 50, 100000);

        $this->assertCount(1, $chunks);
        $this->assertCount(40, $chunks[0]);
    }

    public function test_segment_count_limit_splits_into_minimum_chunks(): void
    {
        $chunks = $this->batcher->chunk($this->requests(120), 50, 100000);

        $this->assertCount(3, $chunks);
        $this->assertCount(50, $chunks[0]);
        $this->assertCount(50, $chunks[1]);
        $this->assertCount(20, $chunks[2]);
    }

    public function test_byte_budget_splits_chunks(): void
    {
        // 10 segments of 100 bytes with a 250-byte budget: 2 per request.
        $chunks = $this->batcher->chunk($this->requests(10, 100), 50, 250);

        $this->assertCount(5, $chunks);
        $this->assertCount(2, $chunks[0]);
    }

    public function test_segment_ids_are_preserved_across_chunks(): void
    {
        $chunks = $this->batcher->chunk($this->requests(3), 2, 100000);

        $ids = [];
        foreach ($chunks as $chunk) {
            foreach ($chunk as $id => $request) {
                $this->assertSame($id, $request->id);
                $ids[] = $id;
            }
        }

        $this->assertSame(['hash-0', 'hash-1', 'hash-2'], $ids);
    }

    public function test_oversized_segment_is_still_sent_alone(): void
    {
        $chunks = $this->batcher->chunk($this->requests(1, 5000), 50, 100);

        $this->assertCount(1, $chunks);
        $this->assertCount(1, $chunks[0]);
    }

    public function test_empty_input_produces_no_requests(): void
    {
        $this->assertSame([], $this->batcher->chunk([], 50, 1000));
    }
}
