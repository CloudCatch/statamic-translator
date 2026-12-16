<?php

declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Support;

use CloudCatch\StatamicTranslator\Admin\SettingsPage;
use CloudCatch\StatamicTranslator\Dto\Language;

/**
 * Static catalog and validation helpers for locales.
 *
 * The MVP uses short locale codes (also used as URL prefixes). This helper keeps
 * locale parsing/validation pure so it can be unit tested without WordPress.
 */
final class Locales
{
    /**
     * Offerable locales as code => English label, ordered for a long dropdown.
     *
     * This is the union of what DeepL and Google Cloud Translation can handle, so
     * a language appears here when at least one of them covers it. Roughly a third
     * are served by only one of the two; {@see SettingsPage} is
     * where a site owner is told whether their connected services reach a language.
     *
     * A variant names its region; a base language never does. `en` is "English" and
     * `en-gb` is "English (United Kingdom)", so the two can sit beside each other
     * without either needing to know the other is enabled. Qualifying the base as
     * well would be the mistake: it puts a region on a code that does not mean one,
     * so an `en_CA` site reads "English (United States)". Script is the exception,
     * because Simplified and Traditional Chinese are not the same writing system and
     * neither is the plain case of the other.
     *
     * @var array<string, string>
     */
    private const CATALOG = [
        'af' => 'Afrikaans',
        'sq' => 'Albanian',
        'am' => 'Amharic',
        'ar' => 'Arabic',
        'an' => 'Aragonese',
        'hy' => 'Armenian',
        'as' => 'Assamese',
        'ay' => 'Aymara',
        'az' => 'Azerbaijani',
        'ba' => 'Bashkir',
        'eu' => 'Basque',
        'be' => 'Belarusian',
        'bn' => 'Bengali',
        'bs' => 'Bosnian',
        'br' => 'Breton',
        'bg' => 'Bulgarian',
        'my' => 'Burmese',
        'ca' => 'Catalan',
        'ceb' => 'Cebuano',
        'zh' => 'Chinese (Simplified)',
        'zh-hant' => 'Chinese (Traditional)',
        'co' => 'Corsican',
        'hr' => 'Croatian',
        'cs' => 'Czech',
        'da' => 'Danish',
        'nl' => 'Dutch',
        'en' => 'English',
        'en-gb' => 'English (United Kingdom)',
        'eo' => 'Esperanto',
        'et' => 'Estonian',
        'fil' => 'Filipino',
        'fi' => 'Finnish',
        'fr' => 'French',
        'fr-ca' => 'French (Canada)',
        'gl' => 'Galician',
        'ka' => 'Georgian',
        'de' => 'German',
        'de-ch' => 'German (Switzerland)',
        'el' => 'Greek',
        'gn' => 'Guarani',
        'gu' => 'Gujarati',
        'ht' => 'Haitian Creole',
        'ha' => 'Hausa',
        'haw' => 'Hawaiian',
        'he' => 'Hebrew',
        'hi' => 'Hindi',
        'hmn' => 'Hmong',
        'hu' => 'Hungarian',
        'is' => 'Icelandic',
        'ig' => 'Igbo',
        'id' => 'Indonesian',
        'ga' => 'Irish',
        'it' => 'Italian',
        'ja' => 'Japanese',
        'jv' => 'Javanese',
        'kn' => 'Kannada',
        'kk' => 'Kazakh',
        'km' => 'Khmer',
        'rw' => 'Kinyarwanda',
        'ko' => 'Korean',
        'ku' => 'Kurdish',
        'ky' => 'Kyrgyz',
        'lo' => 'Lao',
        'la' => 'Latin',
        'lv' => 'Latvian',
        'ln' => 'Lingala',
        'lt' => 'Lithuanian',
        'lb' => 'Luxembourgish',
        'mk' => 'Macedonian',
        'mg' => 'Malagasy',
        'ms' => 'Malay',
        'ml' => 'Malayalam',
        'mt' => 'Maltese',
        'mi' => 'Maori',
        'mr' => 'Marathi',
        'mn' => 'Mongolian',
        'ne' => 'Nepali',
        'nb' => 'Norwegian Bokmal',
        'nn' => 'Norwegian Nynorsk',
        'ny' => 'Nyanja',
        'oc' => 'Occitan',
        'or' => 'Odia',
        'om' => 'Oromo',
        'ps' => 'Pashto',
        'fa' => 'Persian',
        'pl' => 'Polish',
        'pt' => 'Portuguese',
        'pt-br' => 'Portuguese (Brazil)',
        'pa' => 'Punjabi',
        'qu' => 'Quechua',
        'ro' => 'Romanian',
        'ru' => 'Russian',
        'sm' => 'Samoan',
        'sa' => 'Sanskrit',
        'gd' => 'Scottish Gaelic',
        'sr' => 'Serbian',
        'sn' => 'Shona',
        'sd' => 'Sindhi',
        'si' => 'Sinhala',
        'sk' => 'Slovak',
        'sl' => 'Slovenian',
        'so' => 'Somali',
        'st' => 'Southern Sotho',
        'es' => 'Spanish',
        'es-419' => 'Spanish (Latin America)',
        'su' => 'Sundanese',
        'sw' => 'Swahili',
        'sv' => 'Swedish',
        'tl' => 'Tagalog',
        'tg' => 'Tajik',
        'ta' => 'Tamil',
        'tt' => 'Tatar',
        'te' => 'Telugu',
        'th' => 'Thai',
        'ts' => 'Tsonga',
        'tn' => 'Tswana',
        'tr' => 'Turkish',
        'tk' => 'Turkmen',
        'uk' => 'Ukrainian',
        'ur' => 'Urdu',
        'ug' => 'Uyghur',
        'uz' => 'Uzbek',
        'vi' => 'Vietnamese',
        'cy' => 'Welsh',
        'fy' => 'Western Frisian',
        'wo' => 'Wolof',
        'xh' => 'Xhosa',
        'yi' => 'Yiddish',
        'yo' => 'Yoruba',
        'zu' => 'Zulu',
    ];

