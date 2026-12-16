<?php

declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Language;

use CloudCatch\StatamicTranslator\Cache\TranslationCache;
use CloudCatch\StatamicTranslator\Frontend\Flags;
use CloudCatch\StatamicTranslator\Frontend\FloatingSwitcher;
use CloudCatch\StatamicTranslator\Frontend\SwitcherOptions;
use CloudCatch\StatamicTranslator\Media\UrlRules;
use CloudCatch\StatamicTranslator\Providers\MicrosoftTranslationProvider;
use CloudCatch\StatamicTranslator\Routing\ExcludedPaths;
use CloudCatch\StatamicTranslator\Routing\LocaleSlugs;
use CloudCatch\StatamicTranslator\Support\Hooks;
use CloudCatch\StatamicTranslator\Support\Locales;
use CloudCatch\StatamicTranslator\Support\SafePattern;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Reads/writes site-wide language configuration (low-volume, in wp_options).
 */
final class LanguageConfigRepository
{
    public const OPTION = 'translator_languages';

    private const CACHE_KEY = 'translator:settings';

    /**
     * Settings changed in this request are held here until the next read.
     */

    /**
     * The registers a language can be asked for: lean formal, or lean informal.
     *
     * The vocabulary is DeepL's, which is the one service that offers the
     * choice. A language with no grammatical register ignores it.
     *
     * @var string[]
     */
    public const REGISTERS = ['more', 'less'];

    public const REGISTER_FORMAL = 'more';

    public const REGISTER_INFORMAL = 'less';

    /**
     * Longest the brand voice and a language's instructions may be.
     *
     * Both are read into every refinement prompt, so they are a paragraph or
     * two, not a style guide.
     */
    public const MAX_VOICE_LENGTH = 2048;

    public const MAX_INSTRUCTIONS_LENGTH = 1024;

    public const DEFAULTS = [
        'source' => 'en',
        'enabled' => [],
        'slugs' => [],   // Locale => custom URL segment, for the few that want one.
        'archive_slugs' => [],   // Locale => [ source base => translated base ], for archives/taxonomies.
        'fallback' => 'source', // "source" = show source text on failure.
        'immediate' => true,     // Translate missing strings on first request.
        'debug' => false,
        'mt_provider' => 'auto',   // Fast translation provider, or automatic selection.
        'microsoft_region' => '',       // Azure region of the Translator resource; '' for a global one.
        'microsoft_cloud' => '',       // 'public', 'government', or '' to follow a usgov region.
        'formality' => [],  // Locale => "more" or "less", for languages whose grammar has a register.
        'mt_quality_first_view' => false,    // Opt in: ask for the slower, better model even while a visitor waits.
        'quality_upgrade' => false,    // Opt in: redo fast first-view translations with the better model in the background.
        'warmup' => false,    // Opt in: saving a post then spends provider quota in the background.
        'auto_redirect' => false,    // Send new visitors to the language their browser asks for.
        'delete_data' => false,    // Opt in: destroy translations when the plugin is deleted.
        'dynamic' => false,    // Opt in: translate what the page loads over AJAX and REST afterwards.
        'translate_email' => false,    // Opt in: translate outgoing mail into the recipient's language.
        'translate_pdf' => false,    // Opt in: translate the PDFs other plugins build, into the customer's language.
        'switcher_layout' => 'list',   // Shape every switcher takes unless its own placement says otherwise.
        'switcher_labels' => 'native', // How languages are named: in themselves, by default.
        'switcher_flags' => 'off',    // Flags beside language names, wherever a switcher renders.
        'switcher_flag_shape' => 'rectangle',
        'language_flags' => [],  // Per-language flag overrides: locale => region, or '' for none.

        // The switcher a site gets without placing anything: a corner of every
        // page, for sites that do not want a block, a menu item or a shortcode.
        'switcher_floating' => false,
        'switcher_floating_position' => 'bottom_right',
        'switcher_floating_offset' => 24,       // Pixels from both edges, so it can clear a chat bubble.
        'switcher_floating_layout' => 'dropdown',
        'switcher_floating_on_mobile' => true,
        'switcher_floating_only_when_alone' => true,     // Stay away from pages that already show a switcher.
        'excluded_paths' => [],  // Ordered rules for content that is not translated.
        'protected_terms' => [],  // Brand names the translator must leave spelled as written.
        'glossary' => [],  // Rules: this term, in this language (or all), becomes that translation (or stays as written).
        'media_urls' => [],  // Rules: this address, in this language (or all), is shown as that one. For files outside the Media Library.

        // What the AI reviewer is told about the site before it sees a string:
        // who the site is and how it speaks, then per-language rules.
        'brand_voice' => '',
        'language_instructions' => [],  // Locale => plain-language rules for that language.

        // Spend. A limit of 0 is no limit; outside production nothing is sent
        // unless the site opts in, because a copied database carries live keys.
        'monthly_character_limit' => 0,
        'allow_provider_outside_production' => false,
    ];

