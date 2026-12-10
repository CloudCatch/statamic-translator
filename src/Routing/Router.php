<?php
declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Routing;

use CloudCatch\StatamicTranslator\Database\SlugIndexRepository;
use CloudCatch\StatamicTranslator\Language\LanguageConfigRepository;
use CloudCatch\StatamicTranslator\Support\Hooks;
use CloudCatch\StatamicTranslator\Support\RequestContext;
use Statamic\Contracts\Entries\Entry;
use Statamic\Contracts\Taxonomies\Term;

/**
 * Turns addresses into their translated form and back.
 *
 * A translated page lives under a language segment and, optionally, translated slugs:
 * `/about` becomes `/es/sobre-nosotros`. Nothing here decides whether a page may be
 * translated, only where it lives. That is {@see ExcludedPaths}.
 */
final class Router
{
    /** The query parameter that carries a language choice from one domain to another. */
    public const CHOICE = 'translator_lang';

    /** @var array<string, string|null> */
    private array $slugMemo = [];

    private ?LocaleSlugs $slugs = null;
    private ?string $slugsFor = null;

    /** @var string[]|null */
    private ?array $reserved = null;

    public function __construct(
        private readonly RequestContext $context,
        private readonly LanguageConfigRepository $config,
        private readonly SlugIndexRepository $slugIndex,
        private readonly SubjectResolver $resolver,
        private readonly ?\CloudCatch\StatamicTranslator\Database\PageModeRepository $modes = null,
        private readonly ?\CloudCatch\StatamicTranslator\Multisite\LocalizedSites $sites = null
    ) {
    }

    /**
     * Which language segment each enabled language lives under.
     */
    public function slugs(): LocaleSlugs
    {
        $key = json_encode([$this->config->enabled(), $this->config->slugs()]);

        if ($this->slugs === null || $this->slugsFor !== $key) {
            $this->slugs    = new LocaleSlugs($this->config->enabled(), $this->config->slugs());
            $this->slugsFor = $key;
        }

        return $this->slugs;
    }

    /**
     * The path the site is installed under: empty on a domain, `/sub` in a subdirectory.
     */
    public function basePath(): string
    {
        $path = (string) parse_url(url('/'), PHP_URL_PATH);

        return rtrim($path, '/');
    }

    /**
     * The language a path asks for, and the source-language path it stands for.
     *
     * @return array{locale:string, path:string}|null Null when the path names no language.
     */
    public function detect(string $path): ?array
    {
        if ($this->config->enabled() === []) {
            return null;
        }

        $base = $this->basePath();

        if ($base !== '' && ! str_starts_with($path, $base)) {
            return null;
        }

        $route = $base !== '' ? substr($path, strlen($base)) : $path;
        $first = strtolower((string) strtok(ltrim($route, '/'), '/'));

        if ($first === '') {
            return null;
        }

        $locale = $this->slugs()->locale($first);

        if ($locale === '') {
            return null;
        }

        $stripped = $this->stripLocaleSegment($path);

        // A translated slug is not a real slug, so turn it back into the source path before
        // Statamic resolves the request. Core then finds the entry by its own slug.
        $stripped = $this->reverseTranslatedPath($stripped, $locale);

        return ['locale' => $locale, 'path' => $stripped];
    }

    /**
     * A path with its leading language segment removed.
     */
    public function stripLocaleSegment(string $path): string
    {
        $base  = $this->basePath();
        $route = $base !== '' && str_starts_with($path, $base) ? substr($path, strlen($base)) : $path;

        $segments = explode('/', ltrim($route, '/'));
        array_shift($segments);

        $stripped = '/' . ltrim($base . '/' . implode('/', $segments), '/');

        // A trailing slash on the way in survives on the way out.
        if (str_ends_with($path, '/') && ! str_ends_with($stripped, '/')) {
            $stripped .= '/';
        }

        return $stripped;
    }