    /**
     * The same locales as code => endonym: the language's name in itself.
     *
     * A switcher exists for the reader who cannot read the page they landed on, so
     * "Espanol" is of no use to them and "Espanol" is. It also makes the `lang`
     * attribute honest: `lang` declares the language of an element's own text, so
     * marking the English word "Spanish" as Spanish tells a screen reader to
     * pronounce it with Spanish phonetics. Only text taken from this table may
     * carry a `lang`.
     *
     * Regional entries keep the parenthetical in their own language, because a
     * reader distinguishing Brazil from Portugal is already reading Portuguese.
     *
     * @var array<string, string>
     */
    private const NATIVE = [
        'af' => 'Afrikaans',
        'sq' => 'Shqip',
        'am' => 'አማርኛ',
        'ar' => 'العربية',
        'an' => 'Aragonés',
        'hy' => 'Հայերեն',
        'as' => 'অসমীয়া',
        'ay' => 'Aymar aru',
        'az' => 'Azərbaycan',
        'ba' => 'Башҡортса',
        'eu' => 'Euskara',
        'be' => 'Беларуская',
        'bn' => 'বাংলা',
        'bs' => 'Bosanski',
        'br' => 'Brezhoneg',
        'bg' => 'Български',
        'my' => 'မြန်မာ',
        'ca' => 'Català',
        'ceb' => 'Cebuano',
        'zh' => '简体中文',
        'zh-hant' => '繁體中文',
        'co' => 'Corsu',
        'hr' => 'Hrvatski',
        'cs' => 'Čeština',
        'da' => 'Dansk',
        'nl' => 'Nederlands',
        'en' => 'English',
        'en-gb' => 'English (United Kingdom)',
        'eo' => 'Esperanto',
        'et' => 'Eesti',
        'fil' => 'Filipino',
        'fi' => 'Suomi',
        'fr' => 'Français',
        'fr-ca' => 'Français (Canada)',
        'gl' => 'Galego',
        'ka' => 'ქართული',
        'de' => 'Deutsch',
        'de-ch' => 'Deutsch (Schweiz)',
        'el' => 'Ελληνικά',
        'gn' => "Avañe'ẽ",
        'gu' => 'ગુજરાતી',
        'ht' => 'Kreyòl ayisyen',
        'ha' => 'Hausa',
        'haw' => 'ʻŌlelo Hawaiʻi',
        'he' => 'עברית',
        'hi' => 'हिन्दी',
        'hmn' => 'Hmoob',
        'hu' => 'Magyar',
        'is' => 'Íslenska',
        'ig' => 'Igbo',
        'id' => 'Bahasa Indonesia',
        'ga' => 'Gaeilge',
        'it' => 'Italiano',
        'ja' => '日本語',
        'jv' => 'Basa Jawa',
        'kn' => 'ಕನ್ನಡ',
        'kk' => 'Қазақ тілі',
        'km' => 'ខ្មែរ',
        'rw' => 'Ikinyarwanda',
        'ko' => '한국어',
        'ku' => 'Kurdî',
        'ky' => 'Кыргызча',
        'lo' => 'ລາວ',
        'la' => 'Latina',
        'lv' => 'Latviešu',
        'ln' => 'Lingála',
        'lt' => 'Lietuvių',
        'lb' => 'Lëtzebuergesch',
        'mk' => 'Македонски',
        'mg' => 'Malagasy',
        'ms' => 'Bahasa Melayu',
        'ml' => 'മലയാളം',
        'mt' => 'Malti',
        'mi' => 'Māori',
        'mr' => 'मराठी',
        'mn' => 'Монгол',
        'ne' => 'नेपाली',
        'nb' => 'Norsk bokmål',
        'nn' => 'Norsk nynorsk',
        'ny' => 'Chichewa',
        'oc' => 'Occitan',
        'or' => 'ଓଡ଼ିଆ',
        'om' => 'Afaan Oromoo',
        'ps' => 'پښتو',
        'fa' => 'فارسی',
        'pl' => 'Polski',
        'pt' => 'Português',
        'pt-br' => 'Português (Brasil)',
        'pa' => 'ਪੰਜਾਬੀ',
        'qu' => 'Runa Simi',
        'ro' => 'Română',
        'ru' => 'Русский',
        'sm' => 'Gagana Samoa',
        'sa' => 'संस्कृतम्',
        'gd' => 'Gàidhlig',
        'sr' => 'Српски',
        'sn' => 'ChiShona',
        'sd' => 'سنڌي',
        'si' => 'සිංහල',
        'sk' => 'Slovenčina',
        'sl' => 'Slovenščina',
        'so' => 'Soomaali',
        'st' => 'Sesotho',
        'es' => 'Español',
        'es-419' => 'Español (Latinoamérica)',
        'su' => 'Basa Sunda',
        'sw' => 'Kiswahili',
        'sv' => 'Svenska',
        'tl' => 'Tagalog',
        'tg' => 'Тоҷикӣ',
        'ta' => 'தமிழ்',
        'tt' => 'Татарча',
        'te' => 'తెలుగు',
        'th' => 'ไทย',
        'ts' => 'Xitsonga',
        'tn' => 'Setswana',
        'tr' => 'Türkçe',
        'tk' => 'Türkmençe',
        'uk' => 'Українська',
        'ur' => 'اردو',
        'ug' => 'ئۇيغۇرچە',
        'uz' => 'Oʻzbekcha',
        'vi' => 'Tiếng Việt',
        'cy' => 'Cymraeg',
        'fy' => 'Frysk',
        'wo' => 'Wolof',
        'xh' => 'IsiXhosa',
        'yi' => 'ייִדיש',
        'yo' => 'Yorùbá',
        'zu' => 'IsiZulu',
    ];