    /**
     * The raw option the memo below was built from.
     *
     * @var array<string, mixed>|null
     */
    private ?array $memo_source = null;

    /**
     * The sanitized configuration built from {@see self::$memo_source}.
     *
     * @var array<string, mixed>|null
     */
    private ?array $memo = null;

    /**
     * What the config file and the database held when last read, kept for the request.
     *
     * Reading it costs a query, and this is asked for by every link on a page.
     *
     * @var array<string, mixed>|null
     */
    private ?array $stored_memo = null;

    /**
     * Full configuration array (merged with defaults).
     *
     * Reading the option is cheap -- WordPress caches it -- but turning it into
     * the shape callers expect is not: every exclusion rule is re-validated,
     * regex rules re-compiled, every locale re-normalized. Almost everything the
     * plugin does asks this at least once, and the URL builder asks it for every
     * internal link on the page, so the same work was being redone a few hundred
     * times a request. None of it shows up in a query count; it is pure CPU.
     *
     * Keyed on the stored value rather than invalidated by a hook, so a write
     * made by any route -- this class, a direct update_option(), an importer --
     * is picked up without anything having to remember to announce it.
     *
     * @return array{source:string, enabled:string[], slugs:array<string,string>, archive_slugs:array<string, array<string,string>>, fallback:string, immediate:bool, debug:bool, mt_provider:string, microsoft_region:string, microsoft_cloud:string, formality:array<string,string>, mt_quality_first_view:bool, quality_upgrade:bool, warmup:bool, auto_redirect:bool, delete_data:bool, dynamic:bool, translate_email:bool, translate_pdf:bool, switcher_layout:string, switcher_labels:string, switcher_flags:string, switcher_flag_shape:string, language_flags:array<string,string>, switcher_floating:bool, switcher_floating_position:string, switcher_floating_offset:int, switcher_floating_layout:string, switcher_floating_on_mobile:bool, switcher_floating_only_when_alone:bool, excluded_paths:array<int, array{kind:string, operator:string, value:string, languages:string[], behavior:string, hide_switcher:bool, include_archive?:bool}>, protected_terms:string[], glossary:array<int, array{term:string, locale:string, translation:string}>, media_urls:array<int, array{url:string, locale:string, replacement:string}>, brand_voice:string, language_instructions:array<string,string>, monthly_character_limit:int, allow_provider_outside_production:bool}
     */
    public function all(): array
    {
        $stored = $this->stored();

        // An unconfigured site's source language is guessed from the site locale
        // and a filter rather than read from the option, so there is no stored
        // value standing behind it to notice changing. That site has no rules to
        // validate either, which is the expensive part, so it loses nothing.
        $memoizable = isset($stored['source']);

        if ($memoizable && $this->memo !== null && $stored === $this->memo_source) {
            return $this->memo;
        }

        $config = array_merge(self::DEFAULTS, $stored);

        // An install where nobody has saved settings yet has no opinion on this;
        // anything saved since, including a deliberate "English", is left alone.
        if (! isset($stored['source'])) {
            $config['source'] = $this->assumedSource();
        }

        $config['source'] = Locales::normalize((string) $config['source']);
        $config['enabled'] = $this->sanitizeEnabled((array) $config['enabled'], $config['source']);
        $config['slugs'] = $this->sanitizeSlugs((array) $config['slugs'], $config['enabled']);
        $config['archive_slugs'] = $this->sanitizeArchiveSlugs((array) $config['archive_slugs'], $config['enabled']);
        $config['immediate'] = (bool) $config['immediate'];
        $config['debug'] = (bool) $config['debug'];
        $config['fallback'] = in_array($config['fallback'], ['source', 'empty'], true) ? $config['fallback'] : 'source';
        $config['mt_provider'] = (string) $config['mt_provider'];
        $config['microsoft_region'] = self::sanitizeRegion($config['microsoft_region']);
        $config['microsoft_cloud'] = self::sanitizeCloud($config['microsoft_cloud'] ?? '');
        $config['formality'] = $this->sanitizeFormality((array) $config['formality'], $config['enabled']);
        $config['warmup'] = (bool) $config['warmup'];
        $config['auto_redirect'] = (bool) $config['auto_redirect'];
        $config['delete_data'] = (bool) $config['delete_data'];
        $config['dynamic'] = (bool) $config['dynamic'];
        $config['translate_email'] = (bool) $config['translate_email'];
        $config['translate_pdf'] = (bool) $config['translate_pdf'];
        $config['excluded_paths'] = $this->sanitizeExcludedPaths((array) $config['excluded_paths'], $config['enabled']);
        $config['protected_terms'] = $this->sanitizeProtectedTerms((array) $config['protected_terms']);
        $config['glossary'] = Glossary::sanitize((array) $config['glossary'], $config['enabled']);
        $config['media_urls'] = UrlRules::sanitize((array) $config['media_urls'], $config['enabled']);

        $config['brand_voice'] = self::sanitizeProse($config['brand_voice'], self::MAX_VOICE_LENGTH);
        $config['language_instructions'] = $this->sanitizeInstructions((array) $config['language_instructions'], $config['enabled']);

        $config['switcher_floating'] = (bool) $config['switcher_floating'];
        $config['switcher_floating_on_mobile'] = (bool) $config['switcher_floating_on_mobile'];
        $config['switcher_floating_only_when_alone'] = (bool) $config['switcher_floating_only_when_alone'];
        $config['switcher_floating_position'] = in_array($config['switcher_floating_position'], FloatingSwitcher::POSITIONS, true)
            ? (string) $config['switcher_floating_position']
            : self::DEFAULTS['switcher_floating_position'];
        $config['switcher_floating_layout'] = in_array($config['switcher_floating_layout'], FloatingSwitcher::LAYOUTS, true)
            ? (string) $config['switcher_floating_layout']
            : self::DEFAULTS['switcher_floating_layout'];

        // Far enough to clear a cookie bar, near enough to stay in the corner.
        $config['switcher_floating_offset'] = min(200, max(0, (int) $config['switcher_floating_offset']));
        $config['language_flags'] = $this->sanitizeLanguageFlags((array) $config['language_flags'], $config['enabled'], $config['source']);

        $config['monthly_character_limit'] = max(0, (int) $config['monthly_character_limit']);
        $config['allow_provider_outside_production'] = (bool) $config['allow_provider_outside_production'];
        $config['mt_quality_first_view'] = (bool) $config['mt_quality_first_view'];
        $config['quality_upgrade'] = (bool) $config['quality_upgrade'];

        // The switcher's own vocabulary is defined once, in SwitcherOptions, so a
        // value this does not recognize is one that placement could not render.
        foreach (SwitcherOptions::settingChoices() as $setting => $choices) {
            $config[$setting] = in_array($config[$setting], $choices, true)
                ? (string) $config[$setting]
                : self::DEFAULTS[$setting];
        }

        // Settings the plugin no longer has, left behind by an older version.
        $config = array_intersect_key($config, self::DEFAULTS);

        if ($memoizable) {
            $this->memo_source = $stored;
            $this->memo = $config;
        }

        return $config;
    }

