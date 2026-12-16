<?php

declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Tests\Unit;

use CloudCatch\StatamicTranslator\Providers\Locale\MicrosoftLocaleMapper;
use PHPUnit\Framework\TestCase;

/**
 * @covers \CloudCatch\StatamicTranslator\Providers\Locale\MicrosoftLocaleMapper
 */
final class MicrosoftLocaleMapperTest extends TestCase
{
    private MicrosoftLocaleMapper $mapper;

    protected function setUp(): void
    {
        $this->mapper = new MicrosoftLocaleMapper;
    }

    public function test_plain_languages_map_to_lowercase_codes(): void
    {
        $this->assertSame('en', $this->mapper->code('en_US'));
        $this->assertSame('es', $this->mapper->code('es_MX'));
        $this->assertSame('de', $this->mapper->code('de_CH'));
        $this->assertSame('he', $this->mapper->code('he_IL'));
    }

    public function test_portuguese_defaults_to_brazil_on_microsofts_side_so_portugal_is_named(): void
    {
        $this->assertSame('pt-pt', $this->mapper->code('pt_PT'));
        $this->assertSame('pt-pt', $this->mapper->code('pt'));
        $this->assertSame('pt', $this->mapper->code('pt_BR'));
    }

    public function test_script_and_region_specific_codes_are_mapped(): void
    {
        $this->assertSame('zh-Hans', $this->mapper->code('zh_CN'));
        $this->assertSame('zh-Hant', $this->mapper->code('zh_TW'));
        $this->assertSame('sr-Cyrl', $this->mapper->code('sr_RS'));
        $this->assertSame('sr-Latn', $this->mapper->code('sr_Latn'));
        $this->assertSame('mn-Cyrl', $this->mapper->code('mn'));
        $this->assertSame('fr-ca', $this->mapper->code('fr_CA'));
        $this->assertSame('nb', $this->mapper->code('nn_NO'));
        $this->assertSame('fil', $this->mapper->code('tl'));
    }

    public function test_unknown_languages_return_null(): void
    {
        $this->assertNull($this->mapper->code('xx'));
        $this->assertNull($this->mapper->code(''));
    }

    public function test_supports_covers_pairs_the_other_engines_cannot(): void
    {
        // Hmong Daw, Fijian and Tongan are Microsoft-only among the three.
        $this->assertTrue($this->mapper->supports('en', 'mww'));
        $this->assertTrue($this->mapper->supports('en', 'fj'));
        $this->assertTrue($this->mapper->supports('en', 'to'));
        $this->assertFalse($this->mapper->supports('en_US', 'en_GB'));
        $this->assertFalse($this->mapper->supports('en', 'xx'));
    }

    public function test_two_locales_of_one_language_are_not_a_pair_unless_microsoft_tells_them_apart(): void
    {
        $this->assertFalse($this->mapper->supports('zh_CN', 'zh_SG'));
        $this->assertTrue($this->mapper->supports('zh_CN', 'zh_TW'));
        $this->assertTrue($this->mapper->supports('pt_BR', 'pt_PT'));
    }
}
