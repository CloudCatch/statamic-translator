<?php

declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Http\Middleware;

use Closure;
use CloudCatch\StatamicTranslator\Database\PageModeRepository;
use CloudCatch\StatamicTranslator\Frontend\ClientRedirect;
use CloudCatch\StatamicTranslator\Frontend\FloatingSwitcher;
use CloudCatch\StatamicTranslator\Frontend\Switcher;
use CloudCatch\StatamicTranslator\Frontend\SwitcherAssets;
use CloudCatch\StatamicTranslator\HTML\AutoRegions;
use CloudCatch\StatamicTranslator\HTML\LinkRewriter;
use CloudCatch\StatamicTranslator\Language\LanguageConfigRepository;
use CloudCatch\StatamicTranslator\Multisite\LocalizedSites;
use CloudCatch\StatamicTranslator\Queue\PageWarmer;
use CloudCatch\StatamicTranslator\Routing\ExcludedPaths;
use CloudCatch\StatamicTranslator\Routing\LanguageRedirector;
use CloudCatch\StatamicTranslator\Routing\Router;
use CloudCatch\StatamicTranslator\Routing\SubjectResolver;
use CloudCatch\StatamicTranslator\SEO\SeoManager;
use CloudCatch\StatamicTranslator\SEO\SitemapLocalizer;
use CloudCatch\StatamicTranslator\StaticCaching\LanguageAwareApplicationCacher;
use CloudCatch\StatamicTranslator\Support\Hooks;
use CloudCatch\StatamicTranslator\Support\Locales;
use CloudCatch\StatamicTranslator\Support\RequestContext;
use CloudCatch\StatamicTranslator\Translation\DynamicResponses;
use CloudCatch\StatamicTranslator\Translation\TranslationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Statamic\Contracts\Entries\Entry;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Serves a site in another language.
 *
 * A request for `/es/about` is rewritten to `/about` before routing, so Statamic renders the
 * page it always would. The finished HTML is then translated on the way out, its links are
 * kept inside the language, and its head says which language it is in. Nothing here touches
 * the content itself.
 */
final class TranslateResponse
{
    public function __construct(
        private readonly LanguageConfigRepository $config,
        private readonly RequestContext $context,
        private readonly Router $router,
        private readonly ExcludedPaths $excluded,
        private readonly LinkRewriter $links,
        private readonly SeoManager $seo,
        private readonly Switcher $switcher,
        private readonly FloatingSwitcher $floating,
        private readonly SwitcherAssets $assets,
        private readonly TranslationService $translator,
        private readonly LanguageRedirector $redirector,
        private readonly SitemapLocalizer $sitemaps,
        private readonly ClientRedirect $clientRedirect,
        private readonly DynamicResponses $dynamic,
        private readonly PageModeRepository $modes,
        private readonly LocalizedSites $sites,
        private readonly SubjectResolver $resolver,
        private readonly AutoRegions $regions
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $this->context->reset();
        $this->switcher->reset();
        $this->assets->reset();

        $this->context->configure($this->config->source(), $this->config->enabled());

        if ($this->config->enabled() === [] || ! $this->isFrontendRequest($request)) {
            return $next($request);
        }

        // A language chosen on another domain arrives as a parameter; keep it as a cookie here.
        $choice = $request->query->get(Router::CHOICE);

        if (is_string($choice) && $choice !== '' && in_array($request->getMethod(), ['GET', 'HEAD'], true)) {
            return $this->redirector->adoptChoice($request, $choice);
        }

        $uri = $request->getRequestUri();
        $path = (string) parse_url($uri, PHP_URL_PATH);
        $detected = $this->router->detect($path);

        if ($detected === null) {
            // A URL written before a language was renamed goes to where the language lives now.
            // 301: the old segment is not a second address for the page, it is the address it used to have.
            $canonical = $this->router->canonicalSlugUrl($uri);

            if ($canonical !== '') {
                return redirect()->to($canonical, 301);
            }

            // A page Statamic serves from a site of its own, such as a Spanish domain, is a page in that
            // language even though nothing in its address says so.
            $own = $this->sites->forRequest($request->fullUrl(), $this->config->enabled());

            if ($own !== null) {
                return $this->handleOwnSite($request, $next, $own['locale'], $own['entry']);
            }

            $this->context->setSourceUrl($request->fullUrl());

            return $this->finish($request, $next($request));
        }

        $locale = $detected['locale'];

        $this->context->setCurrentLocale($locale);
        $this->context->setOriginalPath($path);

        // Statamic's own endpoints are never reached through a language, so this URL addresses
        // nothing. Left alone it would 404 in the language the visitor was reading.
        if ($this->router->isReservedPath($detected['path'])) {
            abort(404);
        }

        // A page somebody wrote for this language is served as it is, under the address its own
        // localization has. Looked up by the address as typed, before the language segment is dropped.
        $handwritten = $this->handwrittenPage($request, $locale);

        if ($handwritten !== null) {
            $this->context->setSourceUrl($handwritten);
            $this->context->setTranslateOutput(false);
            $this->context->setHandwritten(true);

            return $this->finish($request, $next($request));
        }

        $query = $request->getQueryString();
        $sourceUrl = url($detected['path']).($query !== null && $query !== '' ? '?'.$query : '');

        $this->context->setSourceUrl($sourceUrl);
        $this->context->setTranslateOutput(true);

        $rule = $this->excluded->matching($sourceUrl, $locale);

        if ($rule !== null) {
            $this->context->setHideSwitcher($rule['hide_switcher']);

            if ($rule['behavior'] === ExcludedPaths::REDIRECT) {
                // 302, not 301: a rule is a setting somebody can change this afternoon, and a permanent
                // redirect would outlive it in every browser cache that saw it.
                return redirect()->to($sourceUrl, 302);
            }

            if ($rule['behavior'] === ExcludedPaths::NOT_FOUND) {
                abort(404);
            }

            // Not translated: reachable and unchanged, just in the source language.
            $this->context->setTranslateOutput(false);
            $this->context->setServesSourceText(true);
        }

        // The source address of a page that is written by hand in this language leads there.
        $own = $this->handwrittenAddress($sourceUrl, $locale);

        if ($own !== null) {
            return redirect()->to($own, 302);
        }

        // Reached by the source slug under the prefix: send it on to the translated address.
        $canonical = $this->router->translatedSlugRedirect($locale, $path);

        if ($canonical !== null) {
            return redirect()->to($canonical, 301);
        }

        $request = $this->withoutLanguageSegment($request, $detected['path']);

        return $this->finish($request, $next($request));
    }