    /**
     * The configured source locale.
     */
    public function source(): string
    {
        return $this->all()['source'];
    }

    /**
     * Enabled target locales.
     *
     * @return string[]
     */
    public function enabled(): array
    {
        return $this->all()['enabled'];
    }

    /**
     * Custom URL segments, keyed by locale. Sparse: only languages that have one.
     *
     * @return array<string, string>
     */
    public function slugs(): array
    {
        return $this->all()['slugs'];
    }

    /**
     * The register a language should lean towards, or an empty string for the
     * provider's default.
     *
     * @param  string  $locale  Target locale.
     * @return string One of {@see self::REGISTERS}, or ''.
     */
    public function formality(string $locale): string
    {
        return $this->all()['formality'][Locales::normalize($locale)] ?? '';
    }

    /**
     * The site's glossary rules, sanitized.
     *
     * @return array<int, array{term:string, locale:string, translation:string}>
     */
    public function glossary(): array
    {
        return $this->all()['glossary'];
    }

    /**
     * Who the site is and how it speaks, for the AI reviewer. Empty until written.
     */
    public function brandVoice(): string
    {
        return $this->all()['brand_voice'];
    }

    /**
     * Plain-language rules for one target language, or '' when there are none.
     *
     * @param  string  $locale  Target locale.
     */
    public function instructions(string $locale): string
    {
        return $this->all()['language_instructions'][Locales::normalize($locale)] ?? '';
    }

