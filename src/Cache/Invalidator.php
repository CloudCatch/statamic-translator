<?php

declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Cache;

use CloudCatch\StatamicTranslator\StaticCaching\StaticPages;

/**
 * Clears cached translations for rows that were written by something other than a page view.
 */
final class Invalidator
{
    public function __construct(
        private readonly TranslationCache $cache,
        private readonly ?StaticPages $pages = null
    ) {}

    /**
     * @param  string[]  $hashes
     */
    public function forget(string $locale, array $hashes): void
    {
        foreach ($hashes as $hash) {
            $this->cache->forget($locale, (string) $hash);
        }
    }

    public function invalidateTranslation(string $locale, string $hash): void
    {
        $this->cache->forget($locale, $hash);

        // Any page in that language might hold the sentence, so none of them can be trusted.
        $this->pages?->flushLanguages([$locale]);
    }

    /**
     * Make every cached translation unreachable.
     */
    public function flushAll(): void
    {
        $this->cache->flush();
        $this->pages?->flushLanguages();
    }
}
