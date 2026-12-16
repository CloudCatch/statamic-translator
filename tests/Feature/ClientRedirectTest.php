<?php

declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Tests\Feature;

use CloudCatch\StatamicTranslator\Tests\Support\Options;
use CloudCatch\StatamicTranslator\Tests\TestCase;
use Illuminate\Testing\TestResponse;
use Statamic\StaticCaching\DefaultUrlExcluder;

/**
 * Pages served from the static cache carry the browser's half of the language redirect.
 */
final class ClientRedirectTest extends TestCase
{
    protected function resolveApplicationConfiguration($app)
    {
        parent::resolveApplicationConfiguration($app);

        $app['config']->set('statamic.static_caching.strategy', 'application');
        $app['config']->set('statamic.static_caching.strategies.application', ['driver' => 'application', 'expiry' => null]);
        $app['config']->set('statamic.static_caching.exclude', ['class' => DefaultUrlExcluder::class, 'urls' => []]);
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->useMockProvider();
        $this->makeEntry('about', 'About us');
        Options::set(['source' => 'en', 'enabled' => ['es', 'fr'], 'auto_redirect' => true]);
    }

    private function bot(string $uri): TestResponse
    {
        // A crawler is never redirected on the server, so the page renders and gets the script.
        return $this->withHeaders(['User-Agent' => 'Googlebot/2.1'])->get($uri);
    }

    private function config(string $html): array
    {
        $this->assertSame(1, preg_match('/window\.translatorLocale=(\{.*?\});/s', $html, $m));

        return json_decode($m[1], true);
    }

    public function test_a_source_page_carries_the_redirect_targets(): void
    {
        $config = $this->config($this->bot('/about')->assertOk()->getContent());

        $this->assertTrue($config['redirect']);
        $this->assertSame('', $config['locale']);
        $this->assertSame(['es' => 'http://localhost/es/about', 'fr' => 'http://localhost/fr/about'], $config['urls']);
    }

    public function test_a_translated_page_only_remembers_its_language(): void
    {
        $config = $this->config($this->bot('/es/about')->assertOk()->getContent());

        $this->assertFalse($config['redirect']);
        $this->assertSame('es', $config['locale']);
        $this->assertSame([], $config['urls']);
    }

    public function test_no_script_without_auto_redirect(): void
    {
        Options::set(['auto_redirect' => false]);

        $this->bot('/about')->assertOk()->assertDontSee('translatorLocale', false);
    }

    public function test_no_script_without_static_caching(): void
    {
        config()->set('statamic.static_caching.strategy', null);

        $this->bot('/about')->assertOk()->assertDontSee('translatorLocale', false);
    }

    public function test_the_script_survives_the_cache(): void
    {
        $this->bot('/about')->assertOk();

        $this->bot('/about')->assertOk()->assertSee('id="translator-redirect-js"', false);
    }
}