    /**
     * Ways a language may be named in a switcher.
     *
     * @var string[]
     */
    public const LABEL_STYLES = ['native', 'english', 'both', 'code'];

    /**
     * The full locale catalog.
     *
     * @return array<string, string>
     */
    public static function catalog(): array
    {
        return self::CATALOG;
    }

    /**
     * Region codes that must not be allowed to fall back to their bare language.
     *
     * Dropping the region is usually harmless, because the bare language is what a
     * provider would have returned anyway. These are the cases where it is not:
     * `zh_TW` reduced to `zh` would serve Simplified Chinese to Taiwan, and `es_MX`
     * reduced to `es` would serve Castilian to Mexico. A region absent here is one
     * the catalog is content to lose.
     *
     * @var array<string, string>
     */
    private const ALIASES = [
        'zh-hk' => 'zh-hant',
        'zh-mo' => 'zh-hant',
        'zh-tw' => 'zh-hant',
        'es-ar' => 'es-419',
        'es-bo' => 'es-419',
        'es-cl' => 'es-419',
        'es-co' => 'es-419',
        'es-cr' => 'es-419',
        'es-do' => 'es-419',
        'es-ec' => 'es-419',
        'es-gt' => 'es-419',
        'es-hn' => 'es-419',
        'es-mx' => 'es-419',
        'es-ni' => 'es-419',
        'es-pa' => 'es-419',
        'es-pe' => 'es-419',
        'es-pr' => 'es-419',
        'es-py' => 'es-419',
        'es-sv' => 'es-419',
        'es-uy' => 'es-419',
        'es-ve' => 'es-419',
        'en-au' => 'en-gb',
        'en-nz' => 'en-gb',
    ];

