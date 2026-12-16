<?php

declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Dto;

/**
 * A single segment to be translated, addressed by a stable id (hash).
 */
final class TranslationRequest
{
    /**
     * One segment handed to a provider for translation.
     *
     * @param  string  $id  Stable identifier (segment hash) preserved across the round trip.
     * @param  string  $source  Source text to translate.
     * @param  string  $context  Context domain.
     * @param  bool  $is_html  Whether the source is HTML the provider must keep intact.
     * @param  string  $hint  Untranslated text from around the segment -- the page's
     *                        title and description -- that a provider may read to
     *                        disambiguate it. Unlike $context it is not part of the
     *                        segment's identity: the same sentence on two pages is
     *                        still one translation.
     */
    public function __construct(
        public readonly string $id,
        public readonly string $source,
        public readonly string $context = '',
        public readonly bool $is_html = false,
        public readonly string $hint = ''
    ) {}
}
