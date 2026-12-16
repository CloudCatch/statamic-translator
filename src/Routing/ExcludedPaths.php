<?php

declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Routing;

use CloudCatch\StatamicTranslator\Database\PageModeRepository;
use CloudCatch\StatamicTranslator\Language\LanguageConfigRepository;
use CloudCatch\StatamicTranslator\Language\LanguageVersionRepository;
use CloudCatch\StatamicTranslator\Support\SafePattern;

/**
 * The site's rules about which pages are not translated.
 *
 * A per-post switch answers one page at a time, which is the wrong shape for
 * "none of the shop", "not the checkout in French", "nothing under /legal". So a
 * site can also keep a short ordered list of rules. Each one matches a path, a
 * post type, or a taxonomy, names the languages it applies to, and says what a
 * visitor gets when it matches.
 *
 * This exists as its own service because the question is asked from five places
 * about four different URLs. The request being rendered is only one of them: the
 * switcher asks about the candidate URL of every other language, hreflang and the
 * sitemap ask before advertising one, and the warmup queue asks before spending
 * provider credit on a page nobody will be served. Answering it inside `Router`
 * would answer it only for the current request, which is exactly how the
 * per-object mode came to need {@see LanguageVersionRepository}
 * in the first place.
 *
 * Path matching is on the path alone, with the install's own base path taken off
 * first so a rule reads the same on a subdirectory install as on a domain. There
 * is no query string in it: `/?s=beans` has no path to speak of and cannot be
 * targeted this way, while `/category/x/`, `/2024/` and `/author/x/` all can.
 * Post-type and taxonomy rules need a {@see ExclusionSubject} as well, because
 * the same path is not enough to know that `/hats/` is a product.
 *
 * Rules are evaluated in the order the site put them in and the first match wins,
 * so a narrow exception belongs above the broad rule it is an exception to.
 */
final class ExcludedPaths
{
    /**
     * Ways a rule can compare a path to its value.
     *
     * Named rather than expressed as regex alone because "starts with /shop" is
     * what a site owner means, and having to write `#^/shop#` to say it is a
     * usability tax with a footgun attached.
     */
    public const OPERATORS = [
        'START_WITH',
        'NOT_START_WITH',
        'END_WITH',
        'NOT_END_WITH',
        'IS_EXACTLY',
        'NOT_IS_EXACTLY',
        'CONTAIN',
        'NOT_CONTAIN',
        'MATCH_REGEX',
    ];

    /**
     * Send the visitor to the same page in the language the site is written in.
     */
    public const REDIRECT = 'redirect';

    /**
     * Serve the page where it is, in the source language.
     */
    public const NOT_TRANSLATED = 'not_translated';

    /**
     * Answer as though the page does not exist in this language.
     */
    public const NOT_FOUND = 'not_found';

    /**
     * What a visitor gets when a rule matches.
     */
    public const BEHAVIORS = [self::REDIRECT, self::NOT_TRANSLATED, self::NOT_FOUND];

    /**
     * Compare the address of the page.
     */
    public const KIND_PATH = 'path';

    /**
     * Compare the collection of the page.
     */
    public const KIND_COLLECTION = 'collection';

    /**
     * Compare the taxonomy of a term page.
     */
    public const KIND_TAXONOMY = 'taxonomy';

    /**
     * What a rule can be about.
     */
    public const KINDS = [self::KIND_PATH, self::KIND_COLLECTION, self::KIND_TAXONOMY];

    /**
     * Reads the rules from where the site keeps them.
     *
     * @param  LanguageConfigRepository  $config  Plugin configuration store.
     */
    /**
     * Collects the configuration and the URL lookups the rules need.
     *
     * @param  LanguageConfigRepository  $config  Site language configuration.
     * @param  SubjectResolver  $resolver  Works out what a URL is.
     *                                     instance given to {@see Router}; both ask
     *                                     about the same links on every page.
     */
    public function __construct(
        private readonly LanguageConfigRepository $config,
        private readonly SubjectResolver $resolver = new SubjectResolver,
        private readonly ?PageModeRepository $modes = null
    ) {}

