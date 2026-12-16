<?php

declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Dto;

/**
 * A translatable unit extracted from HTML.
 *
 * The hash is intentionally not part of this DTO: identity/hashing is computed by
 * the translation service so the segmenter stays independent of the hashing scheme.
 */
final class Segment
{
    public const TYPE_TEXT = 'text';

    public const TYPE_ATTRIBUTE = 'attribute';

    /**
     * A translatable string found in the page, addressed by its source text.
     *
     * @param  string  $source  Exact (trimmed) translatable source string, keyed on for replacement.
     * @param  string  $context  Context domain (empty in the MVP).
     * @param  string  $type  One of the TYPE_* constants.
     * @param  bool  $is_html  Whether the source is a sentence carrying inline markers.
     */
    public function __construct(
        public readonly string $source,
        public readonly string $context = '',
        public readonly string $type = self::TYPE_TEXT,
        public readonly bool $is_html = false
    ) {}
}
