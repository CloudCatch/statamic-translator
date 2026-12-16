<?php

declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Tests\Unit;

use CloudCatch\StatamicTranslator\Providers\Locale\DeepLLocaleMapper;
use CloudCatch\StatamicTranslator\Providers\Locale\GoogleLocaleMapper;
use CloudCatch\StatamicTranslator\Support\Locales;
use PHPUnit\Framework\TestCase;

/**
 * @covers \CloudCatch\StatamicTranslator\Support\Locales
 */
final class LocalesTest extends TestCase
{
    public function test_normalize_drops_a_region_no_provider_acts_on(): void
    {
        $this->assertSame('es', Locales::normalize('es_ES'));
        $this->assertSame('es', Locales::normalize('ES-es'));
        $this->assertSame('de', Locales::normalize('de_AT'));
    }

    public function test_normalize_keeps_a_region_that_changes_the_translation(): void
    {
        $this->assertSame('pt-br', Locales::normalize('pt_BR'));
        $this->assertSame('pt', Locales::normalize('pt_PT'));
        $this->assertSame('fr-ca', Locales::normalize('fr_CA'));
        $this->assertSame('de-ch', Locales::normalize('de_CH'));
        $this->assertSame('en-gb', Locales::normalize('en_GB'));
    }

    public function test_normalize_resolves_aliases_onto_the_variant_they_mean(): void
    {
        // Falling back to the bare language would be actively wrong for these.
        $this->assertSame('zh-hant', Locales::normalize('zh_TW'));
        $this->assertSame('zh-hant', Locales::normalize('zh_HK'));
        $this->assertSame('zh', Locales::normalize('zh_CN'));
        $this->assertSame('es-419', Locales::normalize('es_MX'));
        $this->assertSame('es-419', Locales::normalize('es_AR'));
        $this->assertSame('en-gb', Locales::normalize('en_AU'));
    }

    public function test_rtl_languages_in_the_catalog_are_rtl(): void
    {
        foreach (['ar', 'he', 'fa', 'ur', 'ug', 'yi', 'ps', 'sd', 'ar-sa'] as $locale) {
            $this->assertTrue(Locales::isRtl($locale), "$locale should be RTL.");
            $this->assertSame('rtl', Locales::direction($locale));
        }
    }

    public function test_plural_forms_follow_the_target_locale(): void
    {
        $this->assertSame('nplurals=2; plural=n != 1;', Locales::pluralForms('es'));
        $this->assertSame(2, Locales::pluralCount('es'));
        $this->assertSame(2, Locales::pluralCount('en-gb'));

        $this->assertSame(6, Locales::pluralCount('ar'));
        $this->assertStringContainsString('nplurals=6', Locales::pluralForms('ar'));

        $this->assertSame(3, Locales::pluralCount('ru'));
        $this->assertSame(3, Locales::pluralCount('pl'));
        $this->assertSame(1, Locales::pluralCount('ja'));
        $this->assertSame(1, Locales::pluralCount('zh-hant'));
        $this->assertSame('nplurals=2; plural=n > 1;', Locales::pluralForms('fr'));
        $this->assertSame('nplurals=2; plural=n > 1;', Locales::pluralForms('fr-ca'));
        $this->assertSame('nplurals=2; plural=n > 1;', Locales::pluralForms('pt-br'));
        $this->assertSame('nplurals=2; plural=n != 1;', Locales::pluralForms('pt'));
    }

    public function test_every_catalog_locale_has_a_well_formed_plural_forms_header(): void
    {
        foreach (array_keys(Locales::catalog()) as $code) {
            $header = Locales::pluralForms((string) $code);
            $this->assertMatchesRegularExpression('/^nplurals=\d+; plural=.+;$/', $header, $code);
            $this->assertSame(1, preg_match('/nplurals=(\d+)/', $header, $found));
            $this->assertSame((int) $found[1], Locales::pluralCount((string) $code), $code);
        }
    }

    public function test_ltr_languages_are_not_rtl(): void
    {
        foreach (['es', 'en', 'ku'] as $locale) {
            $this->assertFalse(Locales::isRtl($locale), "$locale should be LTR.");
            $this->assertSame('ltr', Locales::direction($locale));
        }
    }

    public function test_bcp47_cases_the_subtag_the_way_machines_expect(): void
    {
        $this->assertSame('es', Locales::bcp47('es'));
        $this->assertSame('pt-BR', Locales::bcp47('pt-br'));
        $this->assertSame('zh-Hant', Locales::bcp47('zh-hant'));
        $this->assertSame('es-419', Locales::bcp47('es-419'));
    }