    /**
     * Languages in the catalog that are written right to left.
     *
     * Kurdish (`ku`) is omitted: the catalog label is Latin Kurdî, not Sorani.
     *
     * @var string[]
     */
    private const RTL = ['ar', 'fa', 'he', 'ps', 'sd', 'ug', 'ur', 'yi'];

    /**
     * Gettext Plural-Forms header when it is not `nplurals=2; plural=n != 1`.
     *
     * WordPress / GlotPress locale data. A variant inherits its language unless
     * it has its own row (`pt-br` is `n > 1`; European `pt` is not).
     *
     * @var array<string, string>
     */
    private const PLURAL_FORMS = [
        'ar' => 'nplurals=6; plural=(n == 0) ? 0 : ((n == 1) ? 1 : ((n == 2) ? 2 : ((n % 100 >= 3 && n % 100 <= 10) ? 3 : ((n % 100 >= 11 && n % 100 <= 99) ? 4 : 5))));',
        'ay' => 'nplurals=1; plural=0;',
        'be' => 'nplurals=3; plural=(n % 10 == 1 && n % 100 != 11) ? 0 : ((n % 10 >= 2 && n % 10 <= 4 && (n % 100 < 12 || n % 100 > 14)) ? 1 : 2);',
        'br' => 'nplurals=2; plural=n > 1;',
        'bs' => 'nplurals=3; plural=(n % 10 == 1 && n % 100 != 11) ? 0 : ((n % 10 >= 2 && n % 10 <= 4 && (n % 100 < 12 || n % 100 > 14)) ? 1 : 2);',
        'cs' => 'nplurals=3; plural=(n == 1) ? 0 : ((n >= 2 && n <= 4) ? 1 : 2);',
        'cy' => 'nplurals=4; plural=(n==1) ? 0 : (n==2) ? 1 : (n != 8 && n != 11) ? 2 : 3;',
        'fa' => 'nplurals=2; plural=n > 1;',
        'fr' => 'nplurals=2; plural=n > 1;',
        'ga' => 'nplurals=5; plural=(n == 1) ? 0 : ((n == 2) ? 1 : ((n >= 3 && n <= 6) ? 2 : ((n >= 7 && n <= 10) ? 3 : 4)));',
        'gd' => 'nplurals=4; plural=(n == 1 || n == 11) ? 0 : ((n == 2 || n == 12) ? 1 : ((n >= 3 && n <= 10 || n >= 13 && n <= 19) ? 2 : 3));',
        'hr' => 'nplurals=3; plural=(n % 10 == 1 && n % 100 != 11) ? 0 : ((n % 10 >= 2 && n % 10 <= 4 && (n % 100 < 12 || n % 100 > 14)) ? 1 : 2);',
        'id' => 'nplurals=2; plural=n > 1;',
        'ig' => 'nplurals=1; plural=0;',
        'is' => 'nplurals=2; plural=n % 10 != 1 || n % 100 == 11;',
        'ja' => 'nplurals=1; plural=0;',
        'ka' => 'nplurals=1; plural=0;',
        'km' => 'nplurals=1; plural=0;',
        'ko' => 'nplurals=1; plural=0;',
        'ln' => 'nplurals=2; plural=n > 1;',
        'lo' => 'nplurals=1; plural=0;',
        'lt' => 'nplurals=3; plural=(n % 10 == 1 && (n % 100 < 11 || n % 100 > 19)) ? 0 : ((n % 10 >= 2 && n % 10 <= 9 && (n % 100 < 11 || n % 100 > 19)) ? 1 : 2);',
        'lv' => 'nplurals=3; plural=(n % 10 == 0 || n % 100 >= 11 && n % 100 <= 19) ? 0 : ((n % 10 == 1 && n % 100 != 11) ? 1 : 2);',
        'mi' => 'nplurals=2; plural=n > 1;',
        'mk' => 'nplurals=2; plural=n % 10 != 1 || n % 100 == 11;',
        'ms' => 'nplurals=1; plural=0;',
        'mt' => 'nplurals=4; plural=(n == 1) ? 0 : ((n == 0 || n % 100 >= 2 && n % 100 <= 10) ? 1 : ((n % 100 >= 11 && n % 100 <= 19) ? 2 : 3));',
        'oc' => 'nplurals=2; plural=n > 1;',
        'om' => 'nplurals=2; plural=n > 1;',
        'pa' => 'nplurals=2; plural=n > 1;',
        'pl' => 'nplurals=3; plural=(n == 1) ? 0 : ((n % 10 >= 2 && n % 10 <= 4 && (n % 100 < 12 || n % 100 > 14)) ? 1 : 2);',
        'pt-br' => 'nplurals=2; plural=n > 1;',
        'ro' => 'nplurals=3; plural=(n == 1) ? 0 : ((n == 0 || n % 100 >= 2 && n % 100 <= 19) ? 1 : 2);',
        'ru' => 'nplurals=3; plural=(n % 10 == 1 && n % 100 != 11) ? 0 : ((n % 10 >= 2 && n % 10 <= 4 && (n % 100 < 12 || n % 100 > 14)) ? 1 : 2);',
        'sk' => 'nplurals=3; plural=(n == 1) ? 0 : ((n >= 2 && n <= 4) ? 1 : 2);',
        'sl' => 'nplurals=4; plural=(n % 100 == 1) ? 0 : ((n % 100 == 2) ? 1 : ((n % 100 == 3 || n % 100 == 4) ? 2 : 3));',
        'sr' => 'nplurals=3; plural=(n % 10 == 1 && n % 100 != 11) ? 0 : ((n % 10 >= 2 && n % 10 <= 4 && (n % 100 < 12 || n % 100 > 14)) ? 1 : 2);',
        'su' => 'nplurals=1; plural=0;',
        'th' => 'nplurals=1; plural=0;',
        'tk' => 'nplurals=2; plural=n > 1;',
        'tr' => 'nplurals=2; plural=n > 1;',
        'tt' => 'nplurals=1; plural=0;',
        'uk' => 'nplurals=3; plural=(n % 10 == 1 && n % 100 != 11) ? 0 : ((n % 10 >= 2 && n % 10 <= 4 && (n % 100 < 12 || n % 100 > 14)) ? 1 : 2);',
        'uz' => 'nplurals=1; plural=0;',
        'vi' => 'nplurals=1; plural=0;',
        'zh' => 'nplurals=1; plural=0;',
        'zh-hant' => 'nplurals=1; plural=0;',
    ];

