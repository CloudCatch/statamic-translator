<?php

namespace Localepro\Statamic\Tests;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Localepro\Statamic\Contracts\Logger;
use Localepro\Statamic\ServiceProvider;
use Localepro\Statamic\Support\Hooks;
use Localepro\Statamic\Tests\Support\RecordingLogger;
use Statamic\Contracts\Entries\Entry as EntryContract;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry;
use Statamic\Facades\Stache;
use Statamic\Testing\AddonTestCase;

abstract class TestCase extends AddonTestCase
{
    use RefreshDatabase;

    protected string $addonServiceProvider = ServiceProvider::class;

    protected RecordingLogger $logger;

    /** Set by a test that triggers a failure on purpose. */
    protected bool $expectsLoggedErrors = false;

    protected function setUp(): void
    {
        parent::setUp();

        Hooks::flush();

        // The pipeline deliberately swallows failures and serves source text, so a test would
        // otherwise pass while a bug hid behind that. Any logged error fails the test.
        $this->logger = new RecordingLogger();
        $this->app->instance(Logger::class, $this->logger);
    }

    protected function tearDown(): void
    {
        $errors = array_filter($this->logger->entries, fn (array $entry): bool => $entry['level'] === 'error');

        // Statamic writes entries as real files under the fixtures directory; leave none behind.
        $content = __DIR__ . '/__fixtures__/content';

        foreach (['collections', 'taxonomies', 'trees', 'navigation'] as $directory) {
            File::deleteDirectory($content . '/' . $directory);
        }

        try {
            Stache::clear();
        } catch (\Throwable) {
        }

        parent::tearDown();

        if ($errors !== [] && ! $this->expectsLoggedErrors) {
            $this->fail("The addon logged errors while the test ran:\n" . $this->logger->dump());
        }
    }

    /**
     * Replace the providers with one that marks what it translated, so no test reaches the network.
     */
    protected function useMockProvider(?Support\MockProvider $provider = null): Support\MockProvider
    {
        $provider ??= new Support\MockProvider(transform: fn (string $text, string $target): string => '[' . $target . '] ' . $text);

        $this->app->scoped(
            \Localepro\Statamic\Providers\MachineTranslationProviderResolver::class,
            fn ($app) => new \Localepro\Statamic\Providers\MachineTranslationProviderResolver(
                [$provider],
                $app->make(\Localepro\Statamic\Language\LanguageConfigRepository::class),
                $app->make(Logger::class)
            )
        );

        return $provider;
    }

    /**
     * Create a published entry served at /{slug}.
     */
    protected function makeEntry(string $slug, string $title, string $collection = 'pages', ?string $parent = null): EntryContract
    {
        if (! Collection::findByHandle($collection)) {
            Collection::make($collection)->routes('/{slug}')->save();
        }

        $entry = Entry::make()->collection($collection)->slug($slug)->data(['title' => $title])->published(true);
        $entry->save();

        return $entry;
    }

    protected function resolveApplicationConfiguration($app)
    {
        parent::resolveApplicationConfiguration($app);

        $app['config']->set('view.paths', [__DIR__ . '/__fixtures__/views']);
        $app['config']->set('localepro.source', 'en');
        $app['config']->set('localepro.enabled', ['es', 'fr']);
        $app['config']->set('localepro.allow_provider_outside_production', true);
        $app['config']->set('cache.default', 'array');
    }
}