    public function test_is_valid_format(): void
    {
        $this->assertTrue(Locales::isValidFormat('es'));
        $this->assertTrue(Locales::isValidFormat('pt-BR'));
        $this->assertTrue(Locales::isValidFormat('zh-hant'));
        $this->assertTrue(Locales::isValidFormat('es-419'));
        $this->assertFalse(Locales::isValidFormat('1'));
        $this->assertFalse(Locales::isValidFormat('toolonglocale'));
        $this->assertFalse(Locales::isValidFormat(''));
    }

    public function test_is_known(): void
    {
        $this->assertTrue(Locales::isKnown('es'));
        $this->assertTrue(Locales::isKnown('es_ES'));
        $this->assertFalse(Locales::isKnown('xx'));
    }

    public function test_label_falls_back_to_uppercase_code(): void
    {
        $this->assertSame('Spanish', Locales::label('es'));
        $this->assertSame('ZZ', Locales::label('zz'));
    }

    public function test_a_language_can_name_itself(): void
    {
        $this->assertSame('Español', Locales::native('es'));
        $this->assertSame('日本語', Locales::native('ja'));
        $this->assertSame('Português (Brasil)', Locales::native('pt_BR'));
    }

    public function test_a_language_outside_the_catalog_borrows_its_english_fallback(): void
    {
        $this->assertSame('ZZ', Locales::native('zz'));
    }

    public function test_every_offered_language_has_a_name_in_itself(): void
    {
        // A switcher is read by someone who cannot read the page they are on. A
        // language listed only in English is one they cannot find their way out of.
        $native = (new \ReflectionClass(Locales::class))->getConstant('NATIVE');

        $this->assertSame(
            array_keys(Locales::catalog()),
            array_keys($native),
            'Every catalog entry needs an endonym, in the same order.'
        );

        foreach ($native as $code => $name) {
            $this->assertNotSame('', trim((string) $name), "$code has no endonym.");
        }
    }

    public function test_a_base_language_does_not_name_a_region(): void
    {
        // `en` is every English a region code did not claim, so calling it "English
        // (United States)" is wrong for an en_CA or en_IE site, and reads as noise
        // on the switcher of the very many sites offering one English.
        foreach (Locales::catalog() as $code => $label) {
            if (str_contains($code, '-') || $code === 'zh') {
                continue;
            }

            $this->assertStringNotContainsString('(', $label, "$code names a region it does not mean.");
        }

        // Chinese is the exception, naming a script rather than a region: Simplified
        // is not the plain case of Traditional.
        $this->assertSame('Chinese (Simplified)', Locales::label('zh'));
    }

    public function test_a_variant_is_never_named_the_same_as_its_base(): void
    {
        // What qualifying the base was for. Leaving it plain is only safe while every
        // variant still says which one it is, in both the English name and its own.
        foreach (array_keys(Locales::catalog()) as $code) {
            if (! str_contains((string) $code, '-')) {
                continue;
            }

            $base = Locales::languageOf((string) $code);

            if (! Locales::isKnown($base)) {
                continue;
            }

            $this->assertNotSame(Locales::label($base), Locales::label((string) $code), "$code reads the same as $base.");
            $this->assertNotSame(Locales::native($base), Locales::native((string) $code), "$code reads the same as $base.");
        }
    }

    public function test_a_name_written_in_its_own_language_may_claim_to_be_it(): void
    {
        $this->assertSame(
            [
                'text' => 'Español',
                'lang' => 'es',
                'suffix' => null,
            ],
            Locales::display('es', 'native')
        );
    }

    public function test_a_name_written_in_english_may_not_claim_to_be_the_language(): void
    {
        // lang declares the language of the element's own text, so marking the
        // English word "Spanish" as Spanish has a screen reader pronounce it wrong.
        foreach (['english', 'code'] as $style) {
            $display = Locales::display('es', $style);
            $this->assertNull($display['lang'], "The $style style must not claim a language.");
        }

        $this->assertSame('Spanish', Locales::display('es', 'english')['text']);
        $this->assertSame('ES', Locales::display('es', 'code')['text']);
    }

    public function test_the_code_style_uses_the_tag_a_machine_would_read(): void
    {
        $this->assertSame('PT-BR', Locales::display('pt_BR', 'code')['text']);
    }

    public function test_showing_both_names_keeps_the_claim_on_the_native_one(): void
    {
        $this->assertSame(
            [
                'text' => 'Español',
                'lang' => 'es',
                'suffix' => 'Spanish',
            ],
            Locales::display('es', 'both')
        );
    }

    public function test_showing_both_names_does_not_repeat_one_that_is_already_english(): void
    {
        $this->assertNull(Locales::display('en', 'both')['suffix']);
    }

    public function test_an_unknown_locale_claims_no_language_whatever_the_style(): void
    {
        foreach (Locales::LABEL_STYLES as $style) {
            $this->assertNull(Locales::display('zz', $style)['lang'], "The $style style invented a language.");
        }
    }

