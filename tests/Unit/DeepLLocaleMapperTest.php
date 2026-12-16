<?php

declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Tests\Unit;

use CloudCatch\StatamicTranslator\Providers\Locale\DeepLLocaleMapper;
use PHPUnit\Framework\TestCase;

/**
 * @covers \CloudCatch\StatamicTranslator\Providers\Locale\DeepLLocaleMapper
 */
final class DeepLLocaleMapperTest extends TestCase
{
    private DeepLLocaleMapper $mapper;

    protected function setUp(): void
    {
        $this->mapper = new DeepLLocaleMapper;
    }

    public function test_source_codes_drop_the_region(): void
    {
        $this->assertSame('EN', $this->mapper->source('en_US'));
        $this->assertSame('ES', $this->mapper->source('es_ES'));
        $this->assertSame('PT', $this->mapper->source('pt_BR'));
        $this->assertSame('DE', $this->mapper->source('de'));
    }

    public function test_target_codes_keep_deepl_regional_variants(): void
    {
        $this->assertSame('EN-US', $this->mapper->target('en'));
        $this->assertSame('EN-GB', $this->mapper->target('en_GB'));
        $this->assertSame('PT-BR', $this->mapper->target('pt_BR'));
        $this->assertSame('PT-PT', $this->mapper->target('pt'));
        $this->assertSame('ZH-HANT', $this->mapper->target('zh_TW'));
    }

    public function test_latin_american_spanish_is_not_castilian(): void
    {
        // DeepL added ES-419 alongside ES; sending a Mexican reader Castilian when
        // the provider can do better is a quality regression nobody would notice.
        $this->assertSame('ES-419', $this->mapper->target('es_MX'));
        $this->assertSame('ES-419', $this->mapper->target('es_AR'));
        $this->assertSame('ES', $this->mapper->target('es_ES'));
        $this->assertSame('ES', $this->mapper->target('es'));
    }

    public function test_other_regional_targets_deepl_distinguishes(): void
    {
        $this->assertSame('FR-CA', $this->mapper->target('fr_CA'));
        $this->assertSame('FR', $this->mapper->target('fr_FR'));
        $this->assertSame('DE-CH', $this->mapper->target('de_CH'));
        $this->assertSame('DE', $this->mapper->target('de_DE'));
    }

    public function test_the_languages_added_in_the_2025_expansion_are_recognised(): void
    {
        // DeepL went from ~30 languages to over 100. Each of these was a hard "no"
        // under the old list, which silently sent the pair to Google or nowhere.
        foreach (['hi', 'vi', 'th', 'he', 'fa', 'sw', 'ur', 'bn', 'ta', 'ms'] as $language) {
            $this->assertNotNull($this->mapper->source($language), "$language should be a source language");
            $this->assertNotNull($this->mapper->target($language), "$language should be a target language");
        }
    }

    public function test_hyphenated_locales_are_accepted(): void
    {
        $this->assertSame('EN-GB', $this->mapper->target('en-GB'));
    }

    public function test_unsupported_languages_return_null(): void
    {
        // Amharic, Khmer and Sinhala are still outside DeepL but inside Google.
        $this->assertNull($this->mapper->source('am'));
        $this->assertNull($this->mapper->target('km_KH'));
        $this->assertNull($this->mapper->target('si'));
        $this->assertNull($this->mapper->target(''));
    }

    public function test_supports_reports_pair_capability(): void
    {
        $this->assertTrue($this->mapper->supports('en', 'es'));
        $this->assertTrue($this->mapper->supports('en_US', 'pt_BR'));
        $this->assertTrue($this->mapper->supports('en', 'hi'));

        // The narrow gap left over is what still makes the Google fallback useful.
        $this->assertFalse($this->mapper->supports('en', 'am'));

        // Same language is not a translation.
        $this->assertFalse($this->mapper->supports('en_US', 'en_GB'));
    }

    public function test_formality_is_offered_only_where_the_grammar_has_a_register(): void
    {
        foreach (['de', 'de_CH', 'fr_CA', 'it', 'es_MX', 'nl', 'pl', 'pt_BR', 'ja', 'ru'] as $locale) {
            $this->assertTrue($this->mapper->supportsFormality($locale), "$locale has a register");
        }

        foreach (['en', 'en_GB', 'hi', 'zh_TW', 'sv', 'am', ''] as $locale) {
            $this->assertFalse($this->mapper->supportsFormality($locale), "'$locale' has none DeepL offers");
        }
    }
}
