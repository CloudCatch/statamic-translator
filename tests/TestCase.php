<?php

namespace CloudCatch\StatamicTranslator\Tests;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use CloudCatch\StatamicTranslator\Contracts\Logger;
use CloudCatch\StatamicTranslator\ServiceProvider;
use CloudCatch\StatamicTranslator\Support\Hooks;
use CloudCatch\StatamicTranslator\Tests\Support\RecordingLogger;
use Statamic\Contracts\Entries\Entry as EntryContract;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry;
use Statamic\Facades\Stache;
use Statamic\Facades\User;
use Statamic\Testing\Concerns\FakesRoles;
use Statamic\Testing\AddonTestCase;

abstract class TestCase extends AddonTestCase
{
    use RefreshDatabase;
    use FakesRoles;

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

        File::deleteDirectory(__DIR__ . '/__fixtures__/users');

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
     * Sign in to the control panel as a super user.
     */
    protected function actAsSuper(): \Statamic\Contracts\Auth\User
    {
        $user = User::make()->email('super@example.test')->makeSuper();
        $user->save();

        $this->actingAs($user);

        return $user;
    }

    /**
     * Sign in as someone who holds exactly these permissions.
     *
     * @param string[] $permissions
     */
    protected function actAsWith(array $permissions): \Statamic\Contracts\Auth\User
    {
        $this->setTestRole('translator-tester', $permissions === [] ? ['access cp'] : array_merge(['access cp'], $permissions));

        $user = User::make()->email('user' . uniqid() . '@example.test')->assignRole('translator-tester');
        $user->save();

        $this->actingAs($user);

        return $user;
    }

    /**
     * Ask a control panel page for its Inertia payload.
     */
    protected function inertia(string $uri): \Illuminate\Testing\TestResponse
    {
        return $this->withHeaders(['X-Inertia' => 'true', 'X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'text/html, application/xhtml+xml'])->get($uri);
    }

    /**
     * Replace the providers with one that marks what it translated, so no test reaches the network.
     */
    protected function useMockProvider(?Support\MockProvider $provider = null): Support\MockProvider
    {
        $provider ??= new Support\MockProvider(transform: fn (string $text, string $target): string => '[' . $target . '] ' . $text);

        $this->app->scoped(
            \CloudCatch\StatamicTranslator\Providers\MachineTranslationProviderResolver::class,
            fn ($app) => new \CloudCatch\StatamicTranslator\Providers\MachineTranslationProviderResolver(
                [$provider],
                $app->make(\CloudCatch\StatamicTranslator\Language\LanguageConfigRepository::class),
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
        $app['config']->set('translator.source', 'en');
        $app['config']->set('translator.enabled', ['es', 'fr']);
        $app['config']->set('translator.allow_provider_outside_production', true);
        $app['config']->set('cache.default', 'array');
        $app['config']->set('statamic.editions.pro', true);
        $app['config']->set('statamic.system.multisite', true);
    }
}
