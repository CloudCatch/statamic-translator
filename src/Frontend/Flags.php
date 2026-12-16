<?php

declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Frontend;

use CloudCatch\StatamicTranslator\Language\LanguageConfigRepository;
use CloudCatch\StatamicTranslator\Support\Escape;
use CloudCatch\StatamicTranslator\Support\Hooks;
use CloudCatch\StatamicTranslator\Support\Locales;
use CloudCatch\StatamicTranslator\Support\Xml;

/**
 * Which flag, if any, stands for a language.
 *
 * A flag is a country and a language is not, so every pairing here is a default
 * rather than a fact. English is spoken in more countries than any other
 * language; Arabic has no country that owns it; Esperanto has none at all.
 * So the map below is the opening position, a site owner can change any of it
 * from Settings, and code can change it through `translator_language_flag`.
 *
 * Regions are ISO 3166-1 alpha-2, plus the few subdivisions flag-icons ships
 * (`gb-wls`, `es-ct`) where a subdivision is the honest answer.
 *
 * An empty region means "this language gets no flag", which is a real answer
 * and the one a constructed or historical language gets. The switcher then
 * shows its name alone, which is better than showing the wrong country.
 */
final class Flags
{
    public const SHAPES = ['rectangle', 'square', 'circle'];

    /**
     * Where the copied flag files live, under the plugin directory.
     */
    private const PATH = '';

    /**
     * The default flag for each language this plugin can translate into.
     *
     * Comments mark the ones somebody will reasonably want to change.
     *
     * @var array<string, string>
     */
    private const REGIONS = [
        'af' => 'za',
        'sq' => 'al',
        'am' => 'et',
        'ar' => 'sa',    // Spoken across 20-odd countries; Saudi Arabia is a convention, not a claim.
        'an' => 'es',
        'hy' => 'am',
        'as' => 'in',
        'ay' => 'bo',
        'az' => 'az',
        'ba' => 'ru',
        'eu' => 'es-pv',
        'be' => 'by',
        'bn' => 'bd',
        'bs' => 'ba',
        'br' => 'fr',
        'bg' => 'bg',
        'my' => 'mm',
        'ca' => 'es-ct',
        'ceb' => 'ph',
        'zh' => 'cn',
        'zh-hant' => 'tw',    // Also written in Hong Kong and Macau.
        'co' => 'fr',
        'hr' => 'hr',
        'cs' => 'cz',
        'da' => 'dk',
        'nl' => 'nl',
        'en' => 'us',    // WordPress's own default is `en_US`. `en-gb` keeps the Union Jack.
        'en-gb' => 'gb',
        'eo' => '',      // Esperanto belongs to no country.
        'et' => 'ee',
        'fil' => 'ph',
        'fi' => 'fi',
        'fr' => 'fr',
        'fr-ca' => 'ca',
        'gl' => 'es-ga',
        'ka' => 'ge',
        'de' => 'de',
        'de-ch' => 'ch',
        'el' => 'gr',
        'gn' => 'py',
        'gu' => 'in',
        'ht' => 'ht',
        'ha' => 'ng',
        'haw' => 'us',
        'he' => 'il',
        'hi' => 'in',
        'hmn' => '',      // Spoken across China, Vietnam, Laos and Thailand; no country is right.
        'hu' => 'hu',
        'is' => 'is',
        'ig' => 'ng',
        'id' => 'id',
        'ga' => 'ie',
        'it' => 'it',
        'ja' => 'jp',
        'jv' => 'id',
        'kn' => 'in',
        'kk' => 'kz',
        'km' => 'kh',
        'rw' => 'rw',
        'ko' => 'kr',
        'ku' => '',      // Kurdish crosses four states and no flag of one of them is neutral.
        'ky' => 'kg',
        'lo' => 'la',
        'la' => '',      // Latin: the Vatican is a user, not an owner.
        'lv' => 'lv',
        'ln' => 'cd',
        'lt' => 'lt',
        'lb' => 'lu',
        'mk' => 'mk',
        'mg' => 'mg',
        'ms' => 'my',
        'ml' => 'in',
        'mt' => 'mt',
        'mi' => 'nz',
        'mr' => 'in',
        'mn' => 'mn',
        'ne' => 'np',
        'nb' => 'no',
        'nn' => 'no',
        'ny' => 'mw',
        'oc' => 'fr',
        'or' => 'in',
        'om' => 'et',
        'ps' => 'af',
        'fa' => 'ir',
        'pl' => 'pl',
        'pt' => 'pt',
        'pt-br' => 'br',
        'pa' => 'in',    // Also Pakistan, where it is written in Shahmukhi.
        'qu' => 'pe',
        'ro' => 'ro',
        'ru' => 'ru',
        'sm' => 'ws',
        'sa' => 'in',
        'gd' => 'gb-sct',
        'sr' => 'rs',
        'sn' => 'zw',
        'sd' => 'pk',
        'si' => 'lk',
        'sk' => 'sk',
        'sl' => 'si',
        'so' => 'so',
        'st' => 'ls',
        'es' => 'es',    // A site selling to Latin America will want `mx` or `ar`.
        'es-419' => 'mx',    // Latin America is 20 countries; Mexico is the largest of them and the usual stand-in.
        'su' => 'id',
        'sw' => 'ke',    // Also Tanzania, where it is the national language.
        'sv' => 'se',
        'tl' => 'ph',
        'tg' => 'tj',
        'ta' => 'in',    // Also Sri Lanka and Singapore.
        'tt' => 'ru',
        'te' => 'in',
        'th' => 'th',
        'ts' => 'za',
        'tn' => 'bw',
        'tr' => 'tr',
        'tk' => 'tm',
        'uk' => 'ua',
        'ur' => 'pk',
        'ug' => 'cn',
        'uz' => 'uz',
        'vi' => 'vn',
        'cy' => 'gb-wls',
        'fy' => 'nl',
        'wo' => 'sn',
        'xh' => 'za',
        'yi' => '',      // Yiddish has speakers in many countries and a state in none.
        'yo' => 'ng',
        'zu' => 'za',
    ];