    public function test_an_unrecognised_style_is_treated_as_the_default(): void
    {
        $this->assertSame(Locales::display('es', 'native'), Locales::display('es', 'nonsense'));
    }

    public function test_language_dto(): void
    {
        $language = Locales::language('fr_FR');
        $this->assertSame('fr', $language->locale);
        $this->assertSame('French', $language->label);
        $this->assertSame('fr', $language->html_lang);
    }

    public function test_language_dto_carries_the_cased_tag_for_a_variant(): void
    {
        $language = Locales::language('pt_BR');
        $this->assertSame('pt-br', $language->locale, 'The URL segment stays lowercase.');
        $this->assertSame('pt-BR', $language->html_lang);
    }

    public function test_every_offered_language_can_be_translated_by_someone(): void
    {
        // The catalog is what the admin screen lets a site tick. Offering a language
        // neither service can reach is a promise the plugin cannot keep.
        $deepl = new DeepLLocaleMapper;
        $google = new GoogleLocaleMapper;

        foreach (array_keys(Locales::catalog()) as $code) {
            // Nobody translates a language into itself, so an English variant has to
            // be asked for from somewhere other than English.
            $source = Locales::languageOf($code) === 'en' ? 'fr' : 'en';

            if ($source === $code) {
                continue;
            }

            $this->assertTrue(
                $deepl->supports($source, $code) || $google->supports($source, $code),
                "Nothing can translate $source into $code, so it should not be offered."
            );
        }
    }

    public function test_a_regional_variant_earns_its_slot_by_reading_differently(): void
    {
        // A variant that resolves to the same provider code as its bare language is
        // not a second language. It is a second URL splitting one translation memory
        // in two and billing the site twice for identical text.
        $deepl = new DeepLLocaleMapper;
        $google = new GoogleLocaleMapper;

        foreach (array_keys(Locales::catalog()) as $code) {
            if (! str_contains($code, '-')) {
                continue;
            }

            $base = Locales::languageOf($code);

            $this->assertTrue(
                $deepl->target($code) !== $deepl->target($base)
                    || $google->code($code) !== $google->code($base),
                "$code asks both services for the same text as $base."
            );
        }
    }

    public function test_every_offered_language_works_as_a_url_prefix(): void
    {
        foreach (array_keys(Locales::catalog()) as $code) {
            $this->assertTrue(Locales::isValidFormat($code), "$code cannot be a URL prefix.");
            $this->assertSame($code, Locales::normalize($code), "$code is not in normalized form.");
        }
    }

    public function test_the_catalog_is_ordered_for_a_human_reading_a_long_list(): void
    {
        $labels = array_values(Locales::catalog());
        $sorted = $labels;
        sort($sorted, SORT_NATURAL | SORT_FLAG_CASE);

        $this->assertSame($sorted, $labels, 'A list this long has to be alphabetical to be usable.');
    }

    public function test_open_graph_names_a_real_territory_for_the_languages_we_offer(): void
    {
        // og:locale wants language_TERRITORY, and the fallback doubles the language
        // code: am_AM reads as Armenia, not Ethiopia. Asserting on the output cannot
        // tell that apart from az_AZ, which is right, so check the table itself.
        $mapped = (new \ReflectionClass(Locales::class))->getConstant('TERRITORIES');

        // Languages with no home country, left out deliberately.
        $homeless = ['eo', 'la', 'yi'];

        foreach (array_keys(Locales::catalog()) as $code) {
            // A variant either names its own country or borrows its language's.
            $base = Locales::languageOf($code);

            if (in_array($base, $homeless, true)) {
                $this->assertArrayNotHasKey($base, $mapped);

                continue;
            }

            $this->assertArrayHasKey($base, $mapped, "$code would fall back to a doubled code.");
            $this->assertMatchesRegularExpression('/^[A-Z]{2}$/', $mapped[$base], "$code has a malformed territory.");
        }
    }

    public function test_open_graph_still_honours_the_shipped_defaults(): void
    {
        // Existing sites already emit these; widening the table must not move them.
        $this->assertSame('en_US', Locales::openGraph('en'));
        $this->assertSame('es_ES', Locales::openGraph('es'));
        $this->assertSame('zh_CN', Locales::openGraph('zh'));
        $this->assertSame('pt_PT', Locales::openGraph('pt'));
    }

    public function test_open_graph_prefers_a_variants_own_country(): void
    {
        $this->assertSame('pt_BR', Locales::openGraph('pt-br'));
        $this->assertSame('en_GB', Locales::openGraph('en-gb'));

        // A script and a continent are not countries, so the language's own answer
        // stands rather than emitting zh_HANT or es_419 at a consumer.
        $this->assertSame('zh_CN', Locales::openGraph('zh-hant'));
        $this->assertSame('es_ES', Locales::openGraph('es-419'));
    }
}