    /**
     * Turn a path of translated slugs back into the source path it stands for.
     *
     * Walks the segments parent to child. Each one the index knows as a translated slug
     * becomes its source slug, and its object scopes the next segment's lookup, so a
     * hierarchy resolves a level at a time. A segment the index does not know, such as a
     * date or an untranslated page, passes through, which is what lets a partly translated
     * path still resolve.
     */
    public function reverseTranslatedPath(string $path, string $locale): string
    {
        $base = $this->basePath();
        $body = $base !== '' && str_starts_with($path, $base) ? substr($path, strlen($base)) : $path;
        $core = trim($body, '/');

        if ($core === '') {
            return $path;
        }

        $segments    = explode('/', $core);
        $hasEntries  = $this->slugIndex->hasAny($locale, SlugIndexRepository::TYPE_ENTRY);
        $hasTerms    = $this->slugIndex->hasAny($locale, SlugIndexRepository::TYPE_TERM);
        $entryParent = '';
        $termParent  = '';
        $changed     = false;

        // A translated base segment leads the path, ahead of any slugs the loop reverses.
        $baseReverse = array_flip($this->config->archiveSlugs()[$locale] ?? []);

        if (isset($baseReverse[$segments[0]])) {
            $segments[0] = (string) $baseReverse[$segments[0]];
            $changed     = true;
        }

        foreach ($segments as $index => $segment) {
            // Entries first: a segment that is both an entry slug and a term slug is far more
            // likely a page, and a term page is anchored by its base segment either way.
            $row = $hasEntries ? $this->slugIndex->resolveSegment($locale, SlugIndexRepository::TYPE_ENTRY, $segment, $entryParent) : null;

            if ($row !== null) {
                $segments[$index] = (string) $row->source_slug;
                $entryParent      = (string) $row->object_id;
                $termParent       = '';
                $changed          = true;
                continue;
            }

            $row = $hasTerms ? $this->slugIndex->resolveSegment($locale, SlugIndexRepository::TYPE_TERM, $segment, $termParent) : null;

            if ($row !== null) {
                $segments[$index] = (string) $row->source_slug;
                $termParent       = (string) $row->object_id;
                $entryParent      = '';
                $changed          = true;
                continue;
            }

            $entryParent = '';
            $termParent  = '';
        }

        if (! $changed) {
            return $path;
        }

        $rebuilt = $base . '/' . implode('/', $segments);
        $rebuilt = '/' . ltrim(preg_replace('#/+#', '/', $rebuilt) ?? $rebuilt, '/');

        if (str_ends_with($path, '/') && ! str_ends_with($rebuilt, '/')) {
            $rebuilt .= '/';
        }

        return $rebuilt;
    }

    /**
     * Where a URL naming a language by a segment it no longer uses should go.
     *
     * @return string Absolute URL, or an empty string when the URI names nothing stale.
     */
    public function canonicalSlugUrl(string $uri): string
    {
        $parts = parse_url($uri);

        if ($parts === false) {
            return '';
        }

        $path = (string) ($parts['path'] ?? '/');
        $base = $this->basePath();

        if ($base !== '') {
            if (! str_starts_with($path, $base)) {
                return '';
            }

            $path = substr($path, strlen($base));
        }

        $segments = explode('/', ltrim($path, '/'));
        $locale   = $this->slugs()->renamed(strtolower($segments[0] ?? ''));

        if ($locale === '') {
            return '';
        }

        array_shift($segments);

        $query = isset($parts['query']) ? '?' . $parts['query'] : '';

        return $this->translatedUrl(url('/' . implode('/', $segments)) . $query, $locale);
    }

    /**
     * The translated address a request should have been made at, when it used another.
     *
     * A page reached by its source slug under a language prefix is sent on to the translated
     * slug. Returns null when the request is already at the canonical address, or when no slug
     * is translated at all, which is the common case and costs nothing.
     */
    public function translatedSlugRedirect(string $locale, string $incomingPath): ?string
    {
        if (! $this->slugIndex->hasAny($locale, SlugIndexRepository::TYPE_ENTRY)
            && ! $this->slugIndex->hasAny($locale, SlugIndexRepository::TYPE_TERM)) {
            return null;
        }

        $data = $this->resolver->dataFor($this->sourceUrlFromIncoming($incomingPath, $locale));

        if ($data === null) {
            return null;
        }

        $permalink = (string) $data->absoluteUrl();

        if ($permalink === '') {
            return null;
        }

        $type          = $data instanceof Term ? SlugIndexRepository::TYPE_TERM : SlugIndexRepository::TYPE_ENTRY;
        $canonical     = $this->translatedUrl($permalink, $locale, (string) $data->id(), $type);
        $canonicalPath = rtrim((string) parse_url($canonical, PHP_URL_PATH), '/');
        $currentPath   = rtrim((string) parse_url($incomingPath, PHP_URL_PATH), '/');

        return $canonicalPath === $currentPath ? null : $canonical;
    }