    /**
     * Translated archive/taxonomy bases, keyed by locale then source base.
     *
     * Sparse at both levels: only the locales and only the bases that have a
     * translation appear.
     *
     * @return array<string, array<string, string>>
     */
    public function archiveSlugs(): array
    {
        return $this->all()['archive_slugs'];
    }

    /**
     * Whether a locale is an enabled target.
     *
     * @param  string  $locale  Locale code.
     */
    public function isEnabled(string $locale): bool
    {
        return in_array(Locales::normalize($locale), $this->enabled(), true);
    }

    /**
     * Persist configuration (merged over existing values).
     *
     * @param  array<string, mixed>  $data  Partial configuration.
     */
    public function save(array $data): void
    {
        $current = $this->all();
        $merged = array_merge($current, $data);

        $merged['source'] = Locales::normalize((string) $merged['source']);
        $merged['enabled'] = $this->sanitizeEnabled((array) $merged['enabled'], $merged['source']);
        $merged['slugs'] = $this->sanitizeSlugs((array) $merged['slugs'], $merged['enabled']);
        $merged['archive_slugs'] = $this->sanitizeArchiveSlugs((array) ($merged['archive_slugs'] ?? []), $merged['enabled']);
        $merged['excluded_paths'] = $this->sanitizeExcludedPaths((array) $merged['excluded_paths'], $merged['enabled']);
        $merged['protected_terms'] = $this->sanitizeProtectedTerms((array) ($merged['protected_terms'] ?? []));
        $merged['glossary'] = Glossary::sanitize((array) ($merged['glossary'] ?? []), $merged['enabled']);
        $merged['media_urls'] = UrlRules::sanitize((array) ($merged['media_urls'] ?? []), $merged['enabled']);
        $merged['formality'] = $this->sanitizeFormality((array) ($merged['formality'] ?? []), $merged['enabled']);

        $merged['microsoft_region'] = self::sanitizeRegion($merged['microsoft_region'] ?? '');
        $merged['microsoft_cloud'] = self::sanitizeCloud($merged['microsoft_cloud'] ?? '');
        $merged['brand_voice'] = self::sanitizeProse($merged['brand_voice'] ?? '', self::MAX_VOICE_LENGTH);
        $merged['language_instructions'] = $this->sanitizeInstructions((array) ($merged['language_instructions'] ?? []), $merged['enabled']);

        $source_changed = $current['source'] !== $merged['source'];

        // Only what changed is stored. Writing the whole merged array would freeze today's config
        // file into the database, and a later change to the file would silently stop applying.
        $this->persist($this->changedSettings($merged, $current, $data));

        // Cached translations are keyed by the hash of the source string, so a
        // new source language rehashes every page. The old entries are then
        // neither overwritten nor read -- they just sit there for a day. Told to
        // go rather than left to expire, because a hash that collided across the
        // two languages would serve a translation of the wrong original.
        if ($source_changed) {
            app(TranslationCache::class)->flush();
        }
    }

