<?php

declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\StaticCaching;

use CloudCatch\StatamicTranslator\Language\LanguageConfigRepository;
use CloudCatch\StatamicTranslator\Routing\Router;
use Statamic\StaticCaching\Cacher;
use Statamic\StaticCaching\Cachers\NullCacher;

/**
 * Keeps Statamic's static cache honest about translated pages.
 *
 * A page cached in Spanish is stale when its English source changes, when a translation is
 * corrected, or when the language's settings move. Statamic only knows about the first, and only
 * by the English address, so the rest is done here.
 */
final class StaticPages
{
    public function __construct(private readonly Router $router) {}

    public static function enabled(): bool
    {
        return config('statamic.static_caching.strategy') !== null;
    }

    /**
     * Forget the translated copies of one source address.
     *
     * @param  string  $url  The address, absolute as Statamic reports it or a plain path.
     * @param  string[]  $locales  Languages whose copies to forget.
     */
    public function invalidateVariants(string $url, array $locales): void
    {
        if (! self::enabled() || $locales === [] || $this->router->hasLocalePrefix((string) parse_url($url, PHP_URL_PATH))) {
            return;
        }

        $cacher = $this->cacher();

        if ($cacher instanceof NullCacher) {
            return;
        }

        // Translated slugs mean the address is not just the source one with a prefix, so each variant
        // is built the way a link to the page would be.
        $absolute = preg_match('#^https?://#i', $url) === 1 ? $url : url($url);
        $variants = [];

        foreach ($locales as $locale) {
            $variants[] = $this->router->translatedUrl($absolute, $locale);
        }

        $cacher->invalidateUrls(array_values(array_unique($variants)));
    }

    /**
     * Forget every cached page in a language, or in all of them.
     *
     * Used when something that can change any page in the language changes: a translation, the
     * glossary, the language's settings.
     *
     * @param  string[]|null  $locales
     */
    public function flushLanguages(?array $locales = null): void
    {
        if (! self::enabled()) {
            return;
        }

        $cacher = $this->cacher();

        if ($cacher instanceof NullCacher) {
            return;
        }

        $locales ??= app(LanguageConfigRepository::class)->enabled();
        $segments = array_map(fn (string $locale): string => '/'.$this->router->slugs()->slug($locale), $locales);
        $doomed = [];

        foreach ($cacher->getUrls() as $url) {
            $path = (string) parse_url((string) $url, PHP_URL_PATH);

            foreach ($segments as $segment) {
                if ($path === $segment || str_starts_with($path, $segment.'/')) {
                    $doomed[] = (string) $url;
                    break;
                }
            }
        }

        if ($doomed !== []) {
            $cacher->invalidateUrls($doomed);
        }
    }

    private function cacher(): Cacher
    {
        return app(Cacher::class);
    }
}