    /**
     * Build the URL for a source URL in a target language.
     *
     * When an object is in play, passed by a caller that has one or recovered from the URL
     * for a link that is not, its slug (and its ancestors') is swapped for the translated
     * one before the language segment goes on: `/es/sobre-nosotros`, not `/es/about-us`.
     *
     * @param string $url        Source-language URL.
     * @param string $locale     Target language; the source language returns the URL unchanged.
     * @param string $objectId   Object the URL addresses, or '' to recover one from the URL.
     * @param string $objectType One of the SlugIndexRepository::TYPE_* constants.
     */
    public function translatedUrl(string $url, string $locale, string $objectId = '', string $objectType = SlugIndexRepository::TYPE_ENTRY): string
    {
        if ($locale === $this->context->source()) {
            return $url;
        }

        $custom = $this->customUrl($url, $locale, $objectId, $objectType);

        if ($custom !== null) {
            return $custom;
        }

        $parts = parse_url($url);

        if ($parts === false) {
            return $url;
        }

        $path      = (string) ($parts['path'] ?? '/');
        $base      = $this->basePath();
        $remainder = $path;

        if ($base !== '' && str_starts_with($path, $base)) {
            $remainder = substr($path, strlen($base));
        }

        $remainder = ltrim($remainder, '/');
        $remainder = $this->translateBaseSegment($remainder, $locale, false);
        $remainder = $this->translateSlugSegments($remainder, $locale, $objectId, $url, $objectType);

        $newPath = $base . '/' . $this->slugs()->slug($locale) . '/' . $remainder;
        $newPath = preg_replace('#/+#', '/', $newPath) ?? $newPath;

        // A home address written without any path stays that way, so `https://example.com` and
        // `https://example.com/es` are the same shape rather than one with a trailing slash.
        if ($remainder === '' && ! isset($parts['path'])) {
            $newPath = rtrim($newPath, '/');
        }

        return $this->assemble($parts, $newPath);
    }

    /**
     * Add the visitor's language choice to a link that leaves this host.
     *
     * The choice is remembered in a cookie, and a cookie belongs to one host. A visitor who picks English
     * on the Spanish domain arrives on the English one with no cookie, so the language redirect would send
     * them back. The parameter carries the choice across, and the middleware turns it into a cookie.
     */
    public function withChoice(string $url, string $locale): string
    {
        $host = parse_url($url, PHP_URL_HOST);

        if (! is_string($host) || strcasecmp($host, (string) parse_url(url('/'), PHP_URL_HOST)) === 0 || ! $this->crossesDomains()) {
            return $url;
        }

        return $url . (str_contains($url, '?') ? '&' : '?') . self::CHOICE . '=' . rawurlencode($locale);
    }

    private function crossesDomains(): bool
    {
        return $this->sites !== null && $this->sites->available();
    }

    /**
     * The address of a page that was written by hand for a language, when this is one.
     *
     * Its own Statamic localization has an address of its own, slug and all, so nothing is derived
     * from the source address.
     */
    private function customUrl(string $url, string $locale, string $objectId, string $objectType): ?string
    {
        if ($this->modes === null || $this->sites === null || $objectType !== SlugIndexRepository::TYPE_ENTRY || ! $this->modes->anyCustom()) {
            return null;
        }

        $id = $objectId !== '' ? $objectId : $this->resolver->fromUrl($url)->objectId;

        if ($id === '' || $this->modes->modeFor(SlugIndexRepository::TYPE_ENTRY, $id, $locale) !== \CloudCatch\StatamicTranslator\Database\PageModeRepository::CUSTOM) {
            return null;
        }

        $entry = \Statamic\Facades\Entry::find($id);
        $local = $entry === null ? null : $this->sites->localization($entry, $locale);
        $own   = $local === null ? '' : (string) $local->absoluteUrl();

        if ($own === '') {
            return null;
        }

        $parts = parse_url($url);

        return $own . (isset($parts['query']) ? '?' . $parts['query'] : '') . (isset($parts['fragment']) ? '#' . $parts['fragment'] : '');
    }