    /**
     * Whether a locale code is well-formed and usable as a URL prefix.
     *
     * The optional second subtag covers a region (`br`), a script (`hant`) and the
     * UN area codes that stand in for a region spanning countries (`419`).
     *
     * @param  string  $locale  Locale code.
     */
    public static function isValidFormat(string $locale): bool
    {
        return preg_match('/^[a-z]{2,3}(-[a-z0-9]{2,4})?$/i', $locale) === 1;
    }

    /**
     * Whether a locale is present in the catalog.
     *
     * @param  string  $locale  Locale code.
     */
    public static function isKnown(string $locale): bool
    {
        return isset(self::CATALOG[self::normalize($locale)]);
    }

    /**
     * Reduce a locale to the most specific form the catalog actually offers.
     *
     * A region survives only when keeping it changes what a visitor reads:
     * `pt_BR` stays `pt-br` because DeepL writes different Portuguese for it, while
     * `es_ES` becomes `es` because no provider distinguishes Castilian from the
     * bare language. The result is both the identity a translation is stored under
     * and the segment it is served from, so a variant nobody can produce would only
     * split a site's translation memory in two and bill it twice.
     *
     * @param  string  $locale  Locale code, in either WordPress or BCP-47 spelling.
     */
    public static function normalize(string $locale): string
    {
        $locale = str_replace('_', '-', strtolower(trim($locale)));
        $parts = explode('-', $locale);
        $base = $parts[0];

        if (! isset($parts[1])) {
            return $base;
        }

        $specific = $base.'-'.$parts[1];
        $specific = self::ALIASES[$specific] ?? $specific;

        return isset(self::CATALOG[$specific]) ? $specific : $base;
    }

