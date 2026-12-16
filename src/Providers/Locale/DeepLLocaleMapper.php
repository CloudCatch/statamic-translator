<?php

declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Providers\Locale;

/**
 * Maps WordPress locales to DeepL language codes.
 *
 * DeepL distinguishes source languages (always the bare language, e.g. "EN")
 * from target languages, several of which are regional ("EN-US", "PT-BR"). All
 * mapping logic lives here so the translation engine never deals in provider
 * specific codes.
 */
final class DeepLLocaleMapper
{
    /**
     * Languages DeepL accepts as a translation source.
     *
     * A snapshot of `GET /v2/languages?type=source`, last taken 2026-09-08. DeepL
     * went from about 30 languages to over 100 in one release, so treat this as
     * perishable: re-run that endpoint before assuming a language is missing.
     *
     * @var string[]
     */
    private const SOURCE = [
        'af',
        'an',
        'ar',
        'as',
        'ay',
        'az',
        'ba',
        'be',
        'bg',
        'bn',
        'br',
        'bs',
        'ca',
        'cs',
        'cy',
        'da',
        'de',
        'el',
        'en',
        'eo',
        'es',
        'et',
        'eu',
        'fa',
        'fi',
        'fr',
        'ga',
        'gl',
        'gn',
        'gu',
        'ha',
        'he',
        'hi',
        'hr',
        'ht',
        'hu',
        'hy',
        'id',
        'ig',
        'is',
        'it',
        'ja',
        'jv',
        'ka',
        'kk',
        'ko',
        'ky',
        'la',
        'lb',
        'ln',
        'lt',
        'lv',
        'mg',
        'mi',
        'mk',
        'ml',
        'mn',
        'mr',
        'ms',
        'mt',
        'my',
        'nb',
        'ne',
        'nl',
        'oc',
        'om',
        'pa',
        'pl',
        'ps',
        'pt',
        'qu',
        'ro',
        'ru',
        'sa',
        'sk',
        'sl',
        'sq',
        'sr',
        'st',
        'su',
        'sv',
        'sw',
        'ta',
        'te',
        'tg',
        'th',
        'tk',
        'tl',
        'tn',
        'tr',
        'ts',
        'tt',
        'uk',
        'ur',
        'uz',
        'vi',
        'wo',
        'xh',
        'yi',
        'zh',
        'zu',
    ];

    /**
     * Regional target codes, keyed by "language" or "language_region".
     *
     * Only regions DeepL actually distinguishes appear here; anything else falls
     * through to the bare language, which DeepL still accepts. Spanish is the one
     * to watch: ES is Castilian, and every Latin American locale wants ES-419.
     *
     * @var array<string, string>
     */
    private const TARGET_OVERRIDES = [
        'de_ch' => 'DE-CH',
        'en' => 'EN-US',
        'en_gb' => 'EN-GB',
        'en_au' => 'EN-GB',
        'en_ca' => 'EN-US',
        'en_us' => 'EN-US',
        'es_419' => 'ES-419',
        'es_ar' => 'ES-419',
        'es_cl' => 'ES-419',
        'es_co' => 'ES-419',
        'es_cr' => 'ES-419',
        'es_do' => 'ES-419',
        'es_ec' => 'ES-419',
        'es_gt' => 'ES-419',
        'es_hn' => 'ES-419',
        'es_mx' => 'ES-419',
        'es_pe' => 'ES-419',
        'es_pr' => 'ES-419',
        'es_uy' => 'ES-419',
        'es_ve' => 'ES-419',
        'fr_ca' => 'FR-CA',
        'pt' => 'PT-PT',
        'pt_br' => 'PT-BR',
        'pt_pt' => 'PT-PT',
        'zh' => 'ZH-HANS',
        'zh_cn' => 'ZH-HANS',
        'zh_hans' => 'ZH-HANS',
        'zh_hant' => 'ZH-HANT',
        'zh_hk' => 'ZH-HANT',
        'zh_tw' => 'ZH-HANT',
    ];

    /**
     * Target languages DeepL can be asked to make more or less formal.
     *
     * These are the languages whose grammar has a register to choose -- du or
     * Sie, tu or vous -- so the choice changes the words. Elsewhere DeepL
     * refuses the parameter outright unless asked to merely prefer a register,
     * which is how it is always asked.
     *
     * @var string[]
     */
    private const FORMALITY = ['de', 'fr', 'it', 'es', 'nl', 'pl', 'pt', 'ja', 'ru'];

    /**
     * Whether DeepL distinguishes a formal and an informal register for a locale.
     *
     * @param  string  $locale  WordPress locale.
     */
    public function supportsFormality(string $locale): bool
    {
        return in_array($this->language($locale), self::FORMALITY, true);
    }

    /**
     * The DeepL source code for a locale, or null when unsupported.
     *
     * @param  string  $locale  WordPress locale.
     */
    public function source(string $locale): ?string
    {
        $language = $this->language($locale);

        if ($language === '' || ! in_array($language, self::SOURCE, true)) {
            return null;
        }

        return strtoupper($language);
    }

    /**
     * The DeepL target code for a locale, or null when unsupported.
     *
     * @param  string  $locale  WordPress locale.
     */
    public function target(string $locale): ?string
    {
        $language = $this->language($locale);

        if ($language === '' || ! in_array($language, self::SOURCE, true)) {
            return null;
        }

        $full = $this->normalize($locale);

        return self::TARGET_OVERRIDES[$full] ?? self::TARGET_OVERRIDES[$language] ?? strtoupper($language);
    }

    /**
     * Whether DeepL can translate the pair.
     *
     * @param  string  $source_locale  Source locale.
     * @param  string  $target_locale  Target locale.
     */
    public function supports(string $source_locale, string $target_locale): bool
    {
        $source = $this->source($source_locale);
        $target = $this->target($target_locale);

        return $source !== null && $target !== null && $this->language($source_locale) !== $this->language($target_locale);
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
