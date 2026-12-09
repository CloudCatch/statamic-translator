<?php
declare(strict_types=1);

namespace Localepro\Statamic\Cache;

/**
 * Clears cached translations for rows that were written by something other than a page view.
 */
final class Invalidator
{
    public function __construct(private readonly TranslationCache $cache)
    {
    }

    /**
     * @param string[] $hashes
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
    }

    /**
     * Make every cached translation unreachable.
     */
    public function flushAll(): void
    {
        $this->cache->flush();
    }
}
