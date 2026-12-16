<?php

declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\HTML;

use CloudCatch\StatamicTranslator\Routing\Router;
use CloudCatch\StatamicTranslator\Support\Hooks;
use CloudCatch\StatamicTranslator\Support\Locales;
use CloudCatch\StatamicTranslator\Support\MetricsCollector;
use CloudCatch\StatamicTranslator\Support\RequestContext;

/**
 * Keeps a visitor inside the language they are reading.
 *
 * WordPress renders every internal link in the source language, so on /es/ a menu
 * item still points at /about/ and one click drops the visitor back into English.
 * This pass runs over the finished HTML and prefixes internal links with the
 * current locale, the same job Weglot does with its regex link replacement.
 *
 * Only same-site navigational URLs are touched. Anything that would break if it
 * moved — assets, admin, the REST API, downloads, other hosts, anchors, mailto:
 * — is left exactly as rendered, and URLs that already carry a locale prefix are
 * skipped so the pass is safe to run twice.
 *
 * The same pass corrects the head metadata that names the page's own language or
 * address, since an SEO plugin writes those from the site language and has no idea
 * which locale is being served.
 */
final class LinkRewriter
{
    /**
     * Attributes rewritten per element.
     *
     * Keys are upper-case tag names, values the attribute holding the URL.
     */
    private const ATTRIBUTES = [
        'A' => 'href',
        'AREA' => 'href',
        'FORM' => 'action',
    ];

    /**
     * `rel` values whose `<link>` href points at a page rather than an asset.
     *
     * Alternates are excluded on purpose: the SEO manager already emits hreflang
     * links for every locale and they must keep pointing at their own language.
     */
    private const LINK_RELS = ['canonical', 'next', 'prev', 'shortlink'];

    /**
     * Social metadata naming the page's own address.
     */
    private const URL_META = ['og:url', 'twitter:url'];

    /**
     * Paths that belong to WordPress itself rather than to the translated site.
     *
     * The REST prefix is not in this list because it is not fixed: a site can
     * rename it via `rest_url_prefix`, so it is read live in {@see self::reservedPaths()}
     * instead of assumed to be "wp-json".
     */
    private const RESERVED = [
        '/wp-admin',
        '/wp-login.php',
        '/wp-cron.php',
        '/wp-content',
        '/wp-includes',
        '/xmlrpc.php',
    ];

    /**
     * Extensions that mark a URL as a file to download rather than a page to visit.
     */
    private const FILE_EXTENSIONS = [
        'avi',
        'css',
        'csv',
        'doc',
        'docx',
        'gif',
        'gz',
        'ico',
        'jpeg',
        'jpg',
        'js',
        'json',
        'mp3',
        'mp4',
        'ogg',
        'pdf',
        'png',
        'ppt',
        'pptx',
        'rar',
        'svg',
        'tar',
        'txt',
        'wav',
        'webp',
        'webm',
        'xls',
        'xlsx',
        'xml',
        'zip',
    ];

    /**
     * Paths of the other sites on this network, resolved once per request.
     *
     * @var string[]|null
     */
    private ?array $network_paths = null;

    /**
     * Collects the URL builder and the request state that drives it.
     *
     * @param  Router  $router  Builds locale-prefixed URLs.
     * @param  RequestContext  $context  Per-request routing state.
     * @param  MetricsCollector  $metrics  Request metrics store.
     */
    public function __construct(
        private readonly Router $router,
        private readonly RequestContext $context,
        private readonly MetricsCollector $metrics
    ) {}

    /**
     * Prefix every internal link in a document with the current locale.
     *
     * @param  string  $html  Rendered HTML.
     * @param  string  $locale  Locale the page is being served in.
     * @return string HTML with internal links pointing at the translated site.
     */
    public function rewrite(string $html, string $locale): string
    {
        if (! class_exists(HtmlProcessor::class) || $locale === $this->context->source()) {
            return $html;
        }

        /**
         * Filter whether internal links are rewritten for this request.
         *
         * @param  bool  $enabled  Whether to rewrite.
         * @param  string  $locale  Current locale.
         */
        if (! Hooks::filter('translator_rewrite_links', true, $locale)) {
            return $html;
        }

        $this->metrics->start('links');
        $rewritten = $this->walk($html, $locale);
        $this->metrics->stop('links');

        return $rewritten;
    }

