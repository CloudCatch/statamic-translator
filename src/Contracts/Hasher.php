<?php

declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Contracts;

/**
 * Produces a stable identity hash for a translatable segment.
 *
 * Kept behind an interface so the algorithm (currently sha256) can be swapped
 * for a faster one such as xxHash later without touching persistence code.
 */
interface Hasher
{
    /**
     * Hash a segment identity.
     *
     * @param  string  $source_locale  Source locale, e.g. "en".
     * @param  string  $normalized  Normalized source text.
     * @param  string  $context  Context domain (may be empty).
     * @return string Hex hash string.
     */
    public function hash(string $source_locale, string $normalized, string $context): string;
}
