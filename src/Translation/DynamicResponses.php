<?php

declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Translation;

use CloudCatch\StatamicTranslator\Json\JsonRules;
use CloudCatch\StatamicTranslator\Json\JsonTranslator;
use CloudCatch\StatamicTranslator\Language\LanguageConfigRepository;
use CloudCatch\StatamicTranslator\Routing\Router;
use CloudCatch\StatamicTranslator\Support\Hooks;
use CloudCatch\StatamicTranslator\Support\Locales;
use CloudCatch\StatamicTranslator\Support\RequestContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Translates what a page loads after it has rendered: the REST API, GraphQL and any other JSON.
 *
 * A headless front end or a script fetching `/api/collections/pages/entries` is reading the same
 * content as the page, so it should read it in the same language. The caller says which with an
 * `X-Translator-Locale` header, or by the page it is calling from (`Referer`), since a URL under
 * `/api` has no language of its own.
 *
 * Off by default (`dynamic`), because these endpoints carry machine traffic as well as visible
 * text, and the difference between the two is a judgement encoded in {@see JsonRules}.
 * Always answers from memory: a caller can hit these endpoints without limit, so they never get to
 * spend a provider. A response with a string memory could not answer goes out whole in the source
 * language, because a translated title beside an English excerpt looks finished and nobody reports it.
 */
final class DynamicResponses
{
    public const HEADER = 'X-Translator-Locale';

    private const VARIES_ON = [self::HEADER, 'Referer', 'Cookie'];

    public function __construct(
        private readonly LanguageConfigRepository $config,
        private readonly RequestContext $context,
        private readonly Router $router,
        private readonly TranslationService $translator,
        private readonly JsonTranslator $json
    ) {}

    public function handles(Request $request, Response $response): bool
    {
        if (! $this->config->all()['dynamic'] || $this->config->enabled() === []) {
            return false;
        }

        if (! str_contains(strtolower((string) $response->headers->get('Content-Type', '')), 'json')) {
            return false;
        }

        return $response->getStatusCode() < 500 && $this->eligible($request);
    }

    /**
     * Translate the response in place, or leave it as it was.
     */
    public function translate(Request $request, Response $response): void
    {
        $response->headers->set('Vary', $this->vary((string) $response->headers->get('Vary', '')));

        $locale = $this->locale($request);

        if ($locale === '') {
            return;
        }

        $response->headers->set('Content-Language', Locales::bcp47($locale));

        $body = (string) $response->getContent();

        /**
         * Filter whether a dynamic response may wait for a translation provider. Off by default.
         *
         * Think twice before turning it on for a route an anonymous caller can write to: whatever
         * their input is echoed back as would be sent to the provider and stored.
         */
        $immediate = (bool) Hooks::filter('translator_dynamic_translate_immediately', false, $locale, $request->path());

        $before = $this->translator->deferred();
        $result = $immediate
            ? $this->json->translateDocument($body, $locale)
            : $this->translator->fromMemory(fn (): string => $this->json->translateDocument($body, $locale));

        if (! $immediate && $this->translator->deferred() > $before) {
            // Whole or nothing, unless the site says a partial answer is better for this route.
            if (! Hooks::filter('translator_dynamic_partial_response', false, $request->path())) {
                return;
            }
        }

        if ($result !== $body) {
            $response->setContent($result);
            $response->headers->remove('Content-Length');
        }
    }

    private function eligible(Request $request): bool
    {
        $path = '/'.ltrim($request->getPathInfo(), '/');

        // Never the control panel, the addon's own screens or the people who sign in to them.
        foreach ([(string) config('statamic.cp.route', 'cp'), '!'] as $reserved) {
            $reserved = '/'.trim($reserved, '/');

            if ($path === $reserved || str_starts_with($path, $reserved.'/')) {
                return false;
            }
        }

        if ($this->signedIn()) {
            return false;
        }

        $method = strtoupper($request->getMethod());

        if (! in_array($method, ['GET', 'HEAD'], true)) {
            // GraphQL queries travel in a POST body; any other write answers an author.
            $graphql = $path === '/graphql' || str_starts_with($path, '/graphql/');

            if (! $graphql && ! Hooks::filter('translator_translate_write', false, $path, $request)) {
                return false;
            }
        }

        return $request->query->get('context') !== 'edit'
            && (bool) Hooks::filter('translator_translate_json_response', true, $path, $request);
    }

    /**
     * The language the caller is reading, or an empty string for the source language.
     */
    private function locale(Request $request): string
    {
        $locale = $this->context->isTranslated() ? $this->context->current() : $this->declared($request);

        return $locale !== '' && $locale !== $this->config->source() && in_array($locale, $this->config->enabled(), true) ? $locale : '';
    }

    private function declared(Request $request): string
    {
        $header = trim((string) $request->headers->get(self::HEADER, ''));

        if ($header !== '') {
            return $header;
        }

        $referer = (string) $request->headers->get('Referer', '');
        $host = parse_url($referer, PHP_URL_HOST);

        // Only a page of this site says anything about the language its visitor is reading.
        if (! is_string($host) || strcasecmp($host, $request->getHost()) !== 0) {
            return '';
        }

        $detected = $this->router->detect((string) parse_url($referer, PHP_URL_PATH));

        return $detected['locale'] ?? '';
    }

    private function vary(string $existing): string
    {
        $named = array_values(array_filter(array_map('trim', explode(',', $existing))));
        $seen = array_map('strtolower', $named);

        foreach (self::VARIES_ON as $header) {
            if (! in_array(strtolower($header), $seen, true)) {
                $named[] = $header;
            }
        }

        return implode(', ', $named);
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