    /**
     * Walk the document, rewriting the URL attributes of navigational elements.
     *
     * @param  string  $html  Rendered HTML.
     * @param  string  $locale  Current locale.
     */
    private function walk(string $html, string $locale): string
    {
        $processor = new HtmlProcessor($html);
        $mutated = false;
        $rules = ElementRules::snapshot();

        // Elements can opt their whole subtree out, which is how the language
        // switcher keeps its own already-correct links.
        $skip_tag = null;
        $skip_nesting = 0;

        // Tokens rather than tags: next_tag() skips closing tags, and without them
        // a skip region would never end.
        while ($processor->nextToken()) {
            if ($processor->tokenType() !== '#tag') {
                continue;
            }

            $tag = (string) $processor->tag();

            if ($skip_tag !== null) {
                if ($tag !== $skip_tag) {
                    continue;
                }

                if ($processor->isTagCloser()) {
                    $skip_nesting--;
                    if ($skip_nesting === 0) {
                        $skip_tag = null;
                    }
                } elseif (ElementRules::hasSubtree($processor, $tag)) {
                    $skip_nesting++;
                }

                continue;
            }

            if ($processor->isTagCloser()) {
                continue;
            }

            if (ElementRules::isExcluded($processor, $tag, $rules)) {
                if (ElementRules::hasSubtree($processor, $tag)) {
                    $skip_tag = $tag;
                    $skip_nesting = 1;
                }

                continue;
            }

            if ($tag === 'META') {
                $mutated = $this->localizeOgLocale($processor, $locale) || $mutated;
            }

            $attribute = $this->attributeFor($processor, $tag);
            if ($attribute === null) {
                continue;
            }

            $mutated = $this->rewriteAttribute($processor, $attribute, $locale) || $mutated;
        }

        return $mutated ? $processor->updatedHtml() : $html;
    }

    /**
     * Which attribute of the current element holds a navigational URL, if any.
     *
     * @param  HtmlProcessor  $processor  Processor positioned on an opening tag.
     * @param  string  $tag  Upper-case tag name.
     */
    private function attributeFor(HtmlProcessor $processor, string $tag): ?string
    {
        if ($tag === 'LINK') {
            $rel = $processor->attribute('rel');

            return is_string($rel) && in_array(strtolower(trim($rel)), self::LINK_RELS, true)
                ? 'href'
                : null;
        }

        if ($tag === 'META') {
            return in_array(self::metaKey($processor), self::URL_META, true) ? 'content' : null;
        }

        return self::ATTRIBUTES[$tag] ?? null;
    }

    /**
     * What a meta element is about, whether it says so with `property` or `name`.
     *
     * @param  HtmlProcessor  $processor  Processor positioned on a meta tag.
     */
    private static function metaKey(HtmlProcessor $processor): string
    {
        $key = $processor->attribute('property');

        if (! is_string($key)) {
            $key = $processor->attribute('name');
        }

        return is_string($key) ? strtolower(trim($key)) : '';
    }

    /**
     * Tell Facebook which language it is looking at.
     *
     * SEO plugins write og:locale from the site language, so on a translated page it
     * still announces the source language to anything sharing the URL.
     *
     * @param  HtmlProcessor  $processor  Processor positioned on a meta tag.
     * @param  string  $locale  Current locale.
     * @return bool Whether the attribute was changed.
     */
    private function localizeOgLocale(HtmlProcessor $processor, string $locale): bool
    {
        if (self::metaKey($processor) !== 'og:locale') {
            return false;
        }

        $value = Locales::openGraph($locale);

        if ($processor->attribute('content') === $value) {
            return false;
        }

        $processor->setAttribute('content', $value);

        return true;
    }

    /**
     * Rewrite one URL attribute in place.
     *
     * @param  HtmlProcessor  $processor  Processor positioned on an opening tag.
     * @param  string  $attribute  Attribute holding the URL.
     * @param  string  $locale  Current locale.
     * @return bool Whether the attribute was changed.
     */
    private function rewriteAttribute(HtmlProcessor $processor, string $attribute, string $locale): bool
    {
        $url = $processor->attribute($attribute);
        if (! is_string($url)) {
            return false;
        }

        $translated = $this->translateUrl($url, $locale);
        if ($translated === $url) {
            return false;
        }

        $processor->setAttribute($attribute, $translated);
        $this->metrics->increment('html.links_rewritten');

        return true;
    }

