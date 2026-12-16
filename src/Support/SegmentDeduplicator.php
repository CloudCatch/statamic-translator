<?php

declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Support;

use CloudCatch\StatamicTranslator\Contracts\Hasher;
use CloudCatch\StatamicTranslator\Dto\Segment;

/**
 * Deduplicates extracted segments and computes their identity hashes.
 *
 * Output is keyed by hash so a page with N repeated strings yields at most one
 * lookup/translation per unique string.
 */
final class SegmentDeduplicator
{
    /**
     * Hashing and normalization are injected so either can be swapped out.
     *
     * @param  Hasher  $hasher  Produces segment identity hashes.
     * @param  TextNormalizer  $normalizer  Normalizes source text before it is hashed.
     */
    public function __construct(
        private readonly Hasher $hasher,
        private readonly TextNormalizer $normalizer
    ) {}

    /**
     * Reduce a list of segments to unique entries keyed by hash.
     *
     * @param  Segment[]  $segments  Extracted segments.
     * @param  string  $source_locale  Source locale.
     * @return array<string, array{hash:string, source:string, normalized:string, context:string, is_html:bool}>
     */
    public function unique(array $segments, string $source_locale): array
    {
        $unique = [];

        foreach ($segments as $segment) {
            $normalized = $this->normalizer->normalize($segment->source);
            if ($normalized === '') {
                continue;
            }

            $hash = $this->hasher->hash($source_locale, $normalized, $segment->context);

            if (isset($unique[$hash])) {
                continue;
            }

            $unique[$hash] = [
                'hash' => $hash,
                'source' => $segment->source,
                'normalized' => $normalized,
                'context' => $segment->context,
                'is_html' => $segment->is_html,
            ];
        }

        return $unique;
    }

    /**
     * Identity for one source string, using the same hash as {@see unique()}.
     *
     * Used on the miss path to look up a peeled skeleton without re-extracting
     * the document.
     *
     * @param  string  $source  Source string.
     * @param  string  $source_locale  Source locale.
     * @param  string  $context  Segment context.
     * @param  bool  $is_html  Whether the string carries markup.
     * @return array{hash:string, source:string, normalized:string, context:string, is_html:bool}|null
     */
    public function identity(string $source, string $source_locale, string $context = '', bool $is_html = false): ?array
    {
        $normalized = $this->normalizer->normalize($source);
        if ($normalized === '') {
            return null;
        }

        $hash = $this->hasher->hash($source_locale, $normalized, $context);

        return [
            'hash' => $hash,
            'source' => $source,
            'normalized' => $normalized,
            'context' => $context,
            'is_html' => $is_html,
        ];
    }
}
