<?php

declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Tests\Unit;

use CloudCatch\StatamicTranslator\Providers\Locale\GoogleLocaleMapper;
use PHPUnit\Framework\TestCase;

/**
 * @covers \CloudCatch\StatamicTranslator\Providers\Locale\GoogleLocaleMapper
 */
final class GoogleLocaleMapperTest extends TestCase
{
    private GoogleLocaleMapper $mapper;

    protected function setUp(): void
    {
        $this->mapper = new GoogleLocaleMapper;
    }

    public function test_plain_languages_map_to_lowercase_codes(): void
    {
        $this->assertSame('en', $this->mapper->code('en_US'));
        $this->assertSame('es', $this->mapper->code('es_ES'));
        $this->assertSame('pt', $this->mapper->code('pt_BR'));
    }

    public function test_legacy_and_script_specific_codes_are_mapped(): void
    {
        $this->assertSame('zh-CN', $this->mapper->code('zh'));
        $this->assertSame('zh-TW', $this->mapper->code('zh_TW'));
        $this->assertSame('iw', $this->mapper->code('he_IL'));
        $this->assertSame('no', $this->mapper->code('nb_NO'));
    }

    public function test_unknown_languages_return_null(): void
    {
        $this->assertNull($this->mapper->code('xx'));
        $this->assertNull($this->mapper->code(''));
    }

    public function test_supports_covers_pairs_deepl_cannot_handle(): void
    {
        $this->assertTrue($this->mapper->supports('en', 'hi'));
        $this->assertFalse($this->mapper->supports('en_US', 'en_GB'));
        $this->assertFalse($this->mapper->supports('en', 'xx'));
    }
}