    /**
     * Name of the list the build writes beside the files.
     */
    private const MANIFEST = 'manifest.json';

    /**
     * What a region code may look like before it is used to build a path.
     *
     * Loose on purpose: flag-icons has `arab`, `asean` and `cefta` as well as
     * `gb-wls`. The manifest decides what exists; this only keeps a path honest.
     */
    public const REGION_PATTERN = '/^[a-z]{2,5}(-[a-z]{2,3})?$/';

    /**
     * Regions the build shipped, keyed by code, or null until first asked.
     *
     * @var array<string, true>|null
     */
    private ?array $shipped = null;

    /**
     * Collects the overrides and where the files are.
     *
     * @param  LanguageConfigRepository  $config  Site configuration, which holds per-language overrides.
     * @param  string  $dir  Plugin directory, with a trailing slash.
     * @param  string  $url  Plugin URL, with a trailing slash.
     */
    public function __construct(
        private readonly LanguageConfigRepository $config,
        private readonly string $dir,
        private readonly string $url
    ) {}

    /**
     * Every default pairing, for the build script and its test.
     *
     * @return array<string, string> Locale => region, including the deliberate blanks.
     */
    public static function defaults(): array
    {
        return self::REGIONS;
    }

    /**
     * The region whose flag stands for a language, or an empty string for none.
     *
     * A site's own choice wins over the default, and a filter wins over both.
     *
     * @param  string  $locale  Locale code.
     */
    public function region(string $locale): string
    {
        $locale = Locales::normalize($locale);
        $overrides = $this->config->all()['language_flags'] ?? [];
        $region = is_array($overrides) && array_key_exists($locale, $overrides)
            ? (string) $overrides[$locale]
            : $this->stock($locale);

        /**
         * Filter the flag shown for a language.
         *
         * Return a region code such as `mx`, or an empty string for no flag.
         *
         * @param  string  $region  Region code, or an empty string.
         * @param  string  $locale  Locale the flag is for.
         */
        return (string) Hooks::filter('translator_language_flag', $region, $locale);
    }

