<?php

declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Routing;

use CloudCatch\StatamicTranslator\Language\LanguageConfigRepository;
use CloudCatch\StatamicTranslator\Support\Hooks;
use CloudCatch\StatamicTranslator\Support\RequestContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Response;

/**
 * Sends a first-time visitor to the language their browser asks for.
 *
 * Only source-language URLs redirect, and only for a real browser: crawlers see the page they
 * requested, so the source URL keeps indexing normally. A visitor who picks a language gets a
 * cookie, and the cookie always wins over the header afterwards, so the choice sticks.
 */
final class LanguageRedirector
{
    public const COOKIE = 'translator_locale';

    /**
     * Substrings that identify a crawler well enough for this purpose.
     *
     * @var string[]
     */
    public const BOTS = [
        'bot', 'crawl', 'spider', 'slurp', 'facebookexternalhit', 'embedly', 'quora link preview',
        'pinterest', 'preview', 'wget', 'curl', 'headless', 'lighthouse', 'monitor',
    ];

    public function __construct(
        private readonly RequestContext $context,
        private readonly Router $router,
        private readonly LanguageConfigRepository $config,
        private readonly ExcludedPaths $excluded,
        private readonly SubjectResolver $resolver
    ) {}

    /**
     * Where this request should go instead, or null to stay put.
     *
     * A 302: the source URL stays canonical and the redirect is per visitor.
     */
    public function destination(Request $request): ?string
    {
        $locale = $this->targetLocale($request);

        if ($locale === '') {
            return null;
        }

        $current = $request->fullUrl();
        $destination = $this->router->translatedUrl($current, $locale);

        return $destination === $current ? null : $destination;
    }

    /**
     * The language this request should be sent to, or an empty string to stay put.
     */
    public function targetLocale(Request $request): string
    {
        if (! $this->enabled() || $this->context->isTranslated()) {
            return '';
        }

        if (! in_array($request->getMethod(), ['GET', 'HEAD'], true) || $request->ajax() || $request->expectsJson()) {
            return '';
        }

        if ($this->router->isReservedPath($request->getPathInfo()) || $this->isRobotsOrSitemap($request)) {
            return '';
        }

        if ($this->signedIn() || $this->isBot($request)) {
            return '';
        }

        $enabled = $this->config->enabled();
        $choice = $this->cookieLocale($request);

        // A visitor who picked a language is never second-guessed.
        if ($choice !== '') {
            return in_array($choice, $enabled, true) && $this->canServe($request, $choice) ? $choice : '';
        }

        $preferred = $this->preferredLocale($request, $enabled);

        /**
         * Filter the language a visitor is about to be redirected to.
         *
         * @param  string  $preferred  Target locale, or an empty string to stay put.
         * @param  string[]  $enabled  Enabled target locales.
         */
        $preferred = (string) Hooks::filter('translator_redirect_locale', $preferred, $enabled);

        return $preferred !== '' && $this->canServe($request, $preferred) ? $preferred : '';
    }

    /**
     * Remember the language a visitor is actually reading, so it outranks their browser's header.
     */
    public function remember(Request $request, Response $response): void
    {
        if (! $this->enabled() || ! $this->context->isTranslated()) {
            return;
        }

        $locale = $this->context->current();

        if ($this->cookieLocale($request) === $locale) {
            return;
        }

        // Deliberately not encrypted and not HttpOnly: the choice is public, and a script may read it.
        $response->headers->setCookie(new Cookie(
            self::COOKIE,
            $locale,
            time() + 31536000,
            '/',
            null,
            $request->isSecure(),
            false,
            false,
            Cookie::SAMESITE_LAX
        ));
    }

    /**
     * Send the visitor on with their language remembered, for a choice that arrived from another domain.
     *
     * The address is the one they asked for, without the parameter that carried the choice, so it
     * does not stay in the address bar or get shared.
     */
    public function adoptChoice(Request $request, string $choice): RedirectResponse
    {
        $valid = $choice === $this->config->source() || in_array($choice, $this->config->enabled(), true);

        $query = $request->query->all();
        unset($query[Router::CHOICE]);

        $target = $request->url().($query === [] ? '' : '?'.http_build_query($query));
        $response = redirect()->to($target, 302);

        if ($valid) {
            $response->headers->setCookie(new Cookie(
                self::COOKIE,
                $choice,
                time() + 31536000,
                '/',
                null,
                $request->isSecure(),
                false,
                false,
                Cookie::SAMESITE_LAX
            ));
        }

        return $response;
    }

    public function cookieLocale(Request $request): string
    {
        $value = $request->cookies->get(self::COOKIE);

        return is_string($value) ? trim($value) : '';
    }

    private function enabled(): bool
    {
        return (bool) $this->config->all()['auto_redirect'] && $this->config->enabled() !== [];
    }

    /**
     * Whether the page exists in that language: a 404 or a rule-hidden page is never a destination.
     */
    private function canServe(Request $request, string $locale): bool
    {
        $url = $request->fullUrl();
        $path = $request->getPathInfo();

        // The home page always exists; anything else has to be an entry or a term Statamic knows.
        if ($path !== '/' && $this->resolver->dataFor($url) === null) {
            return false;
        }

        return ! $this->excluded->serves404($url, $locale);
    }

    private function isRobotsOrSitemap(Request $request): bool
    {
        $path = strtolower(ltrim($request->getPathInfo(), '/'));

        return $path === 'robots.txt' || str_contains($path, 'sitemap') || str_ends_with($path, '.xml') || str_ends_with($path, '.txt');
    }

    /**
     * Best enabled language for the browser's Accept-Language header.
     *
     * @param  string[]  $enabled
     */
    private function preferredLocale(Request $request, array $enabled): string
    {
        $header = (string) $request->headers->get('Accept-Language', '');

        if ($header === '' || $enabled === []) {
            return '';
        }

        $source = $this->config->source();
        $best = '';
        $score = 0.0;

        foreach (explode(',', $header) as $part) {
            $chunks = explode(';', trim($part));
            $tag = strtolower(trim($chunks[0]));
            $weight = 1.0;

            if (isset($chunks[1]) && str_starts_with(trim($chunks[1]), 'q=')) {
                $weight = (float) substr(trim($chunks[1]), 2);
            }

            if ($tag === '' || $tag === '*' || $weight <= $score) {
                continue;
            }

            $match = $this->matchLocale($tag, $enabled, $source);

            if ($match === '') {
                continue;
            }

            // The source language winning means the visitor is already in the right place.
            $best = $match === $source ? '' : $match;
            $score = $weight;
        }

        return $best;
    }

    /**
     * Resolve a browser language tag to a configured locale.
     *
     * @param  string[]  $enabled
     */
    private function matchLocale(string $tag, array $enabled, string $source): string
    {
        $candidates = array_merge([$source], $enabled);
        $normalized = str_replace('_', '-', $tag);
        $primary = explode('-', $normalized)[0];

        foreach ($candidates as $locale) {
            if (strtolower(str_replace('_', '-', $locale)) === $normalized) {
                return $locale;
            }
        }

        foreach ($candidates as $locale) {
            if (explode('-', strtolower(str_replace('_', '-', $locale)))[0] === $primary) {
                return $locale;
            }
        }

        return '';
    }

    private function isBot(Request $request): bool
    {
        $agent = strtolower((string) $request->userAgent());

        if ($agent === '') {
            return true;
        }

        foreach (self::BOTS as $bot) {
            if (str_contains($agent, $bot)) {
                return true;
            }
        }

        return false;
    }

    private function signedIn(): bool
    {
        try {
            return Auth::check();
        } catch (\Throwable) {
            return false;
        }
    }
}
