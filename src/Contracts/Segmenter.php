<?php

declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Contracts;

use CloudCatch\StatamicTranslator\Dto\Segment;

/**
 * Extracts translatable segments from HTML and re-applies translations.
 *
 * The MVP implementation is text-node oriented, but the interface is designed so
 * a richer placeholder-based segmenter (preserving inline markup) can replace it
 * without changing persistence or translation APIs.
 */
interface Segmenter
{
    /**
     * Extract unique translatable segments from an HTML document.
     *
     * @param  string  $html  Full HTML.
     * @return Segment[] Extracted segments (may contain duplicates by source).
     */
    public function extract(string $html): array;

    /**
     * Re-render HTML replacing translatable segments with their translations.
     *
     * @param  string  $html  Full HTML.
     * @param  array<string, string>  $translations  Map of source string => translated string.
     * @return string Translated HTML. Untranslated segments are left unchanged.
     */
    public function replace(string $html, array $translations): string;
}
