<?php

namespace Localepro\Statamic\Tests;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Localepro\Statamic\Contracts\Logger;
use Localepro\Statamic\ServiceProvider;
use Localepro\Statamic\Tests\Support\RecordingLogger;
use Localepro\Statamic\Support\Hooks;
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

        parent::tearDown();

        if ($errors !== [] && ! $this->expectsLoggedErrors) {
            $this->fail("The addon logged errors while the test ran:\n" . $this->logger->dump());
        }
    }

    protected function resolveApplicationConfiguration($app)
    {
        parent::resolveApplicationConfiguration($app);

        $app['config']->set('localepro.source', 'en');
        $app['config']->set('localepro.enabled', ['es', 'fr']);
        $app['config']->set('localepro.allow_provider_outside_production', true);
        $app['config']->set('cache.default', 'array');
    }
}
