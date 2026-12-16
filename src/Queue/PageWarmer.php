<?php

declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Queue;

use CloudCatch\StatamicTranslator\Routing\ExcludedPaths;
use CloudCatch\StatamicTranslator\Routing\Router;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Statamic\Contracts\Entries\Entry;

/**
 * Translates a page before a visitor asks for it, by requesting it the way a visitor would.
 *
 * Going through the real request stack means the warmed page is exactly what a visitor gets,
 * including the static cache entry. Providers are called here, in the background, so nobody waits.
 */
final class PageWarmer
{
    public const ATTRIBUTE = 'translator.warm';

    public function __construct(
        private readonly Router $router,
        private readonly ExcludedPaths $excluded
    ) {}

    /**
     * Whether an entry is source text worth warming. A version written in another language is
     * served as written; translating it as though it were the source fills the memory with nonsense.
     */
    public static function warmable(Entry $entry): bool
    {
        return $entry->published() && $entry->isRoot() && $entry->absoluteUrl() !== null;
    }

    /**
     * @return int|null The response status, or null when the page does not exist in that language.
     */
    public function warm(string $sourceUrl, string $locale): ?int
    {
        if ($this->excluded->serves404($sourceUrl, $locale)) {
            return null;
        }

        $request = Request::create($this->router->translatedUrl($sourceUrl, $locale), 'GET', [], [], [], [
            'HTTP_ACCEPT' => 'text/html',
            'HTTP_USER_AGENT' => 'Statamic-Translator-Warmer',
        ]);
        $request->attributes->set(self::ATTRIBUTE, true);

        $previous = app()->bound('request') ? app('request') : null;

        try {
            $kernel = app(Kernel::class);
            $response = $kernel->handle($request);
            $kernel->terminate($request, $response);

            return $response->getStatusCode();
        } finally {
            if ($previous !== null) {
                app()->instance('request', $previous);
            }
        }
    }
}
