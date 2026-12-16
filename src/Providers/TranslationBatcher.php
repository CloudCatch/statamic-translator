<?php

declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Providers;

use CloudCatch\StatamicTranslator\Dto\TranslationRequest;

/**
 * Packs missing segments into the fewest provider requests allowed by the
 * provider's limits.
 *
 * The objective is to send as much missing content as safely possible per
 * request: a cold page should cost one external call, not one call per string.
 * Segment ids are preserved so results can be mapped back after the round trip.
 */
final class TranslationBatcher
{
    /**
     * Split segments into chunks respecting a count and a payload-size budget.
     *
     * A single segment larger than the byte budget is still sent on its own; the
     * provider decides whether to accept or reject it.
     *
     * @param  TranslationRequest[]  $segments  Requests keyed by segment id.
     * @param  int  $max_segments  Maximum segments per request.
     * @param  int  $max_bytes  Maximum total text bytes per request.
     * @return array<int, array<string, TranslationRequest>> Chunks of requests, keyed by id.
     */
    public function chunk(array $segments, int $max_segments, int $max_bytes): array
    {
        if ($segments === []) {
            return [];
        }

        $max_segments = max(1, $max_segments);
        $max_bytes = max(1, $max_bytes);

        $chunks = [];
        $current = [];
        $bytes = 0;

        foreach ($segments as $id => $request) {
            $size = strlen($request->source);

            $would_exceed_count = count($current) >= $max_segments;
            $would_exceed_bytes = $current !== [] && ($bytes + $size) > $max_bytes;

            if ($would_exceed_count || $would_exceed_bytes) {
                $chunks[] = $current;
                $current = [];
                $bytes = 0;
            }

            $current[(string) $id] = $request;
            $bytes += $size;
        }

        if ($current !== []) {
            $chunks[] = $current;
        }

        return $chunks;
    }
}