    /**
     * The BCP-47 spelling of a locale, for the attributes that are read by machines.
     *
     * Stored codes are lowercase because they are URL segments, but `hreflang` and
     * `lang` conventionally case their subtags: a region shouts, a script is
     * capitalised, and a numeric area is left alone.
     *
     * @param  string  $locale  Locale code.
     */
    public static function bcp47(string $locale): string
    {
        $code = self::normalize($locale);
        $parts = explode('-', $code);

        if (! isset($parts[1])) {
            return $code;
        }

        if (! ctype_alpha($parts[1])) {
            return $code;
        }

        $subtag = strlen($parts[1]) === 2 ? strtoupper($parts[1]) : ucfirst($parts[1]);

        return $parts[0].'-'.$subtag;
    }

    /**
     * The bare language of a locale, with any region or script dropped.
     *
     * @param  string  $locale  Locale code.
     */
    public static function languageOf(string $locale): string
    {
        return explode('-', self::normalize($locale))[0];
    }

    /**
     * Whether a locale is written right to left.
     *
     * Uses the language subtag, so `ar-sa` matches Arabic.
     *
     * @param  string  $locale  Locale code.
     */
    public static function isRtl(string $locale): bool
    {
        return in_array(self::languageOf($locale), self::RTL, true);
    }

    /**
     * `rtl` or `ltr` for a locale.
     *
     * @param  string  $locale  Locale code.
     */
    public static function direction(string $locale): string
    {
        return self::isRtl($locale) ? 'rtl' : 'ltr';
    }

    /**
     * Gettext `Plural-Forms` header Tannin and Jed consume for a locale.
     *
     * @param  string  $locale  Locale code.
     */
    public static function pluralForms(string $locale): string
    {
        $code = self::normalize($locale);

        if (isset(self::PLURAL_FORMS[$code])) {
            return self::PLURAL_FORMS[$code];
        }

        $base = self::languageOf($code);

        return self::PLURAL_FORMS[$base] ?? 'nplurals=2; plural=n != 1;';
    }

    /**
     * How many plural forms a locale's catalog must emit.
     *
     * @param  string  $locale  Locale code.
     */
    public static function pluralCount(string $locale): int
    {
        if (preg_match('/nplurals\s*=\s*(\d+)/', self::pluralForms($locale), $found)) {
            return max(1, (int) $found[1]);
        }

        return 2;
    }