    /**
     * Strip a language segment from an absolute or site-relative URL.
     */
    public function sourceUrl(string $url): string
    {
        $parts = parse_url($url);

        if ($parts === false) {
            return $url;
        }

        $path = (string) ($parts['path'] ?? '/');

        if ($this->localeInPath($path) === '') {
            return $url;
        }

        return $this->assemble($parts, $this->stripLocaleSegment($path));
    }

    /**
     * Whether a path starts with one of the languages being served.
     */
    public function hasLocalePrefix(string $path): bool
    {
        return $this->localeInPath($path) !== '';
    }

    /**
     * The language a path names, or an empty string.
     */
    public function localeInPath(string $path): string
    {
        $base = $this->basePath();

        if ($base !== '') {
            if (! str_starts_with($path, $base)) {
                return '';
            }

            $path = substr($path, strlen($base));
        }

        $first = strtolower((string) strtok(ltrim($path, '/'), '/'));

        return $first === '' ? '' : $this->slugs()->locale($first);
    }

    /**
     * Path prefixes that belong to Statamic or the framework, never to the translated site.
     *
     * @return string[]
     */
    public function reservedPaths(): array
    {
        if ($this->reserved !== null) {
            return $this->reserved;
        }

        $paths = [
            (string) config('statamic.cp.route', 'cp'),
            (string) config('statamic.api.route', 'api'),
            (string) config('statamic.assets.image_manipulation.route', 'img'),
            'graphql',
            'livewire',
            'sanctum',
            'storage',
            'vendor',
            'build',
            '!',
        ];

        $paths = (array) Hooks::filter('translator_reserved_paths', $paths);

        return $this->reserved = array_values(array_unique(array_map(
            static fn (string $path): string => '/' . trim($path, '/'),
            array_filter(array_map('strval', $paths))
        )));
    }

    public function isReservedPath(string $path): bool
    {
        $base = $this->basePath();

        if ($base !== '' && str_starts_with($path, $base)) {
            $path = substr($path, strlen($base));
        }

        $path = '/' . ltrim($path, '/');

        foreach ($this->reservedPaths() as $reserved) {
            if ($path === $reserved || str_starts_with($path, $reserved . '/')) {
                return true;
            }
        }

        return false;
    }

    /**
     * Load translated slugs for a known set of objects in one read.
     *
     * A page full of links to the same few entries is served by the memo. A sitemap is the
     * opposite shape, thousands of entries each asked about once, so a caller holding the
     * whole list says so here and turns that into a single read. Objects already known are
     * left alone, so priming can never contradict an answer given earlier in the request.
     *
     * @param string[] $objectIds
     */
    public function primeSlugs(string $objectType, array $objectIds, string $locale): void
    {
        $wanted = [];

        foreach ($objectIds as $objectId) {
            $objectId = (string) $objectId;

            if ($objectId !== '' && ! array_key_exists($objectType . '|' . $objectId . '|' . $locale, $this->slugMemo)) {
                $wanted[] = $objectId;
            }
        }

        if ($wanted === []) {
            return;
        }

        $found = $this->slugIndex->translatedForMany($objectType, $wanted, $locale);

        foreach ($wanted as $objectId) {
            $this->slugMemo[$objectType . '|' . $objectId . '|' . $locale] = $found[$objectId] ?? null;
        }
    }

