<?php
declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Tests\Feature;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use CloudCatch\StatamicTranslator\Database\Tables;
use CloudCatch\StatamicTranslator\Providers\ProviderCircuit;
use CloudCatch\StatamicTranslator\Tests\TestCase;

/**
 * The real providers, the real transport and the real middleware; only the network is faked.
 */
final class ProvidersOverHttpTest extends TestCase
{
    protected function defineRoutes($router)
    {
        $router->get('/page', fn () => response(
            '<html><head><title>Pricing</title></head><body><h1>Simple pricing</h1><p>Start free today.</p></body></html>',
            200,
            ['Content-Type' => 'text/html']
        ));
    }

    protected function resolveApplicationConfiguration($app)
    {
        parent::resolveApplicationConfiguration($app);

        $app['config']->set('translator.providers.deepl.api_key', 'test-key:fx');
        $app['config']->set('translator.mt_provider', 'deepl');
    }

    public function test_deepl_translates_a_page_through_the_laravel_transport(): void
    {
        Http::fake([
            'api-free.deepl.com/*' => function ($request) {
                $texts = $request->data()['text'] ?? [];

                return Http::response(['translations' => array_map(
                    fn (string $text): array => ['text' => 'ES:' . $text],
                    $texts
                )]);
            },
        ]);

        $response = $this->get('/es/page');

        $response->assertOk()
            ->assertSee('ES:Simple pricing', false)
            ->assertSee('ES:Start free today.', false)
            ->assertSee('ES:Pricing', false);

        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => $request->hasHeader('Authorization', 'DeepL-Auth-Key test-key:fx'));

        $this->assertSame('deepl', DB::table(Tables::translations())->value('provider'));
    }

    public function test_a_rate_limited_provider_serves_source_and_opens_the_circuit(): void
    {
        // A provider error is logged on purpose; that is how an operator learns of it.
        $this->expectsLoggedErrors = true;

        Http::fake(['api-free.deepl.com/*' => Http::response('slow down', 429)]);

        $response = $this->get('/es/page');

        $response->assertOk()->assertSee('Simple pricing', false);
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertSame(0, DB::table(Tables::translations())->whereNotNull('automatic_translation')->count());
        $this->assertTrue($this->app->make(ProviderCircuit::class)->isOpen('deepl'), 'A throttled provider should be paused.');
        $this->assertSame('throttled', $this->app->make(ProviderCircuit::class)->reason('deepl'));
    }

    public function test_the_api_key_is_never_stored_or_logged_with_the_translation(): void
    {
        Http::fake(['api-free.deepl.com/*' => Http::response(['translations' => [['text' => 'x'], ['text' => 'y'], ['text' => 'z']]])]);

        $this->get('/es/page');

        foreach (DB::table(Tables::translations())->get() as $row) {
            $this->assertStringNotContainsString('test-key', json_encode($row));
        }
    }

    public function test_without_a_key_the_page_is_served_in_the_source_language(): void
    {
        $this->app['config']->set('translator.providers.deepl.api_key', null);
        $this->app->make(\CloudCatch\StatamicTranslator\Connectors\ConnectorCredentials::class)->flush();

        Http::fake();

        $this->get('/es/page')->assertOk()->assertSee('Simple pricing', false);

        Http::assertNothingSent();
    }
}