    /**
     * Human label for a locale, falling back to the code itself.
     *
     * @param  string  $locale  Locale code.
     */
    public static function label(string $locale): string
    {
        $code = self::normalize($locale);

        return self::CATALOG[$code] ?? strtoupper($code);
    }

    /**
     * The language's name in itself, falling back to the English one.
     *
     * A locale outside the catalog has no endonym to offer, and the English label
     * has already degraded to the uppercased code by then, so the fallback carries
     * no claim about language either way.
     *
     * @param  string  $locale  Locale code.
     */
    public static function native(string $locale): string
    {
        $code = self::normalize($locale);

        return self::NATIVE[$code] ?? self::label($code);
    }

    /**
     * How one language should be named, and whether that name may carry a `lang`.
     *
     * This is the single place that decides both, because the two answers are the
     * same answer: `lang` is only truthful over text drawn from {@see self::NATIVE},
     * so any style that names a language in English or by its code must go without
     * it. `suffix` is the English name trailing the endonym in the "both" style,
     * kept separate so a caller can scope the `lang` to the endonym alone.
     *
     * @param  string  $locale  Locale code.
     * @param  string  $style  One of {@see self::LABEL_STYLES}.
     * @return array{text:string, lang:?string, suffix:?string}
     */
    public static function display(string $locale, string $style = 'native'): array
    {
        $code = self::normalize($locale);
        $style = in_array($style, self::LABEL_STYLES, true) ? $style : 'native';
        $native = self::native($code);
        $tag = self::bcp47($code);

        // The fallback for an unknown locale is the uppercased code, which is not
        // the language written in itself however it was reached.
        $is_endonym = isset(self::NATIVE[$code]);

        switch ($style) {
            case 'english':
                $display = [
                    'text' => self::label($code),
                    'lang' => null,
                    'suffix' => null,
                ];
                break;
            case 'code':
                $display = [
                    'text' => strtoupper($tag),
                    'lang' => null,
                    'suffix' => null,
                ];
                break;
            case 'both':
                $english = self::label($code);
                $display = [
                    'text' => $native,
                    'lang' => $is_endonym ? $tag : null,
                    'suffix' => $english === $native ? null : $english,
                ];
                break;
            default:
                $display = [
                    'text' => $native,
                    'lang' => $is_endonym ? $tag : null,
                    'suffix' => null,
                ];
        }

        /**
         * Filter how a language is named in a switcher.
         *
         * Returning text that is not written in the language it names must also
         * return a null `lang`, or assistive technology will mispronounce it.
         *
         * @param  array{text:string, lang:?string, suffix:?string}  $display  Name, language of that name, English suffix.
         * @param  string  $locale  Locale code.
         * @param  string  $style  Requested label style.
         */
        return (array) Hooks::filter('translator_switcher_label', $display, $code, $style);
    }

