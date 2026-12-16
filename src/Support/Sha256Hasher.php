<?php

declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Support;

use CloudCatch\StatamicTranslator\Contracts\Hasher;

/**
 * Default {@see Hasher} using sha256 over a NUL-delimited identity tuple.
 */
final class Sha256Hasher implements Hasher
{
    /**
     * Hash the identity tuple, NUL-delimited so adjacent fields cannot collide.
     *
     * @param  string  $source_locale  Source locale, e.g. "en".
     * @param  string  $normalized  Normalized source text.
     * @param  string  $context  Context domain (may be empty).
     * @return string Hex hash string.
     */
    public function hash(string $source_locale, string $normalized, string $context): string
    {
        return hash('sha256', $source_locale."\0".$normalized."\0".$context);
    }
}
