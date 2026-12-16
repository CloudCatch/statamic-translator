<?php

declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Tests\Feature;

use CloudCatch\StatamicTranslator\Language\LanguageConfigRepository;
use CloudCatch\StatamicTranslator\Tests\Support\Options;
use CloudCatch\StatamicTranslator\Tests\TestCase;

/**
 * The register map only ever names languages the site serves and choices
 * the provider has a word for.
 *
 * @covers \CloudCatch\StatamicTranslator\Language\LanguageConfigRepository
 */
final class LanguageConfigFormalityTest extends TestCase
{
    public function test_registers_are_kept_for_enabled_languages_only(): void
    {
        Options::set(
            [
                'source' => 'en',
                'enabled' => ['de', 'fr'],
                'formality' => [
                    'de' => 'more',
                    'fr' => 'less',
                    'es' => 'more',
                ],
            ]
        );

        $config = new LanguageConfigRepository;

        $this->assertSame(
            [
                'de' => 'more',
                'fr' => 'less',
            ],
            $config->all()['formality']
        );
        $this->assertSame('more', $config->formality('de'));
        $this->assertSame('', $config->formality('es'));
    }

    public function test_default_and_unknown_values_are_not_stored(): void
    {
        Options::set(
            [
                'source' => 'en',
                'enabled' => ['de', 'fr', 'it'],
                'formality' => [
                    'de' => 'default',
                    'fr' => '',
                    'it' => 'shouty',
                ],
            ]
        );

        $this->assertSame([], (new LanguageConfigRepository)->all()['formality']);
    }

    public function test_locale_keys_are_normalized_and_values_case_insensitive(): void
    {
        Options::set(
            [
                'source' => 'en',
                'enabled' => ['pt-br'],
                'formality' => ['pt_BR' => ' MORE '],
            ]
        );

        $config = new LanguageConfigRepository;

        $this->assertSame(['pt-br' => 'more'], $config->all()['formality']);
        $this->assertSame('more', $config->formality('pt_BR'));
    }

    public function test_saving_drops_the_register_of_a_language_being_removed(): void
    {
        Options::set(
            [
                'source' => 'en',
                'enabled' => ['de', 'fr'],
                'formality' => [
                    'de' => 'more',
                    'fr' => 'less',
                ],
            ]
        );

        $config = new LanguageConfigRepository;
        $config->save(['enabled' => ['fr']]);

        $this->assertSame(['fr' => 'less'], $config->all()['formality']);
    }

    public function test_quality_on_first_view_is_off_unless_asked_for(): void
    {
        Options::set(
            [
                'source' => 'en',
                'enabled' => ['de'],
            ]
        );

        $this->assertFalse((new LanguageConfigRepository)->all()['mt_quality_first_view']);

        Options::set(
            [
                'source' => 'en',
                'enabled' => ['de'],
                'mt_quality_first_view' => '1',
            ]
        );

        $this->assertTrue((new LanguageConfigRepository)->all()['mt_quality_first_view']);
    }
}