    /**
     * The flag a language shows when nobody has picked one.
     *
     * The source language reads the country out of WordPress's own site locale
     * when that country has a flag we shipped: `en_US` is the United States,
     * `de_AT` is Austria, `en_AU` is Australia even though the catalog stores
     * that site as `en-gb`. A target language keeps the map below, because the
     * site locale is one country's answer and cannot speak for the others.
     *
     * @param  string  $locale  Locale code.
     */
    public function stock(string $locale): string
    {
        $locale = Locales::normalize($locale);
        $from_site = $this->regionFromSiteLocale($locale);

        if ($from_site !== '') {
            return $from_site;
        }

        return self::REGIONS[$locale] ?? self::REGIONS[$this->base($locale)] ?? '';
    }

    /**
     * The country WordPress is set to, when it is this language.
     *
     * @param  string  $locale  Locale the flag is for, already normalized.
     */
    private function regionFromSiteLocale(string $locale): string
    {
        if ($locale !== $this->config->source()) {
            return '';
        }

        $parts = explode('-', str_replace('_', '-', strtolower((string) config('app.locale', 'en'))));

        if (! isset($parts[1]) || $parts[0] !== $this->base($locale)) {
            return '';
        }

        $region = $parts[1];

        return preg_match(self::REGION_PATTERN, $region) === 1 && $this->isShipped($region)
            ? $region
            : '';
    }

    /**
     * The image for a language's flag, or an empty string when it has none.
     *
     * @param  string  $locale  Locale code.
     */
    public function url(string $locale): string
    {
        $region = $this->region($locale);

        if ($region === '' || ! $this->isShipped($region)) {
            return '';
        }

        return $this->url.self::PATH.$region.'.svg';
    }

    /**
     * The `<img>` for a language's flag, or an empty string when it has none.
     *
     * Decorative: it sits beside the language's own name, so a screen reader that
     * announced it would say the country twice and the language once. A language
     * with no flag of its own renders its name alone rather than a country that
     * only nearly fits.
     *
     * @param  string  $locale  Locale code.
     * @param  string  $shape  One of {@see self::SHAPES}.
     */
    public function img(string $locale, string $shape): string
    {
        $url = $this->url($locale);

        if ($url === '') {
            return '';
        }

        if (! in_array($shape, self::SHAPES, true)) {
            $shape = self::SHAPES[0];
        }

        return sprintf(
            '<img class="translator-switcher__flag translator-switcher__flag--%1$s" src="%2$s" alt="" width="20" height="15" loading="lazy" decoding="async" />',
            Xml::escape($shape),
            Escape::url($url)
        );
    }

    /**
     * Every region the build shipped a file for, sorted.
     *
     * What the settings picker offers, so nobody can choose a flag that would
     * then show nothing.
     *
     * @return string[]
     */
    public function shipped(): array
    {
        return array_keys($this->manifest());
    }

    /**
     * Whether a flag file was shipped for a region.
     *
     * A region nobody copied is one the build did not know about, which is a
     * missing file rather than a broken image on somebody's site.
     *
     * @param  string  $region  Region code.
     */
    public function isShipped(string $region): bool
    {
        return isset($this->manifest()[$region]);
    }

    /**
     * The build's list of what it copied, read once.
     *
     * One file read on first use instead of a stat per language per request.
     * A build that has not run yet has no manifest and so no flags, which is the
     * same answer the missing files would have given, one at a time.
     *
     * @return array<string, true>
     */
    private function manifest(): array
    {
        if ($this->shipped !== null) {
            return $this->shipped;
        }

        $this->shipped = [];

        $path = $this->dir.self::PATH.self::MANIFEST;

        if (! is_readable($path)) {
            return $this->shipped;
        }

        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents, WordPressVIPMinimum.Performance.FetchingRemoteData.FileGetContentsUnknown -- Shipped manifest inside the plugin directory, which stays readable on VIP.
        $codes = json_decode((string) file_get_contents($path), true);

        if (! is_array($codes)) {
            return $this->shipped;
        }

        foreach ($codes as $code) {
            // The manifest is the build's, but a path is still built from each
            // entry, so each is held to the same shape a setting is.
            if (is_string($code) && preg_match(self::REGION_PATTERN, $code) === 1) {
                $this->shipped[$code] = true;
            }
        }

        return $this->shipped;
    }

    /**
     * The language a regional variant belongs to: `pt` for `pt-br`.
     *
     * @param  string  $locale  Locale code.
     */
    private function base(string $locale): string
    {
        $dash = strpos($locale, '-');

        return $dash === false ? $locale : substr($locale, 0, $dash);
    }
}