    /**
     * Default territory per language, for the places that insist on a full locale.
     *
     * Open Graph wants `es_ES` rather than `es`. A language has no one right
     * territory, so these are the most widely used ones and a filter overrides them.
     *
     * Languages with no home country (Esperanto, Latin, Yiddish) are absent on
     * purpose and fall back to a doubled code, which no consumer reads anyway.
     *
     * @var array<string, string>
     */
    private const TERRITORIES = [
        'af' => 'ZA',
        'am' => 'ET',
        'an' => 'ES',
        'ar' => 'AR',
        'as' => 'IN',
        'ay' => 'BO',
        'az' => 'AZ',
        'ba' => 'RU',
        'be' => 'BY',
        'bg' => 'BG',
        'bn' => 'BD',
        'br' => 'FR',
        'bs' => 'BA',
        'ca' => 'ES',
        'ceb' => 'PH',
        'co' => 'FR',
        'cs' => 'CZ',
        'cy' => 'GB',
        'da' => 'DK',
        'de' => 'DE',
        'el' => 'GR',
        'en' => 'US',
        'es' => 'ES',
        'et' => 'EE',
        'eu' => 'ES',
        'fa' => 'IR',
        'fi' => 'FI',
        'fil' => 'PH',
        'fr' => 'FR',
        'fy' => 'NL',
        'ga' => 'IE',
        'gd' => 'GB',
        'gl' => 'ES',
        'gn' => 'PY',
        'gu' => 'IN',
        'ha' => 'NG',
        'haw' => 'US',
        'he' => 'IL',
        'hi' => 'IN',
        'hmn' => 'CN',
        'hr' => 'HR',
        'ht' => 'HT',
        'hu' => 'HU',
        'hy' => 'AM',
        'id' => 'ID',
        'ig' => 'NG',
        'is' => 'IS',
        'it' => 'IT',
        'ja' => 'JP',
        'jv' => 'ID',
        'ka' => 'GE',
        'kk' => 'KZ',
        'km' => 'KH',
        'kn' => 'IN',
        'ko' => 'KR',
        'ku' => 'TR',
        'ky' => 'KG',
        'lb' => 'LU',
        'ln' => 'CD',
        'lo' => 'LA',
        'lt' => 'LT',
        'lv' => 'LV',
        'mg' => 'MG',
        'mi' => 'NZ',
        'mk' => 'MK',
        'ml' => 'IN',
        'mn' => 'MN',
        'mr' => 'IN',
        'ms' => 'MY',
        'mt' => 'MT',
        'my' => 'MM',
        'nb' => 'NO',
        'ne' => 'NP',
        'nl' => 'NL',
        'nn' => 'NO',
        'ny' => 'MW',
        'oc' => 'FR',
        'om' => 'ET',
        'or' => 'IN',
        'pa' => 'IN',
        'pl' => 'PL',
        'ps' => 'AF',
        'pt' => 'PT',
        'qu' => 'PE',
        'ro' => 'RO',
        'ru' => 'RU',
        'rw' => 'RW',
        'sa' => 'IN',
        'sd' => 'PK',
        'si' => 'LK',
        'sk' => 'SK',
        'sl' => 'SI',
        'sm' => 'WS',
        'sn' => 'ZW',
        'so' => 'SO',
        'sq' => 'AL',
        'sr' => 'RS',
        'st' => 'ZA',
        'su' => 'ID',
        'sv' => 'SE',
        'sw' => 'TZ',
        'ta' => 'IN',
        'te' => 'IN',
        'tg' => 'TJ',
        'th' => 'TH',
        'tk' => 'TM',
        'tl' => 'PH',
        'tn' => 'ZA',
        'tr' => 'TR',
        'ts' => 'ZA',
        'tt' => 'RU',
        'ug' => 'CN',
        'uk' => 'UA',
        'ur' => 'PK',
        'uz' => 'UZ',
        'vi' => 'VN',
        'wo' => 'SN',
        'xh' => 'ZA',
        'yo' => 'NG',
        'zh' => 'CN',
        'zu' => 'ZA',
    ];

    /**
     * The `language_TERRITORY` form Open Graph expects.
     *
     * @param  string  $locale  Locale code.
     */
    public static function openGraph(string $locale): string
    {
        $code = self::normalize($locale);
        $language = self::languageOf($code);
        $parts = explode('-', $code);

        // Open Graph wants a country, not a script or a continent, so `pt-br` can
        // answer for itself while `zh-hant` and `es-419` fall back to the default
        // territory for their language.
        $territory = isset($parts[1]) && strlen($parts[1]) === 2 && ctype_alpha($parts[1])
            ? strtoupper($parts[1])
            : (self::TERRITORIES[$language] ?? strtoupper($language));

        /**
         * Filter the og:locale value used for a language.
         *
         * @param  string  $og_locale  Value in language_TERRITORY form.
         * @param  string  $locale  Locale code.
         */
        return (string) Hooks::filter('translator_og_locale', $language.'_'.$territory, $code);
    }

    /**
     * Build a {@see Language} DTO for a locale.
     *
     * @param  string  $locale  Locale code.
     */
    public static function language(string $locale): Language
    {
        $code = self::normalize($locale);

        return new Language($code, self::label($code), self::bcp47($code));
    }
}