    /**
     * The source language to assume before anyone has chosen one.
     *
     * A site nobody has configured is almost certainly written in the language
     * WordPress itself is set to. Guessing English matters more than it sounds:
     * the source is asserted to the translation service rather than detected by
     * it, so a German site left on the old default would pay to have German
     * mistranslated as English and then keep serving it from memory.
     *
     * Falls back to English for a site language neither service can read.
     */
    private function assumedSource(): string
    {
        $locale = Locales::normalize((string) config('app.locale', 'en'));

        if (! Locales::isKnown($locale)) {
            $locale = self::DEFAULTS['source'];
        }

        /**
         * Filter the source language assumed before one has been configured.
         *
         * Ignored once a source language has been saved, since an explicit
         * choice outranks a guess.
         *
         * @param  string  $locale  Source locale.
         */
        return (string) Hooks::filter('translator_assumed_source', $locale);
    }

    /**
     * Sanitize a list of target locales: known, well-formed, unique, excluding source.
     *
     * @param  string[]  $enabled  Raw enabled list.
     * @param  string  $source  Source locale to exclude.
     * @return string[]
     */
    private function sanitizeEnabled(array $enabled, string $source): array
    {
        $clean = [];
        foreach ($enabled as $locale) {
            $code = Locales::normalize((string) $locale);
            if ($code === '' || $code === $source) {
                continue;
            }
            if (! Locales::isValidFormat($code)) {
                continue;
            }
            $clean[$code] = true;
        }

        return array_keys($clean);
    }

    /**
     * Sanitize the locale => custom slug map.
     *
     * Only slugs that could actually be routed survive. A slug for a language the
     * site no longer serves is dropped rather than kept, so re-enabling a language
     * cannot silently resurrect a segment nobody remembers choosing. A slug equal
     * to its own locale is the default and is not worth storing.
     *
     * Anything that would make two URLs mean the same thing, or one URL mean two
     * things, is refused here as well as at the REST layer: the option is writable
     * by other code, and an ambiguous map would be decided per request by nothing
     * more principled than array order.
     *
     * @param  array<string, string>  $slugs  Raw locale => slug map.
     * @param  string[]  $enabled  Enabled target locales.
     * @return array<string, string>
     */
    private function sanitizeSlugs(array $slugs, array $enabled): array
    {
        $clean = [];
        $taken = array_fill_keys($enabled, true);

        foreach ($enabled as $locale) {
            if (! isset($slugs[$locale])) {
                continue;
            }

            $slug = LocaleSlugs::sanitize((string) $slugs[$locale]);

            if ($slug === $locale || ! LocaleSlugs::isValid($slug)) {
                continue;
            }

            // Another language's code or slug, so one of the two would be unreachable.
            if (isset($taken[$slug])) {
                continue;
            }

            $taken[$slug] = true;
            $clean[$locale] = $slug;
        }

        return $clean;
    }