    /**
     * The first rule that applies to a URL in a locale, or null.
     *
     * Takes a URL or a bare path; both are reduced to the same path first, so a
     * caller holding a permalink does not have to take it apart. A subject is
     * optional: callers that already know the object pass it, and a URL-only
     * caller gets one resolved from the address.
     *
     * @param  string  $url  URL or path, in the source language.
     * @param  string  $locale  Locale being asked about.
     * @param  ExclusionSubject|null  $subject  What the URL is, when the caller knows.
     * @return array{kind:string, operator:string, value:string, languages:string[], behavior:string, hide_switcher:bool, include_archive?:bool}|null
     */
    public function matching(string $url, string $locale, ?ExclusionSubject $subject = null): ?array
    {
        $rules = $this->config->all()['excluded_paths'];

        // A page switched off for a language is the more specific statement, and wins over any rule:
        // somebody said this page, in this language, does not exist.
        if ($this->modes !== null && $this->modes->any()) {
            $subject = $subject ?? $this->subjectFromUrl($url);

            $mode = $subject->objectId !== '' ? $this->modes->modeFor($subject->objectType, $subject->objectId, $locale) : PageModeRepository::AUTO;

            if ($mode === PageModeRepository::DISABLED) {
                return [
                    'kind' => 'page',
                    'operator' => '',
                    'value' => $subject->objectId,
                    'languages' => [$locale],
                    'behavior' => self::NOT_FOUND,
                    'hide_switcher' => false,
                ];
            }

            // Said to be left as written: reachable in the language, in the source text.
            if ($mode === PageModeRepository::SOURCE) {
                return [
                    'kind' => 'page',
                    'operator' => '',
                    'value' => $subject->objectId,
                    'languages' => [$locale],
                    'behavior' => self::NOT_TRANSLATED,
                    'hide_switcher' => false,
                ];
            }
        }

        if ($rules === []) {
            return null;
        }

        $path = $this->path($url);
        $subject = $subject ?? $this->subjectFromUrl($url);

        foreach ($rules as $rule) {
            // An empty language list is every language, which is what the form
            // means by leaving the field alone.
            if ($rule['languages'] !== [] && ! in_array($locale, $rule['languages'], true)) {
                continue;
            }

            if ($this->ruleMatches($rule, $path, $subject)) {
                return $rule;
            }
        }

        return null;
    }

    /**
     * Whether a URL is meant not to exist in a locale.
     *
     * The question the switcher, hreflang, the sitemap and the warmup queue all
     * ask, since a page that 404s is the one outcome that should not be linked to,
     * advertised, or translated in advance.
     *
     * @param  string  $url  URL or path, in the source language.
     * @param  string  $locale  Locale being asked about.
     * @param  ExclusionSubject|null  $subject  What the URL is, when the caller knows.
     */
    public function serves404(string $url, string $locale, ?ExclusionSubject $subject = null): bool
    {
        $rule = $this->matching($url, $locale, $subject);

        return $rule !== null && $rule['behavior'] === self::NOT_FOUND;
    }

    /**
     * What the current request is, for a rule that needs more than the path.
     *
     * Statamic resolves a URL to the same entry or term the request is rendering, so asking
     * by address is asking about the request.
     *
     * @param  string  $url  URL or path of the request, in the source language.
     */
    public function subjectFromRequest(string $url): ExclusionSubject
    {
        return $this->subjectFromUrl($url);
    }

    /**
     * What a URL is.
     *
     * @param  string  $url  URL or path, in the source language.
     */
    public function subjectFromUrl(string $url): ExclusionSubject
    {
        return $this->resolver->fromUrl($url);
    }