    /**
     * Swap a source path's slugs for their translated forms.
     *
     * The entry and its ancestors are the trailing segments of the path; anything ahead of
     * them, such as a collection's route prefix, is structural and left alone. A segment
     * whose object has no translated slug keeps its source form, so a partly translated
     * hierarchy still resolves.
     */
    private function translateSlugSegments(string $remainder, string $locale, string $objectId, string $url, string $objectType): string
    {
        $core = trim($remainder, '/');

        if ($core === '') {
            return $remainder;
        }

        // The common case is a site with no translated slugs at all. Without this, every link
        // would be resolved back to an entry only to find nothing to translate.
        if (! $this->slugIndex->hasAny($locale, $objectType)) {
            return $remainder;
        }

        if ($objectId === '') {
            $data = $this->resolver->dataFor($url);

            if ($data instanceof Entry && $objectType === SlugIndexRepository::TYPE_ENTRY) {
                $objectId = (string) $data->id();
            } elseif ($data instanceof Term && $objectType === SlugIndexRepository::TYPE_TERM) {
                $objectId = (string) $data->id();
            }
        }

        if ($objectId === '') {
            return $remainder;
        }

        $chain    = $this->ancestorChain($objectId, $objectType);
        $segments = explode('/', $core);
        $offset   = count($segments) - count($chain);

        if ($offset < 0) {
            return $remainder;
        }

        $changed = false;

        foreach ($chain as $depth => $id) {
            $translated = $this->objectSlug($id, $locale, $objectType);

            if ($translated !== null) {
                $segments[$offset + $depth] = $translated;
                $changed                    = true;
            }
        }

        if (! $changed) {
            return $remainder;
        }

        $rebuilt = implode('/', $segments);

        return str_ends_with($remainder, '/') ? $rebuilt . '/' : $rebuilt;
    }

    /**
     * Swap a leading base segment, such as a collection or taxonomy route, for its translation, or back.
     */
    private function translateBaseSegment(string $remainder, string $locale, bool $reverse): string
    {
        $map = $this->config->archiveSlugs()[$locale] ?? [];

        if ($map === []) {
            return $remainder;
        }

        if ($reverse) {
            $map = array_flip($map);
        }

        $core = trim($remainder, '/');

        if ($core === '') {
            return $remainder;
        }

        $segments = explode('/', $core);

        if (! isset($map[$segments[0]])) {
            return $remainder;
        }

        $segments[0] = (string) $map[$segments[0]];
        $rebuilt     = implode('/', $segments);

        return str_ends_with($remainder, '/') ? $rebuilt . '/' : $rebuilt;
    }

    /**
     * An object and its ancestors, top-most first, as the trailing path segments.
     *
     * @return string[]
     */
    private function ancestorChain(string $objectId, string $objectType): array
    {
        if ($objectType === SlugIndexRepository::TYPE_TERM) {
            return [$objectId];
        }

        $chain = [$objectId];
        $guard = 0;

        $entry = \Statamic\Facades\Entry::find($objectId);

        while ($entry !== null && $guard++ < 20) {
            $parent = $entry->parent();

            if ($parent === null) {
                break;
            }

            array_unshift($chain, (string) $parent->id());
            $entry = $parent;
        }

        return $chain;
    }

    private function objectSlug(string $objectId, string $locale, string $objectType): ?string
    {
        $key = $objectType . '|' . $objectId . '|' . $locale;

        if (! array_key_exists($key, $this->slugMemo)) {
            $this->slugMemo[$key] = $this->slugIndex->translatedFor($objectType, $objectId, $locale);
        }

        return $this->slugMemo[$key];
    }

    /**
     * The source-language URL for an incoming translated path, for finding its entry.
     */
    private function sourceUrlFromIncoming(string $incomingPath, string $locale): string
    {
        $stripped = $this->reverseTranslatedPath($this->stripLocaleSegment($incomingPath), $locale);

        return url($stripped);
    }

    /**
     * @param array<string, mixed> $parts Parts of the original URL.
     */
    private function assemble(array $parts, string $path): string
    {
        $scheme = isset($parts['scheme']) ? $parts['scheme'] . '://' : '';
        $host   = $parts['host'] ?? '';
        $port   = isset($parts['port']) ? ':' . $parts['port'] : '';
        $query  = isset($parts['query']) ? '?' . $parts['query'] : '';
        $frag   = isset($parts['fragment']) ? '#' . $parts['fragment'] : '';

        return $scheme . $host . $port . $path . $query . $frag;
    }
}
