<?php
declare(strict_types=1);

namespace Localepro\Statamic\Tests\Support;

/**
 * Sets the addon's settings for a test, the way a site's config file would.
 */
final class Options
{
    /**
     * @param array<string, mixed> $values Setting key => value.
     */
    public static function set(array $values): void
    {
        $config = config('localepro', []);

        // A test that names settings means exactly those: nothing from the harness's own
        // defaults (enabled languages, for one) may leak into what it is asserting.
        foreach (['enabled', 'glossary', 'excluded_paths', 'formality', 'slugs', 'archive_slugs', 'language_flags'] as $reset) {
            $config[$reset] = [];
        }

        config()->set('localepro', array_merge($config, $values));
        app(\Localepro\Statamic\Language\LanguageConfigRepository::class)->flush();
    }
}