    /**
     * The source address of the page this request is for, when its localization was written by hand.
     *
     * Null for anything else, which is nearly every request.
     */
    private function handwrittenPage(Request $request, string $locale): ?string
    {
        if (! $this->modes->anyCustom()) {
            return null;
        }

        $site = $this->sites->forLocale($locale);

        if ($site === null) {
            return null;
        }

        $data = $this->resolver->dataFor($request->fullUrl());

        if (! $data instanceof Entry || $data->locale() !== $site->handle() || ! $data->published()) {
            return null;
        }

        $root = $data->root();

        if ($this->modes->modeFor('entry', (string) $root->id(), $locale) !== PageModeRepository::CUSTOM) {
            return null;
        }

        return (string) $root->absoluteUrl();
    }

    /**
     * Where the hand-written version of a source address lives, or null when it has none.
     */
    private function handwrittenAddress(string $sourceUrl, string $locale): ?string
    {
        if (! $this->modes->anyCustom() || $this->sites->forLocale($locale) === null) {
            return null;
        }

        $data = $this->resolver->dataFor($sourceUrl);

        if (! $data instanceof Entry
            || $this->modes->modeFor('entry', (string) $data->root()->id(), $locale) !== PageModeRepository::CUSTOM) {
            return null;
        }

        $local = $this->sites->localization($data, $locale);

        return $local === null ? null : (string) $local->absoluteUrl();
    }

    /**
     * Only the public site is translated: never the control panel, the API or a console command.
     */
    private function isFrontendRequest(Request $request): bool
    {
        return ! app()->runningInConsole() || app()->runningUnitTests() || $request->attributes->get(PageWarmer::ATTRIBUTE, false) === true;
    }

