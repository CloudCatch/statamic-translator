<?php
declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Tests\Feature;

use CloudCatch\StatamicTranslator\Language\LanguageConfigRepository;
use CloudCatch\StatamicTranslator\Tests\TestCase;

final class LanguageConfigTest extends TestCase
{
    private function rule(string $term, string $locale = '', string $translation = ''): array
    {
        return ['term' => $term, 'locale' => $locale, 'translation' => $translation];
    }

    public function test_config_file_values_are_the_defaults(): void
    {
        $config = new LanguageConfigRepository();

        $this->assertSame('en', $config->source());
        $this->assertSame(['es', 'fr'], $config->enabled());
        $this->assertTrue($config->isEnabled('es'));
        $this->assertFalse($config->isEnabled('de'));
    }

    public function test_saved_settings_beat_the_config_file(): void
    {
        $config = new LanguageConfigRepository();
        $config->save(['enabled' => ['de', 'it'], 'immediate' => false]);

        $fresh = new LanguageConfigRepository();

        $this->assertSame(['de', 'it'], $fresh->enabled());
        $this->assertFalse($fresh->all()['immediate']);
    }

    public function test_the_source_language_is_never_a_target(): void
    {
        $config = new LanguageConfigRepository();
        $config->save(['enabled' => ['en', 'es']]);

        $this->assertSame(['es'], (new LanguageConfigRepository())->enabled());
    }

    public function test_unknown_keys_are_not_stored(): void
    {
        $config = new LanguageConfigRepository();
        $config->save(['not_a_setting' => 'x']);

        $this->assertArrayNotHasKey('not_a_setting', (new LanguageConfigRepository())->all());
    }

    public function test_the_glossary_is_sanitized_on_the_way_in_and_out(): void
    {
        $this->app['config']->set('translator.enabled', ['de']);
        $this->app['config']->set('translator.glossary', [
            $this->rule('Acme', 'de', 'Acme GmbH'),
            $this->rule('Acme', 'es', 'Acme SL'),
        ]);

        $this->assertSame([$this->rule('Acme', 'de', 'Acme GmbH')], (new LanguageConfigRepository())->glossary());

        (new LanguageConfigRepository())->save(['glossary' => [$this->rule('a b c d e f', 'de'), $this->rule('Cloud', 'de', 'Wolke')]]);

        $this->assertSame([$this->rule('Cloud', 'de', 'Wolke')], (new LanguageConfigRepository())->glossary());
    }

    public function test_formality_only_accepts_the_two_registers(): void
    {
        $config = new LanguageConfigRepository();
        $config->save(['enabled' => ['de', 'es'], 'formality' => ['de' => 'more', 'es' => 'sideways']]);

        $fresh = new LanguageConfigRepository();

        $this->assertSame('more', $fresh->formality('de'));
        $this->assertSame('', $fresh->formality('es'));
    }
}