    /**
     * Sanitize the per-locale archive/taxonomy base translations.
     *
     * Shape: locale => [ source base => translated base ]. Each value is a single
     * URL segment; a translation equal to its source base, or clashing with
     * another base's translation in the same locale, is dropped rather than stored
     * so two bases can never resolve to one URL segment.
     *
     * @param  array<string, mixed>  $archive_slugs  Raw map.
     * @param  string[]  $enabled  Enabled target locales.
     * @return array<string, array<string, string>>
     */
    private function sanitizeArchiveSlugs(array $archive_slugs, array $enabled): array
    {
        $clean = [];

        foreach ($enabled as $locale) {
            if (! isset($archive_slugs[$locale]) || ! is_array($archive_slugs[$locale])) {
                continue;
            }

            $taken = [];

            foreach ($archive_slugs[$locale] as $base => $translated) {
                $base = LocaleSlugs::sanitize((string) $base);
                $translated = LocaleSlugs::sanitize((string) $translated);

                if ($base === '' || $base === $translated || ! LocaleSlugs::isValid($translated)) {
                    continue;
                }

                if (isset($taken[$translated])) {
                    continue;
                }

                $taken[$translated] = true;
                $clean[$locale][$base] = $translated;
            }
        }

        return $clean;
    }

    /**
     * Sanitize the ordered list of exclusion rules.
     *
     * Rebuilt entry by entry rather than trusted, because every one of these is
     * read on the front end of every request: a rule with an unusable operator
     * would silently match nothing, and a rule with a broken pattern would raise a
     * warning on every page of the site. A rule that cannot be honoured is dropped
     * here rather than stored and worked around later.
     *
     * Order is meaningful and is preserved: the first rule that matches decides,
     * so a narrow exception is expected to sit above the broad rule it qualifies.
     * A rule saved before kinds existed is a path rule.
     *
     * @param  array<int, mixed>  $rules  Raw rules.
     * @param  string[]  $enabled  Enabled target locales.
     * @return array<int, array{kind:string, operator:string, value:string, languages:string[], behavior:string, hide_switcher:bool, include_archive?:bool}>
     */
    private function sanitizeExcludedPaths(array $rules, array $enabled): array
    {
        $clean = [];

        foreach ($rules as $rule) {
            if (! is_array($rule)) {
                continue;
            }

            $value = trim((string) ($rule['value'] ?? ''));

            if ($value === '') {
                continue;
            }

            $kind = in_array($rule['kind'] ?? '', ExcludedPaths::KINDS, true)
                ? (string) $rule['kind']
                : ExcludedPaths::KIND_PATH;

            $operator = in_array($rule['operator'] ?? '', ExcludedPaths::OPERATORS, true)
                ? (string) $rule['operator']
                : 'START_WITH';

            // A pattern that does not compile would warn on every request it was
            // tested against, and one that backtracks catastrophically would burn
            // CPU on every request instead. Neither reaches the option.
            if ($kind === ExcludedPaths::KIND_PATH && $operator === 'MATCH_REGEX' && ! SafePattern::isUsable($value)) {
                continue;
            }

            $languages = array_map(
                static fn ($locale): string => Locales::normalize((string) $locale),
                (array) ($rule['languages'] ?? [])
            );

            $entry = [
                'kind' => $kind,
                'operator' => $operator,
                'value' => $value,
                // Only languages the site actually serves. A rule naming one it
                // does not would look like it applied to something.
                'languages' => array_values(array_intersect($languages, $enabled)),
                'behavior' => in_array($rule['behavior'] ?? '', ExcludedPaths::BEHAVIORS, true)
                    ? (string) $rule['behavior']
                    : ExcludedPaths::REDIRECT,
                'hide_switcher' => ! empty($rule['hide_switcher']),
            ];

            // The archive checkbox is a post-type and taxonomy concern. A path
            // rule that carried one would look like it did something it cannot.
            if ($kind !== ExcludedPaths::KIND_PATH) {
                $entry['include_archive'] = ! empty($rule['include_archive']);
            }

            $clean[] = $entry;
        }

        return $clean;
    }