    /**
     * The locale-prefixed form of one URL, or the URL unchanged.
     *
     * Public because URLs also turn up outside HTML attributes — inside a JSON-LD
     * graph, or in a REST response — and every one of them has to answer the same
     * question about whether it is ours to move.
     *
     * @param  string  $url  URL as rendered.
     * @param  string  $locale  Locale being served.
     * @return string Rewritten URL, or the original when it is not an internal page.
     */
    public function translateUrl(string $url, string $locale): string
    {
        if (! $this->isInternalPageUrl($url)) {
            return $url;
        }

        $translated = $this->router->translatedUrl($url, $locale);

        /**
         * Filter the locale-prefixed URL written back into the page.
         *
         * @param  string  $translated  Rewritten URL.
         * @param  string  $url  URL as rendered.
         * @param  string  $locale  Current locale.
         */
        $translated = (string) Hooks::filter('translator_rewrite_link', $translated, $url, $locale);

        return $translated !== '' ? $translated : $url;
    }

    /**
     * Whether a URL points at a page of this site that should move with the locale.
     *
     * @param  string  $url  URL as rendered.
     */
    private function isInternalPageUrl(string $url): bool
    {
        $url = trim($url);

        if ($url === '' || str_starts_with($url, '#')) {
            return false;
        }

        $parts = parse_url($url);
        if ($parts === false) {
            return false;
        }

        // Anything that is not a web page: mail, phone, script and data schemes.
        if (isset($parts['scheme']) && ! in_array(strtolower($parts['scheme']), ['http', 'https'], true)) {
            return false;
        }

        // A relative URL already resolves against the prefixed page it sits on.
        $path = isset($parts['path']) ? (string) $parts['path'] : '';
        if (! isset($parts['host']) && ! str_starts_with($path, '/')) {
            return false;
        }

        if (isset($parts['host']) && ! $this->isSameSite((string) $parts['host'])) {
            return false;
        }

        foreach ($this->reservedPaths() as $reserved) {
            if ($path === $reserved || str_starts_with($path, $reserved.'/')) {
                return false;
            }
        }

        if ($this->isFile($path) || $this->router->hasLocalePrefix($path)) {
            return false;
        }

        return ! $this->belongsToAnotherSite($path);
    }

    /**
     * Path prefixes that belong to Statamic itself, never to the translated site.
     *
     * A segment-boundary list, matched exactly or followed by a slash, so an ordinary page that
     * merely starts with a reserved word, such as `/cp-tips`, is still rewritten.
     *
     * @return string[]
     */
    private function reservedPaths(): array
    {
        return $this->router->reservedPaths();
    }

    /**
     * Whether a path belongs to a different site on a subdirectory network.
     *
     * Those URLs share our host but not our locale prefix, and prefixing them
     * would point at a page that does not exist on either site.
     *
     * @param  string  $path  URL path.
     */
    private function belongsToAnotherSite(string $path): bool
    {
        foreach ($this->foreignPaths() as $foreign) {
            if (str_starts_with($path, $foreign)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Path prefixes on this host that are not ours to translate.
     *
     * Empty unless a site shares its host with something else, such as an app behind a
     * reverse proxy, and says so through the filter.
     *
     * @return string[]
     */
    private function foreignPaths(): array
    {
        if ($this->network_paths !== null) {
            return $this->network_paths;
        }

        /**
         * Filter path prefixes that must never be given a language prefix.
         *
         * @param  string[]  $paths  Path prefixes, each with a leading slash.
         */
        $paths = (array) Hooks::filter('translator_foreign_paths', []);

        $this->network_paths = array_values(array_filter(array_map('strval', $paths)));

        return $this->network_paths;
    }

    /**
     * Whether a host belongs to this site.
     *
     * @param  string  $host  Host from the URL.
     */
    private function isSameSite(string $host): bool
    {
        $home = (string) parse_url(url('/'), PHP_URL_HOST);

        $normalize = static fn (string $value): string => preg_replace('/^www\./i', '', strtolower($value)) ?? $value;

        return $normalize($host) === $normalize($home);
    }

    /**
     * Whether a path points at a file rather than a page.
     *
     * @param  string  $path  URL path.
     */
    private function isFile(string $path): bool
    {
        $extension = strtolower((string) pathinfo($path, PATHINFO_EXTENSION));

        return $extension !== '' && in_array($extension, self::FILE_EXTENSIONS, true);
    }
}