    /**
     * A page Statamic serves from a site of its own, such as a Spanish domain.
     *
     * Written by hand, it is served exactly as written. Left on automatic translation, the domain shows
     * the original page translated, the same as the language prefix would: the entry on that site is a
     * copy that nobody chose to use, and the request is answered from the original's own address.
     *
     * @param  Entry  $entry  The entry on the language's own site.
     */
    private function handleOwnSite(Request $request, Closure $next, string $locale, $entry): Response
    {
        $root = $entry->root();

        $this->context->setCurrentLocale($locale);
        $this->context->setSourceUrl((string) $root->absoluteUrl());

        if ($this->modes->modeFor('entry', (string) $root->id(), $locale) === PageModeRepository::CUSTOM) {
            $this->context->setOwnUrl($request->url());
            $this->context->setTranslateOutput(false);
            $this->context->setHandwritten(true);

            return $this->finish($request, $next($request));
        }

        $sourceUrl = (string) $root->absoluteUrl();
        $rule = $this->excluded->matching($sourceUrl, $locale);

        if ($rule !== null && $rule['behavior'] === ExcludedPaths::NOT_FOUND) {
            abort(404);
        }

        $this->context->setTranslateOutput(true);
        $this->context->setOriginalPath((string) parse_url($request->getRequestUri(), PHP_URL_PATH));

        if ($rule !== null) {
            $this->context->setHideSwitcher($rule['hide_switcher']);

            if ($rule['behavior'] === ExcludedPaths::NOT_TRANSLATED) {
                $this->context->setTranslateOutput(false);
                $this->context->setServesSourceText(true);
            }
        }

        return $this->finish($request, $next($this->asOriginal($request, $sourceUrl)));
    }

    /**
     * The same request, answered from the original page's address instead of this site's copy of it.
     */
    private function asOriginal(Request $request, string $sourceUrl): Request
    {
        $parts = parse_url($sourceUrl);
        $path = (string) ($parts['path'] ?? '/');
        $query = $request->getQueryString();

        $server = $request->server->all();
        $server['HTTP_HOST'] = ($parts['host'] ?? $request->getHost()).(isset($parts['port']) ? ':'.$parts['port'] : '');
        $server['SERVER_NAME'] = $parts['host'] ?? $request->getHost();
        $server['HTTPS'] = ($parts['scheme'] ?? 'http') === 'https' ? 'on' : 'off';
        $server['REQUEST_URI'] = $path.($query !== null && $query !== '' ? '?'.$query : '');
        $server['PATH_INFO'] = $path;

        $rewritten = $request->duplicate(null, null, null, null, null, $server);

        $rewritten->attributes->set(LanguageAwareApplicationCacher::ORIGINAL_URI, $request->getUri());

        app()->instance('request', $rewritten);

        return $rewritten;
    }

    /**
     * Rebuild the request as if the language segment was never there.
     */
    private function withoutLanguageSegment(Request $request, string $path): Request
    {
        $query = $request->getQueryString();
        $uri = $path.($query !== null && $query !== '' ? '?'.$query : '');

        $server = $request->server->all();
        $server['REQUEST_URI'] = $uri;
        $server['PATH_INFO'] = $path;

        $rewritten = $request->duplicate(null, null, null, null, null, $server);

        // The static cache must key the page by what the visitor typed, not by what Statamic routes.
        $rewritten->attributes->set(LanguageAwareApplicationCacher::ORIGINAL_URI, $request->getUri());

        app()->instance('request', $rewritten);

        return $rewritten;
    }

    private function finish(Request $request, Response $response): Response
    {
        if ($response->isRedirection()) {
            return $this->keepLanguageOnRedirect($response);
        }

        if ($this->isSitemap($request, $response)) {
            $response->setContent($this->sitemaps->localize((string) $response->getContent()));

            return $response;
        }

        if ($this->dynamic->handles($request, $response)) {
            $this->dynamic->translate($request, $response);

            return $response;
        }

        $this->addHeaders($response);
        $this->redirector->remember($request, $response);

        if (! $this->isTranslatablePage($request, $response)) {
            return $response;
        }

        $html = (string) $response->getContent();
        $locale = $this->context->current();

        // Template text a hand-written page marked for translation. Everywhere else the marks are just removed.
        if ($this->regions->has($html)) {
            $html = $this->context->isHandwritten() && $this->context->isTranslated()
                ? $this->regions->translate($html, fn (string $fragment): string => $this->translateFragment($fragment, $request, $locale))
                : $this->regions->strip($html);
        }

        if ($this->context->isTranslated()) {
            if ($this->context->shouldTranslateOutput()) {
                // A page built from visitor-supplied input, or shown to a signed-in user, may only use
                // what memory already holds, so an unbounded set of strings can never be billed to a provider.
                $memoryOnly = $request->query->count() > 0 || $this->signedIn();

                $html = $memoryOnly
                    ? $this->translator->fromMemory(fn (): string => $this->translator->translateHtml($html, $locale))
                    : $this->translator->translateHtml($html, $locale);
            }

            // A page on a site of its own was written with that site's own addresses.
            if ($this->context->ownUrl() === '') {
                $html = $this->links->rewrite($html, $locale);
            }
        }

        // Last, so nothing above can touch what the switcher and the head signals contribute. The
        // corner switcher is asked first: rendering it is what tells the assets a switcher is here.
        $floating = $this->floatingMarkup();
        $head = $this->clientRedirect->scriptTag($request, $response->getStatusCode()).$this->assets->styleTag();
        $body = $this->assets->scriptTag().$floating;

        $response->setContent($this->seo->apply($html, $head, $body));

        // A page that fell back to source text for a segment must not be stored by a downstream cache.
        if ($this->translator->isUncacheable()) {
            $response->headers->set('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0');
        }

        return $response;
    }

