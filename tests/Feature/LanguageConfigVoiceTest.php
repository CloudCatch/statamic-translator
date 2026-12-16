<?php

declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Tests\Feature;

use CloudCatch\StatamicTranslator\Language\LanguageConfigRepository;
use CloudCatch\StatamicTranslator\Tests\Support\Options;
use CloudCatch\StatamicTranslator\Tests\TestCase;

/**
 * The brand voice and per-language rules reach the prompt as plain prose,
 * no longer than a prompt should carry, and only for languages served.
 *
 * @covers \CloudCatch\StatamicTranslator\Language\LanguageConfigRepository
 */
final class LanguageConfigVoiceTest extends TestCase
{
    public function test_an_unconfigured_site_has_no_voice_and_no_rules(): void
    {
        Options::set(['source' => 'en']);

        $config = new LanguageConfigRepository;

        $this->assertSame('', $config->brandVoice());
        $this->assertSame([], $config->all()['language_instructions']);
        $this->assertSame('', $config->instructions('de'));
    }

    public function test_the_voice_is_plain_text_trimmed_to_size(): void
    {
        Options::set(
            [
                'source' => 'en',
                'brand_voice' => "  <p>A <strong>bakery</strong>.</p>\n".str_repeat('x', 3000),
            ]
        );

        $voice = (new LanguageConfigRepository)->brandVoice();

        $this->assertStringStartsWith('A bakery.', $voice);
        $this->assertStringNotContainsString('<', $voice);
        $this->assertSame(LanguageConfigRepository::MAX_VOICE_LENGTH, mb_strlen($voice));
    }

    public function test_rules_are_kept_for_enabled_languages_only_and_blank_ones_are_dropped(): void
    {
        Options::set(
            [
                'source' => 'en',
                'enabled' => ['de', 'fr'],
                'language_instructions' => [
                    'de' => ' Keep it short. ',
                    'fr' => "  \n ",
                    'es' => 'Use usted.',
                ],
            ]
        );

        $config = new LanguageConfigRepository;

        $this->assertSame(['de' => 'Keep it short.'], $config->all()['language_instructions']);
        $this->assertSame('Keep it short.', $config->instructions('de'));
        $this->assertSame('', $config->instructions('fr'));
        $this->assertSame('', $config->instructions('es'));
    }

    public function test_a_rule_is_cut_to_the_length_a_prompt_should_carry(): void
    {
        Options::set(
            [
                'source' => 'en',
                'enabled' => ['de'],
                'language_instructions' => ['de' => str_repeat('y', 2000)],
            ]
        );

        $this->assertSame(
            LanguageConfigRepository::MAX_INSTRUCTIONS_LENGTH,
            mb_strlen((new LanguageConfigRepository)->instructions('de'))
        );
    }

    public function test_saving_sanitizes_the_same_way(): void
    {
        Options::set(
            [
                'source' => 'en',
                'enabled' => ['de'],
            ]
        );

        $config = new LanguageConfigRepository;
        $config->save(
            [
                'brand_voice' => '<b>Bold</b> claims ',
                'language_instructions' => [
                    'de' => 'Du, not Sie.',
                    'it' => 'Not enabled.',
                ],
            ]
        );

        $this->assertSame('Bold claims', $config->brandVoice());
        $this->assertSame(['de' => 'Du, not Sie.'], $config->all()['language_instructions']);
    }
}
