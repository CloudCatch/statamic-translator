<?php

declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Dto;

/**
 * A source string plus its current machine translation, submitted for refinement.
 */
final class TranslationRefinementRequest
{
    /**
     * One segment handed to an AI refiner together with its existing translation.
     *
     * @param  string  $id  Stable identifier (segment hash) preserved across the round trip.
     * @param  string  $source  Source text.
     * @param  string  $current  Current automatic translation to improve.
     * @param  string  $context  Context domain.
     */
    public function __construct(
        public readonly string $id,
        public readonly string $source,
        public readonly string $current,
        public readonly string $context = ''
    ) {}
}