    /**
     * Translate a marked region of a hand-written page, from memory only when the page is built from
     * visitor input or shown to someone signed in, as a whole page would be.
     */
    private function translateFragment(string $fragment, Request $request, string $locale): string
    {
        $memoryOnly = $request->query->count() > 0 || $this->signedIn();

        return $memoryOnly
            ? $this->translator->fromMemory(fn (): string => $this->translator->translateHtml($fragment, $locale))
            : $this->translator->translateHtml($fragment, $locale);
    }

    private function isSitemap(Request $request, Response $response): bool
    {
        return $request->getMethod() === 'GET'
            && $response->getStatusCode() === 200
            && ! $this->context->isTranslated()
            && SitemapLocalizer::isSitemapPath($request->getPathInfo())
            && str_contains(strtolower((string) $response->headers->get('Content-Type', '')), 'xml');
    }

    private function floatingMarkup(): string
    {
        $markup = $this->floating->markup();

        // Rendering it is what tells the assets a switcher is on the page.
        return $markup === '' ? '' : $markup."\n";
    }

    /**
     * The page's own redirects stay inside the language the visitor is reading.
     *
     * A form posted to `/es/contact` redirects to `/thanks`; without this the visitor lands in the
     * source language. A rule that redirects out of a language is the exception, or the target would
     * be put straight back in.
     */
    private function keepLanguageOnRedirect(Response $response): Response
    {
        if (! $this->context->isTranslated()) {
            return $response;
        }

        $location = (string) $response->headers->get('Location');

        if ($location === '' || $this->router->hasLocalePrefix((string) parse_url($location, PHP_URL_PATH))) {
            return $response;
        }

        $host = parse_url($location, PHP_URL_HOST);

        if (is_string($host) && strcasecmp($host, (string) parse_url(url('/'), PHP_URL_HOST)) !== 0) {
            return $response;
        }

        $rule = $this->excluded->matching($location, $this->context->current());

        if ($rule !== null && $rule['behavior'] !== ExcludedPaths::NOT_TRANSLATED) {
            return $response;
        }

        $response->headers->set('Location', $this->router->translatedUrl($location, $this->context->current()));

        return $response;
    }

    private function addHeaders(Response $response): void
    {
        $response->headers->set('Content-Language', Locales::bcp47($this->context->current()));

        if ($this->config->all()['auto_redirect']) {
            $vary = (string) $response->headers->get('Vary', '');

            foreach (['Accept-Language', 'Cookie'] as $axis) {
                if (! str_contains(strtolower($vary), strtolower($axis))) {
                    $vary = $vary === '' ? $axis : $vary.', '.$axis;
                }
            }

            $response->headers->set('Vary', $vary);
        }
    }

    private function isTranslatablePage(Request $request, Response $response): bool
    {
        if (! in_array($request->getMethod(), ['GET', 'HEAD'], true)) {
            return false;
        }

        if ($response instanceof BinaryFileResponse || $response instanceof StreamedResponse) {
            return false;
        }

        $status = $response->getStatusCode();

        if ($status < 200 || $status >= 500) {
            return false;
        }

        if (! str_contains(strtolower((string) $response->headers->get('Content-Type', '')), 'text/html')) {
            return false;
        }

        if ($this->isIgnoredPath($request)) {
            return false;
        }

        // Live preview and tokenised previews show unpublished content, which must never reach a provider.
        if ($request->headers->has('X-Statamic-Live-Preview') || $request->query->has('token')) {
            return false;
        }

        return (bool) Hooks::filter('translator_should_translate_request', true, $request, $response);
    }

    private function isIgnoredPath(Request $request): bool
    {
        $path = ltrim($request->getPathInfo(), '/');

        // A site may serve the control panel from any path, so the configured route is always ignored.
        $cp = trim((string) config('statamic.cp.route', 'cp'), '/');

        if ($cp !== '' && ($path === $cp || str_starts_with($path, $cp.'/'))) {
            return true;
        }

        foreach ((array) config('translator.ignore_paths', []) as $pattern) {
            $pattern = ltrim((string) $pattern, '/');

            if ($pattern !== '' && ($pattern === $path || fnmatch($pattern, $path))) {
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
