<?php

declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Contracts;

use CloudCatch\StatamicTranslator\Dto\TranslationBatchResult;
use CloudCatch\StatamicTranslator\Dto\TranslationRequest;

/**
 * A fast, deterministic machine-translation service (DeepL, Google, ...).
 *
 * Machine translation is the synchronous path: it runs during the first request
 * for a page and must translate as many segments as possible per network call.
 * Implementations never handle credentials themselves; those come from the
 * WordPress Connectors registry.
 */
interface MachineTranslationProvider
{
    /**
     * Translate many segments in as few network requests as possible.
     *
     * Implementations must preserve request ids across the round trip so callers
     * can map results back to segments, and must never throw: transport and
     * provider errors are reported on the returned batch result.
     *
     * @param  TranslationRequest[]  $segments  Requests keyed by segment id (hash).
     * @param  string  $source_locale  Source locale (WordPress form, e.g. "en" or "en_US").
     * @param  string  $target_locale  Target locale (WordPress form).
     */
    public function translateBatch(array $segments, string $source_locale, string $target_locale): TranslationBatchResult;

    /**
     * Whether this provider can translate the given language pair.
     *
     * @param  string  $source_locale  Source locale.
     * @param  string  $target_locale  Target locale.
     */
    public function supports(string $source_locale, string $target_locale): bool;

    /**
     * Whether the provider is currently configured and usable.
     *
     * Existing translations continue to be served even when this returns false.
     */
    public function isAvailable(): bool;

    /**
     * Stable identifier stored on translation rows and used in logs.
     */
    public function getId(): string;

    /**
     * Human-readable provider name for the admin UI.
     */
    public function getLabel(): string;
}
