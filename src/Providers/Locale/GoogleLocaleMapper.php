<?php

declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Providers\Locale;

/**
 * Maps WordPress locales to Google Cloud Translation (v2) language codes.
 *
 * Google uses lowercase ISO-639-1 codes with a handful of legacy spellings and
 * two script-specific Chinese variants.
 */
final class GoogleLocaleMapper
{
    /**
     * Locale (or language) => Google code, for cases that are not a plain
     * lowercase language code.
     *
     * @var array<string, string>
     */
    private const OVERRIDES = [
        'he' => 'iw',
        'jv' => 'jw',
        'nb' => 'no',
        'nn' => 'no',
        'fil' => 'tl',
        'zh' => 'zh-CN',
        'zh_cn' => 'zh-CN',
        'zh_hans' => 'zh-CN',
        'zh_sg' => 'zh-CN',
        'zh_hk' => 'zh-TW',
        'zh_tw' => 'zh-TW',
        'zh_hant' => 'zh-TW',
    ];

    /**
     * Languages supported by Google Cloud Translation Basic.
     *
     * @var string[]
     */
    private const SUPPORTED = [
        'af',
        'am',
        'ar',
        'az',
        'be',
        'bg',
        'bn',
        'bs',
        'ca',
        'ceb',
        'co',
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
        'fil',
        'fr',
        'fy',
        'ga',
        'gd',
        'gl',
        'gu',
        'ha',
        'haw',
        'he',
        'hi',
        'hmn',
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
        'km',
        'kn',
        'ko',
        'ku',
        'ky',
        'la',
        'lb',
        'lo',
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
        'nn',
        'ny',
        'or',
        'pa',
        'pl',
        'ps',
        'pt',
        'ro',
        'ru',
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
        'su',
        'sv',
        'sw',
        'ta',
        'te',
        'tg',
        'th',
        'tk',
        'tr',
        'tt',
        'ug',
        'uk',
        'ur',
        'uz',
        'vi',
        'xh',
        'yi',
        'yo',
        'zh',
        'zu',
    ];

    /**
     * The Google code for a locale, or null when unsupported.
     *
     * @param  string  $locale  WordPress locale.
     */
    public function code(string $locale): ?string
    {
        $language = $this->language($locale);

        if ($language === '' || ! in_array($language, self::SUPPORTED, true)) {
            return null;
        }

        $full = $this->normalize($locale);

        return self::OVERRIDES[$full] ?? self::OVERRIDES[$language] ?? $language;
    }

    /**
     * Whether Google can translate the pair.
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