    /**
     * Keep only the flag choices that name a language the site offers.
     *
     * The source language is offered too: it is in every switcher, and an
     * English site selling to the United States wants `us` there more than
     * anywhere.
     *
     * @param  array<string, string>  $flags  Locale => region, as submitted.
     * @param  string[]  $enabled  Enabled target locales.
     * @param  string  $source  Source locale.
     * @return array<string, string>
     */
    private function sanitizeLanguageFlags(array $flags, array $enabled, string $source): array
    {
        $clean = [];
        $offered = array_merge([$source], $enabled);

        foreach ($flags as $locale => $region) {
            $locale = Locales::normalize((string) $locale);

            // A flag for a language the site does not offer is a setting nothing
            // can read, and one more row for the next person to wonder about.
            if (! in_array($locale, $offered, true)) {
                continue;
            }

            $region = strtolower(trim((string) $region));

            // An empty region is a real choice: this language shows no flag.
            if ($region === '') {
                $clean[$locale] = '';

                continue;
            }

            // Shape only. Whether a file exists for it is the build's to say, and
            // Flags asks the build's manifest before printing anything.
            if (preg_match(Flags::REGION_PATTERN, $region) === 1) {
                $clean[$locale] = $region;
            }
        }

        return $clean;
    }

    /**
     * Keep only register choices for languages the site serves.
     *
     * Sparse: "default" is the absence of a choice and is not stored, so the
     * map only ever names languages someone made a decision about. Whether the
     * provider can honour a choice is the provider's to decide; the option
     * records intent, not capability.
     *
     * @param  array<string, mixed>  $formality  Locale => register, as submitted.
     * @param  string[]  $enabled  Enabled target locales.
     * @return array<string, string> Locale => "more" or "less".
     */
    private function sanitizeFormality(array $formality, array $enabled): array
    {
        $clean = [];

        foreach ($formality as $locale => $register) {
            $locale = Locales::normalize((string) $locale);

            if (! in_array($locale, $enabled, true)) {
                continue;
            }

            $register = strtolower(trim((string) $register));

            if (in_array($register, self::REGISTERS, true)) {
                $clean[$locale] = $register;
            }
        }

        return $clean;
    }

    /**
     * Keep only instructions for languages the site serves, each trimmed to size.
     *
     * Sparse like the register map: a language nobody wrote a rule for has no
     * entry, so the prompt says nothing about it rather than quoting a blank.
     *
     * @param  array<string, mixed>  $instructions  Locale => rules, as submitted.
     * @param  string[]  $enabled  Enabled target locales.
     * @return array<string, string>
     */
    private function sanitizeInstructions(array $instructions, array $enabled): array
    {
        $clean = [];

        foreach ($instructions as $locale => $text) {
            $locale = Locales::normalize((string) $locale);

            if (! in_array($locale, $enabled, true)) {
                continue;
            }

            $text = self::sanitizeProse($text, self::MAX_INSTRUCTIONS_LENGTH);

            if ($text !== '') {
                $clean[$locale] = $text;
            }
        }

        return $clean;
    }

    /**
     * An Azure region name as it goes in a header: lowercase, letters and digits.
     *
     * "West Europe" in the portal is "westeurope" on the wire, and the header
     * must match the resource exactly, so anything that is not a region-shaped
     * token is dropped rather than sent to fail every request.
     *
     * @param  mixed  $region  Submitted region.
     */
    private static function sanitizeRegion(mixed $region): string
    {
        if (! is_scalar($region)) {
            return '';
        }

        $region = strtolower(str_replace(' ', '', trim((string) $region)));

        return preg_match('/^[a-z0-9]{2,40}$/', $region) === 1 ? $region : '';
    }

    /**
     * `public` or `government`, or '' when the site has not chosen.
     *
     * '' is not "public": a region whose name starts with `usgov` still selects
     * Azure Government. Anything else is dropped. The names match
     * {@see MicrosoftTranslationProvider::CLOUD_PUBLIC}
     * and `CLOUD_GOVERNMENT`.
     *
     * @param  mixed  $cloud  Submitted cloud.
     */
    private static function sanitizeCloud(mixed $cloud): string
    {
        if (! is_string($cloud)) {
            return '';
        }

        $cloud = strtolower(trim($cloud));

        return in_array($cloud, ['public', 'government'], true) ? $cloud : '';
    }

