<?php
declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Frontend;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use CloudCatch\StatamicTranslator\Language\LanguageConfigRepository;
use CloudCatch\StatamicTranslator\Routing\ExcludedPaths;
use CloudCatch\StatamicTranslator\Routing\LanguageRedirector;
use CloudCatch\StatamicTranslator\Routing\Router;
use CloudCatch\StatamicTranslator\StaticCaching\StaticPages;
use CloudCatch\StatamicTranslator\Support\RequestContext;

/**
 * The browser's half of the first-visit redirect.
 *
 * A page served from the static cache never reaches PHP, so neither the Accept-Language redirect
 * nor the cookie that remembers a choice can run there. With static caching on, the page carries a
 * small script that does both in the browser, and the cached HTML stays the same for everyone.
 */
final class ClientRedirect
{
    public function __construct(
        private readonly LanguageConfigRepository $config,
        private readonly RequestContext $context,
        private readonly Router $router,
        private readonly ExcludedPaths $excluded,
        private readonly string $directory
    ) {
    }

    /**
     * The `<script>` element for this page, or an empty string when the server handles it.
     */
    public function scriptTag(Request $request, int $status): string
    {
        $settings = $this->config->all();

        if (! StaticPages::enabled() || ! $settings['auto_redirect'] || $this->config->enabled() === []) {
            return '';
        }

        $locale   = $this->context->current();
        $remember = $this->context->isTranslated() && $locale !== '';
        $redirect = ! $remember && $this->mayRedirect($request, $status);
        $urls     = [];

        if ($redirect) {
            $current = $request->fullUrl();

            foreach ($this->config->enabled() as $enabled) {
                if (! $this->excluded->serves404($current, $enabled)) {
                    $urls[$enabled] = $this->router->translatedUrl($current, $enabled);
                }
            }
        }

        $source = @file_get_contents(rtrim($this->directory, '/') . '/redirect.js');

        if ($source === false) {
            return '';
        }

        $config = [
            'cookie'   => LanguageRedirector::COOKIE,
            'maxAge'   => 31536000,
            'path'     => '/',
            'domain'   => '',
            'secure'   => $request->isSecure(),
            'locale'   => $remember ? $locale : '',
            'source'   => $this->config->source(),
            'enabled'  => array_values($this->config->enabled()),
            'urls'     => $urls,
            'redirect' => $redirect && $urls !== [],
            'bots'     => LanguageRedirector::BOTS,
        ];

        $json = json_encode($config, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE);

        return '<script id="translator-redirect-js">window.translatorLocale=' . $json . ';' . $source . '</script>' . "\n";
    }

    private function mayRedirect(Request $request, int $status): bool
    {
        if ($status !== 200 || ! in_array($request->getMethod(), ['GET', 'HEAD'], true)) {
            return false;
        }

        if ($this->router->isReservedPath($request->getPathInfo()) || $request->query->has('token')) {
            return false;
        }

        try {
            return ! Auth::check();
        } catch (\Throwable) {
            return true;
        }
    }
}
