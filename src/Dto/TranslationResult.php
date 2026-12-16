<?php

declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Dto;

/**
 * The translated text for a requested segment id.
 *
 * Provider attribution travels with the result because a fallback chain can
 * resolve different segments of the same page through different services.
 */
final class TranslationResult
{
    /**
     * One translated segment as handed back by a provider.
     *
     * @param  string  $id  Segment identifier matching the originating request.
     * @param  string  $text  Translated text.
     * @param  string  $provider  Provider that produced the translation.
     * @param  string  $model  Model identifier, when the provider reports one.
     */
    public function __construct(
        public readonly string $id,
        public readonly string $text,
        public readonly string $provider = '',
        public readonly string $model = ''
    ) {}
}
