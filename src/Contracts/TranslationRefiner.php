<?php

declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Contracts;

use CloudCatch\StatamicTranslator\Dto\TranslationBatchResult;
use CloudCatch\StatamicTranslator\Dto\TranslationContext;
use CloudCatch\StatamicTranslator\Dto\TranslationRefinementRequest;

/**
 * An optional layer that improves existing machine translations.
 *
 * Refinement optimizes for context, brand voice, and glossary interpretation
 * rather than speed, so it never runs on the synchronous frontend path.
 */
interface TranslationRefiner
{
    /**
     * Refine existing machine translations using additional context.
     *
     * @param  TranslationRefinementRequest[]  $translations  Requests keyed by segment id (hash).
     * @param  TranslationContext  $context  Locale pair plus optional glossary/voice.
     */
    public function refineBatch(array $translations, TranslationContext $context): TranslationBatchResult;

    /**
     * Whether refinement is currently possible.
     */
    public function isAvailable(): bool;

    /**
     * Stable identifier stored on translation rows and used in logs.
     */
    public function getId(): string;
}
