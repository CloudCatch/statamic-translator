<?php
declare(strict_types=1);

namespace Localepro\Statamic\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Localepro\Statamic\Language\LanguageConfigRepository;
use Localepro\Statamic\Support\Hooks;
use Localepro\Statamic\Support\RequestContext;
use Localepro\Statamic\Translation\TranslationService;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Serves a site in another language.
 *
 * A request for `/es/about` is rewritten to `/about` before routing, so
 * Statamic renders the page it always would. The finished HTML is then
 * translated on the way out. Nothing here touches the content itself.
 */
final class TranslateResponse
{
    public function __construct(
        private readonly LanguageConfigRepository $config,
        private readonly RequestContext $context,
        private readonly TranslationService $translator
    ) {
    }

    public function handle(Request $request, Closure $next): Response
    {
        $this->context->reset();

        $locale = $this->localeFor($request);

        if ($locale === null) {
            return $next($request);
        }

        $original = $request->getPathInfo();
        $this->context->enter($locale, $original);

        $request  = $this->withoutLanguageSegment($request, $locale);
        $response = $next($request);

        if (! $this->shouldTranslate($request, $response)) {
            return $response;
        }

        return $this->translate($request, $response, $locale);
    }

    /**
     * The language named by the first path segment, if it is one we translate into.
     */
    private function localeFor(Request $request): ?string
    {
        $first = strtok(ltrim($request->getPathInfo(), '/'), '/');

        if ($first === false || $first === '') {
            return null;
        }

        $first = strtolower($first);

        foreach ($this->config->enabled() as $locale) {
            if (strtolower($locale) === $first) {
                return $locale;
            }
        }

        return null;
    }

    /**
     * Rebuild the request as if the language segment was never there.
     */
    private function withoutLanguageSegment(Request $request, string $locale): Request
    {
        $path = '/' . ltrim(substr($request->getPathInfo(), strlen($locale) + 1), '/');
        $uri  = $path . ($request->getQueryString() !== null ? '?' . $request->getQueryString() : '');

        $server                = $request->server->all();
        $server['REQUEST_URI'] = $uri;
        $server['PATH_INFO']   = $path;

        $rewritten = $request->duplicate(null, null, null, null, null, $server);

        app()->instance('request', $rewritten);

        return $rewritten;
    }

    private function shouldTranslate(Request $request, Response $response): bool
    {
        if (! in_array($request->getMethod(), ['GET', 'HEAD'], true)) {
            return false;
        }

        if ($response instanceof BinaryFileResponse || $response instanceof StreamedResponse || $response->isRedirection()) {
            return false;
        }

        if ($response->getStatusCode() < 200 || $response->getStatusCode() >= 500) {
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

        return (bool) Hooks::filter('localepro_should_translate_request', true, $request, $response);
    }

    private function isIgnoredPath(Request $request): bool
    {
        $path = ltrim($request->getPathInfo(), '/');

        foreach ((array) config('localepro.ignore_paths', []) as $pattern) {
            $pattern = ltrim((string) $pattern, '/');

            if ($pattern !== '' && ($pattern === $path || fnmatch($pattern, $path))) {
                return true;
            }
        }

        return false;
    }

    private function translate(Request $request, Response $response, string $locale): Response
    {
        $html = (string) $response->getContent();

        // A page built from visitor-supplied input, or shown to a signed-in user, may only use what
        // memory already holds, so an unbounded set of strings can never be billed to a provider.
        $memoryOnly = $request->query->count() > 0 || $this->signedIn();

        $translated = $memoryOnly
            ? $this->translator->fromMemory(fn (): string => $this->translator->translateHtml($html, $locale))
            : $this->translator->translateHtml($html, $locale);

        $response->setContent($translated);
        $response->headers->set('Content-Language', $locale);
        $response->headers->set('Vary', trim(($response->headers->get('Vary') ? $response->headers->get('Vary') . ', ' : '') . 'Cookie'), true);

        // A page that fell back to source text for a segment must not be stored by a downstream cache.
        if ($this->translator->isUncacheable()) {
            $response->headers->set('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0');
        }

        return $response;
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