    /**
     * Free text destined for a prompt: plain, trimmed, no longer than allowed.
     *
     * Tags are stripped rather than escaped because this is read by a model,
     * not a browser; an escaped entity would be quoted back to it as noise.
     *
     * @param  mixed  $text  Submitted text.
     * @param  int  $max  Most characters to keep.
     */
    private static function sanitizeProse(mixed $text, int $max): string
    {
        $text = trim(strip_tags((string) $text));

        return mb_substr($text, 0, $max);
    }

    /**
     * Sanitize brand names that must survive translation verbatim.
     *
     * Trim, drop empties, unique (first wins). The list is site-wide: the
     * protector restores the configured spelling for every target locale.
     *
     * @param  mixed[]  $terms  Raw terms.
     * @return string[]
     */
    private function sanitizeProtectedTerms(array $terms): array
    {
        $clean = [];

        foreach ($terms as $term) {
            $term = trim((string) $term);

            if ($term === '') {
                continue;
            }

            $clean[$term] = true;
        }

        return array_keys($clean);
    }

    /**
     * Settings table name.
     */
    public static function table(): string
    {
        return config('translator.table_prefix', 'translator_').'settings';
    }

    /**
     * What is stored: the config file with anything saved from the control panel on top.
     *
     * @return array<string, mixed>
     */
    private function stored(): array
    {
        if ($this->stored_memo !== null) {
            return $this->stored_memo;
        }

        $stored = [];

        foreach (self::DEFAULTS as $key => $default) {
            $configured = config('translator.'.$key);

            if ($configured !== null) {
                $stored[$key] = $configured;
            }
        }

        // One cache read in steady state. The rows are small and change only when somebody saves
        // settings, which forgets them, so a page served from a static cache costs no query at all.
        try {
            $rows = Cache::remember(
                self::CACHE_KEY,
                3600,
                static function (): array {
                    $out = [];

                    foreach (DB::table(self::table())->get() as $row) {
                        $out[(string) $row->key] = json_decode((string) $row->value, true);
                    }

                    return $out;
                }
            );

            foreach ($rows as $key => $value) {
                if (array_key_exists($key, self::DEFAULTS)) {
                    $stored[$key] = $value;
                }
            }
        } catch (\Throwable) {
            // No database yet, as during install: the config file is all there is.
        }

        return $this->stored_memo = $stored;
    }

    /**
     * Write the settings to the database.
     *
     * @param  array<string, mixed>  $settings  Full, sanitized settings.
     */
    private function persist(array $settings): void
    {
        $now = now();

        foreach (array_intersect_key($settings, self::DEFAULTS) as $key => $value) {
            DB::table(self::table())->updateOrInsert(
                ['key' => $key],
                ['value' => json_encode($value), 'updated_at' => $now, 'created_at' => $now]
            );
        }

        Cache::forget(self::CACHE_KEY);

        $this->memo = null;
        $this->memo_source = null;
        $this->stored_memo = null;
    }

    /**
     * The settings worth writing: those the caller named, and any whose sanitised value moved.
     *
     * @param  array<string, mixed>  $merged  Sanitised settings after the change.
     * @param  array<string, mixed>  $current  Sanitised settings before it.
     * @param  array<string, mixed>  $data  What the caller submitted.
     * @return array<string, mixed>
     */
    private function changedSettings(array $merged, array $current, array $data): array
    {
        $out = [];

        foreach ($merged as $key => $value) {
            if (array_key_exists($key, $data) || ($current[$key] ?? null) !== $value) {
                $out[$key] = $value;
            }
        }

        return $out;
    }

    /**
     * Forget what was read, so the next call reads again.
     */
    public function flush(): void
    {
        Cache::forget(self::CACHE_KEY);

        $this->memo = null;
        $this->memo_source = null;
        $this->stored_memo = null;
    }
}
