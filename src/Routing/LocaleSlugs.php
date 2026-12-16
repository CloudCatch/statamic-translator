<?php

declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Routing;

/**
 * Translates between a locale and the URL segment it is served from.
 *
 * A locale is served from its own code unless the site has chosen otherwise, so
 * Spanish is `/es/` until someone asks for `/espanol/`. Keeping that indirection
 * in one object is what stops a custom slug leaking into the places a locale
 * doubles as an identity: the segment changes, while the database key, the post
 * meta key, the cookie value and the hreflang attribute all stay the locale.
 *
 * Pure by design so the mapping can be unit tested without WordPress.
 */
final class LocaleSlugs
{
    /**
     * Segments WordPress or the plugin needs for itself.
     *
     * Handing one of these to a language would take a working URL away from the
     * site: `/feed/` stops being a feed, `/wp-json/` stops being the REST API.
     *
     * @var string[]
     */
    private const RESERVED = [
        'atom',
        'author',
        'comments',
        'embed',
        'feed',
        'page',
        'rdf',
        'rss',
        'rss2',
        'search',
        'trackback',
        'wp',
        'wp-admin',
        'wp-content',
        'wp-cron',
        'wp-includes',
        'wp-json',
        'wp-login',
        'xmlrpc',
    ];

    /**
     * Locale => the segment it is served from.
     *
     * @var array<string, string>
     */
    private array $to_slug = [];

    /**
     * Segment => the locale it serves.
     *
     * @var array<string, string>
     */
    private array $to_locale = [];

    /**
     * Build the mapping for a set of enabled locales.
     *
     * Chosen slugs are claimed before defaults so that a language cannot lose its
     * custom segment to another language that happens to be codenamed the same.
     * Two languages asking for one segment is rejected when settings are saved;
     * should a hand-edited option get here anyway, the loser keeps its own code
     * rather than the two of them fighting over every request.
     *
     * @param  string[]  $enabled  Enabled target locales.
     * @param  array<string, string>  $chosen  Locale => custom slug, sparse.
     */
    public function __construct(array $enabled, array $chosen = [])
    {
        $enabled = array_map('strval', $enabled);
        $codes = array_fill_keys($enabled, true);

        foreach ($enabled as $locale) {
            $slug = isset($chosen[$locale]) ? (string) $chosen[$locale] : '';

            // A language's own code is inviolable. Letting a second language take it
            // as a slug would leave the first with no address at all, which is a
            // worse outcome than ignoring the slug nobody can see is broken.
            if ($slug === '' || $slug === $locale || isset($codes[$slug])) {
                continue;
            }

            if (isset($this->to_locale[$slug])) {
                continue;
            }

            $this->to_slug[$locale] = $slug;
            $this->to_locale[$slug] = $locale;
        }

        foreach ($enabled as $locale) {
            if (isset($this->to_slug[$locale])) {
                continue;
            }

            $this->to_slug[$locale] = $locale;
            $this->to_locale[$locale] = $locale;
        }
    }

    /**
     * The segment a locale is served from.
     *
     * @param  string  $locale  Locale code.
     */
    public function slug(string $locale): string
    {
        return $this->to_slug[$locale] ?? $locale;
    }

    /**
     * The locale a segment serves, or an empty string when it serves none.
     *
     * @param  string  $segment  First path segment.
     */
    public function locale(string $segment): string
    {
        return $this->to_locale[$segment] ?? '';
    }

    /**
     * The locale a segment used to name, before the site gave it a custom slug.
     *
     * Answers the URLs that were linked to and indexed under `/es/` by everyone
     * who saw the site before someone renamed Spanish to `/espanol/`. They are
     * worth a redirect rather than a 404, since the plugin is the only reason
     * they ever resolved.
     *
     * @param  string  $segment  First path segment.
     * @return string Locale, or an empty string when the segment names nothing.
     */
    public function renamed(string $segment): string
    {
        $slug = $this->to_slug[$segment] ?? '';

        return $slug !== '' && $slug !== $segment ? $segment : '';
    }

    /**
     * Every custom slug, keyed by locale.
     *
     * @return array<string, string>
     */
    public function customised(): array
    {
        return array_filter(
            $this->to_slug,
            static fn (string $slug, string $locale): bool => $slug !== $locale,
            ARRAY_FILTER_USE_BOTH
        );
    }

    /**
     * Reduce arbitrary input to something usable as a single path segment.
     *
     * @param  string  $slug  Proposed slug.
     */
    public static function sanitize(string $slug): string
    {
        $slug = strtolower(trim($slug));
        $slug = (string) preg_replace('/[^a-z0-9-]+/', '-', $slug);

        return trim($slug, '-');
    }

    /**
     * Whether a slug is well-formed and free to take.
     *
     * @param  string  $slug  Proposed slug.
     */
    public static function isValid(string $slug): bool
    {
        return $slug !== '' && self::sanitize($slug) === $slug && ! self::isReserved($slug);
    }

    /**
     * Whether a slug is spoken for by WordPress itself.
     *
     * Checked against the static list plus whatever the REST API prefix actually
     * is right now: a site that renamed it away from "wp-json" via the
     * `rest_url_prefix` filter still needs its real endpoint protected from a
     * language claiming the same address.
     *
     * @param  string  $slug  Proposed slug.
     */
    public static function isReserved(string $slug): bool
    {
        return in_array($slug, self::reserved(), true);
    }

    /**
     * The segments a language may not take, so the settings screen can say so
     * before a save rather than after one.
     *
     * @return string[]
     */
    public static function reserved(): array
    {
        // Guarded rather than assumed: this class is pure by design so the mapping
        // can be unit tested without WordPress loaded at all.
        if (! function_exists('rest_get_url_prefix')) {
            return self::RESERVED;
        }

        $rest = trim((string) rest_get_url_prefix(), '/');

        return $rest !== '' && ! in_array($rest, self::RESERVED, true)
            ? array_merge(self::RESERVED, [$rest])
            : self::RESERVED;
    }
}