    /**
     * The path a rule is compared against.
     *
     * The install's base path comes off, so a rule reads the same on a subdirectory
     * install as on a domain.
     *
     * @param  string  $url  URL or path.
     */
    public function path(string $url): string
    {
        $path = (string) parse_url($url, PHP_URL_PATH);

        if ($path === '') {
            return '/';
        }

        $base = '/'.trim((string) parse_url(url('/'), PHP_URL_PATH), '/');

        if ($base !== '/' && str_starts_with($path, $base)) {
            $path = substr($path, strlen($base));
        }

        return '/'.ltrim($path, '/');
    }

    /**
     * Whether one rule applies to this path and subject.
     *
     * @param  array{kind?:string, operator:string, value:string, include_archive?:bool}  $rule  Rule being tested.
     * @param  string  $path  Path being tested.
     * @param  ExclusionSubject  $subject  What the URL is.
     */
    private function ruleMatches(array $rule, string $path, ExclusionSubject $subject): bool
    {
        $kind = $rule['kind'] ?? self::KIND_PATH;

        return match ($kind) {
            self::KIND_COLLECTION => $this->matchesCollection($rule, $subject),
            self::KIND_TAXONOMY => $this->matchesTaxonomy($rule, $subject),
            default => $this->matches($path, $rule['operator'], $rule['value']),
        };
    }

    /**
     * Whether a post-type rule covers this subject.
     *
     * Singulars always match. The archive matches only when the rule asked for it.
     *
     * @param  array{value:string, include_archive?:bool}  $rule  Post-type rule.
     * @param  ExclusionSubject  $subject  What the URL is.
     */
    private function matchesCollection(array $rule, ExclusionSubject $subject): bool
    {
        if ($subject->collection !== $rule['value']) {
            return false;
        }

        if ($subject->isEntry) {
            return true;
        }

        return ! empty($rule['include_archive']) && $subject->isCollectionIndex;
    }

    /**
     * Whether a taxonomy rule covers this subject.
     *
     * Term pages always match. The rewrite base matches only when the rule asked
     * for the archive as well.
     *
     * @param  array{value:string, include_archive?:bool}  $rule  Taxonomy rule.
     * @param  ExclusionSubject  $subject  What the URL is.
     */
    private function matchesTaxonomy(array $rule, ExclusionSubject $subject): bool
    {
        if ($subject->taxonomy !== $rule['value']) {
            return false;
        }

        if ($subject->isTerm) {
            return true;
        }

        return ! empty($rule['include_archive']) && $subject->isTaxonomyIndex;
    }

    /**
     * Whether one path satisfies one operator.
     *
     * @param  string  $path  Path being tested.
     * @param  string  $operator  One of {@see self::OPERATORS}.
     * @param  string  $value  The rule's own value.
     */
    private function matches(string $path, string $operator, string $value): bool
    {
        return match ($operator) {
            'START_WITH' => str_starts_with($path, $value),
            'NOT_START_WITH' => ! str_starts_with($path, $value),
            'END_WITH' => str_ends_with($path, $value),
            'NOT_END_WITH' => ! str_ends_with($path, $value),
            'IS_EXACTLY' => $path === $value,
            'NOT_IS_EXACTLY' => $path !== $value,
            'CONTAIN' => str_contains($path, $value),
            'NOT_CONTAIN' => ! str_contains($path, $value),
            // Patterns are checked before they are stored, but this runs on every
            // front-end request, so it is held to a budget here too: the option
            // can also be written straight by other code, and a rule that was
            // cheap against the probes can still be expensive against a path an
            // attacker chooses. {@see SafePattern}.
            'MATCH_REGEX' => SafePattern::matches($value, $path),
            default => false,
        };
    }

    /**
     * A path with no trailing slash, so `/widgets` and `/widgets/` compare equal.
     *
     * @param  string  $path  Path being compared.
     */
    private function normalizePath(string $path): string
    {
        $trimmed = trim($path, '/');

        return $trimmed === '' ? '/' : '/'.$trimmed;
    }
}
