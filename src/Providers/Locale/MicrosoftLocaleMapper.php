<?php

declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Providers\Locale;

/**
 * Maps WordPress locales to Microsoft Translator language codes.
 *
 * Microsoft uses lowercase BCP-47 language tags. A few languages are only
 * offered per script ("zh-Hans", "sr-Cyrl") or per region ("pt-pt", "fr-ca"),
 * and the bare code then means one of them: "pt" is Brazilian, "fr" is France.
 * All of that lives here so the engine never deals in provider codes.
 */
final class MicrosoftLocaleMapper
{
    /**
     * Languages Microsoft Translator offers for text translation.
     *
     * A snapshot of `GET /languages?api-version=3.0&scope=translation`, keyed
     * by the bare language, last taken 2026-10-13. Microsoft adds languages a
     * few at a time; re-run that endpoint before assuming one is missing.
     *
     * @var string[]
     */
    private const SUPPORTED = [
        'af',
        'am',
        'ar',
        'as',
        'az',
        'ba',
        'bg',
        'bho',
        'bn',
        'bo',
        'brx',
        'bs',
        'ca',
        'cs',
        'cy',
        'da',
        'de',
        'doi',
        'dsb',
        'dv',
        'el',
        'en',
        'es',
        'et',
        'eu',
        'fa',
        'fi',
        'fil',
        'fj',
        'fo',
        'fr',
        'ga',
        'gl',
        'gom',
        'gu',
        'ha',
        'he',
        'hi',
        'hne',
        'hr',
        'hsb',
        'ht',
        'hu',
        'hy',
        'id',
        'ig',
        'ikt',
        'is',
        'it',
        'iu',
        'ja',
        'ka',
        'kk',
        'km',
        'kmr',
        'kn',
        'ko',
        'ks',
        'ku',
        'ky',
        'ln',
        'lo',
        'lt',
        'lug',
        'lv',
        'lzh',
        'mai',
        'mg',
        'mi',
        'mk',
        'ml',
        'mn',
        'mni',
        'mr',
        'ms',
        'mt',
        'mww',
        'my',
        'nb',
        'ne',
        'nl',
        'nso',
        'nya',
        'or',
        'otq',
        'pa',
        'pl',
        'prs',
        'ps',
        'pt',
        'ro',
        'ru',
        'run',
        'rw',
        'sd',
        'si',
        'sk',
        'sl',
        'sm',
        'sn',
        'so',
        'sq',
        'sr',
        'st',
        'sv',
        'sw',
        'ta',
        'te',
        'th',
        'ti',
        'tk',
        'tn',
        'to',
        'tr',
        'tt',
        'ty',
        'ug',
        'uk',
        'ur',
        'uz',
        'vi',
        'xh',
        'yo',
        'yua',
        'yue',
        'zh',
        'zu',
    ];

    /**
     * Locale (or language) => Microsoft code, where it is not the bare language.
     *
     * Portuguese is the one to watch: Microsoft's "pt" is Brazilian, so a
     * Portuguese site must ask for "pt-pt" or its readers get the other side
     * of the Atlantic.
     *
     * @var array<string, string>
     */
    private const OVERRIDES = [
        'fr_ca' => 'fr-ca',
        'mn' => 'mn-Cyrl',
        'mn_mong' => 'mn-Mong',
        'nn' => 'nb',
        'no' => 'nb',
        'pt' => 'pt-pt',
        'pt_br' => 'pt',
        'pt_pt' => 'pt-pt',
        'sr' => 'sr-Cyrl',
        'sr_latn' => 'sr-Latn',
        'sr_rs' => 'sr-Cyrl',
        'tl' => 'fil',
        'zh' => 'zh-Hans',
        'zh_cn' => 'zh-Hans',
        'zh_hans' => 'zh-Hans',
        'zh_sg' => 'zh-Hans',
        'zh_hant' => 'zh-Hant',
        'zh_hk' => 'zh-Hant',
        'zh_tw' => 'zh-Hant',
    ];

    /**
     * Languages reachable only through an override, not listed as themselves.
     *
     * @var string[]
     */
    private const ALIASES = ['nn', 'no', 'tl'];

    /**
     * The Microsoft code for a locale, or null when unsupported.
     *
     * @param  string  $locale  WordPress locale.
     */
    public function code(string $locale): ?string
    {
        $language = $this->language($locale);

        if ($language === '') {
            return null;
        }

        if (! in_array($language, self::SUPPORTED, true) && ! in_array($language, self::ALIASES, true)) {
            return null;
        }

        $full = $this->normalize($locale);

        return self::OVERRIDES[$full] ?? self::OVERRIDES[$language] ?? $language;
    }

    /**
     * Whether Microsoft can translate the pair.
     *
     * @param  string  $source_locale  Source locale.
     * @param  string  $target_locale  Target locale.
     */
    public function supports(string $source_locale, string $target_locale): bool
    {
        $source = $this->code($source_locale);
        $target = $this->code($target_locale);

        return $source !== null && $target !== null && $source !== $target;
    }

    /**
     * Lowercase "language_region" form of a locale.
     *
     * @param  string  $locale  WordPress locale.
     */
    private function normalize(string $locale): string
    {
        $locale = strtolower(trim($locale));

        return str_replace('-', '_', $locale);
    }

    /**
     * The bare language portion of a locale.
     *
     * @param  string  $locale  WordPress locale.
     */
    private function language(string $locale): string
    {
        $parts = explode('_', $this->normalize($locale));

        return $parts[0];
    }
}
