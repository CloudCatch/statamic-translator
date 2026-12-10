<?php
declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use CloudCatch\StatamicTranslator\Cache\TranslationCache;
use CloudCatch\StatamicTranslator\Database\SegmentRepository;
use CloudCatch\StatamicTranslator\Database\Tables;
use CloudCatch\StatamicTranslator\Database\TranslationRepository;
use CloudCatch\StatamicTranslator\Providers\MachineTranslationProviderResolver;
use CloudCatch\StatamicTranslator\Language\LanguageConfigRepository;
use CloudCatch\StatamicTranslator\Contracts\Logger;
use CloudCatch\StatamicTranslator\Tests\Support\MockProvider;
use CloudCatch\StatamicTranslator\Tests\TestCase;
use CloudCatch\StatamicTranslator\Translation\TranslationService;

final class TranslationPipelineTest extends TestCase
{
    private MockProvider $provider;

    protected function setUp(): void
    {
        parent::setUp();

        $this->provider = new MockProvider(transform: fn (string $text, string $target): string => '[' . $target . '] ' . $text);

        $this->app->singleton(MachineTranslationProviderResolver::class, fn ($app) => new MachineTranslationProviderResolver(
            [$this->provider],
            $app->make(LanguageConfigRepository::class),
            $app->make(Logger::class)
        ));

    }

    protected function defineRoutes($router)
    {
        $router->get('/hello', fn () => response(
            '<!doctype html><html lang="en"><head><title>Welcome</title></head><body><h1>Hello world</h1>'
            . '<p>Read our <a href="/pricing">pricing guide</a> today.</p><img src="a.png" alt="A grey cat"></body></html>',
            200,
            ['Content-Type' => 'text/html; charset=UTF-8']
        ));

        $router->get('/api/data', fn () => response()->json(['title' => 'Hello world']));
    }

    public function test_the_source_language_is_served_untouched(): void
    {
        $this->get('/hello')->assertOk()->assertSee('Hello world', false);

        $this->assertSame(0, $this->provider->batch_calls);
    }

    public function test_a_language_prefix_serves_the_translated_page(): void
    {
        $response = $this->get('/es/hello');

        $response->assertOk();
        $response->assertSee('[es] Hello world', false);
        $response->assertSee('[es] A grey cat', false);
        $response->assertSee('[es] Welcome', false);
        $response->assertHeader('Content-Language', 'es');

        // Everything that is not words survives byte for byte, and links stay inside the language.
        $response->assertSee('<img src="a.png" alt="[es] A grey cat">', false);
        $response->assertSee('href="/es/pricing"', false);
    }

    public function test_a_marked_up_sentence_is_translated_as_one_string(): void
    {
        $this->get('/es/hello')->assertSee('<a href="/es/pricing">pricing guide</a>', false);

        $this->assertTrue(
            collect($this->provider->sources_seen)->contains(fn (string $s): bool => str_contains($s, 'Read our') && str_contains($s, '<a data-lt="0">pricing guide</a>')),
            'The sentence should reach the provider whole, with the link reduced to a marker.'
        );
    }

    public function test_one_provider_request_covers_the_whole_page(): void
    {
        $this->get('/es/hello')->assertOk();

        $this->assertSame(1, $this->provider->batch_calls);
    }

    public function test_translations_are_stored_once_and_served_from_memory_afterwards(): void
    {
        $this->get('/es/hello')->assertOk();
        $firstCalls = $this->provider->batch_calls;

        $this->assertGreaterThan(0, DB::table(Tables::translations())->where('locale', 'es')->count());
        $this->assertGreaterThan(0, DB::table(Tables::segments())->count());

        // A fresh request cache and a cold application cache: only the database remains.
        $this->app->make(TranslationCache::class)->flush();
        $this->app->forgetScopedInstances();

        $this->get('/es/hello')->assertSee('[es] Hello world', false);

        $this->assertSame($firstCalls, $this->provider->batch_calls, 'A stored translation must never be bought twice.');
    }

    public function test_each_language_is_stored_separately(): void
    {
        $this->get('/es/hello');
        $this->get('/fr/hello')->assertSee('[fr] Hello world', false);

        $this->assertSame(
            DB::table(Tables::translations())->where('locale', 'es')->count(),
            DB::table(Tables::translations())->where('locale', 'fr')->count()
        );
    }

    public function test_an_unknown_prefix_is_not_a_language(): void
    {
        $this->get('/de/hello')->assertNotFound();

        $this->assertSame(0, $this->provider->batch_calls);
    }

    public function test_the_control_panel_and_api_are_never_reached_through_a_language(): void
    {
        $this->get('/es/api/data')->assertNotFound();
        $this->get('/es/cp/dashboard')->assertNotFound();

        $this->assertSame(0, $this->provider->batch_calls);
    }

    public function test_a_manual_translation_beats_machine_output(): void
    {
        $this->get('/es/hello');

        $row = DB::table(Tables::translations() . ' as t')
            ->join(Tables::segments() . ' as s', 's.id', '=', 't.segment_id')
            ->where('s.source_text', 'Hello world')
            ->first(['t.id']);

        $this->app->make(TranslationRepository::class)->saveManual((int) $row->id, 'Hola mundo');
        $this->app->make(TranslationCache::class)->flush();
        $this->app->forgetScopedInstances();

        $this->get('/es/hello')->assertSee('Hola mundo', false)->assertDontSee('[es] Hello world', false);
    }

    public function test_a_provider_failure_serves_source_and_is_not_cacheable(): void
    {
        $this->provider = new MockProvider(fails: true);
        $this->app->singleton(MachineTranslationProviderResolver::class, fn ($app) => new MachineTranslationProviderResolver(
            [$this->provider],
            $app->make(LanguageConfigRepository::class),
            $app->make(Logger::class)
        ));

        $response = $this->get('/es/hello');

        $response->assertOk()->assertSee('Hello world', false);
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
    }

    public function test_a_visitor_query_string_never_reaches_a_provider(): void
    {
        $this->get('/es/hello?utm_source=newsletter')->assertOk()->assertSee('Hello world', false);

        $this->assertSame(0, $this->provider->batch_calls);
    }

    public function test_translate_strings_returns_only_what_it_could_translate(): void
    {
        $translator = $this->app->make(TranslationService::class);

        $out = $translator->translateStrings(['Good morning', 'Good night'], 'es');

        $this->assertSame('[es] Good morning', $out['Good morning']);
        $this->assertSame('[es] Good night', $out['Good night']);
    }

    public function test_repositories_round_trip(): void
    {
        $segments = $this->app->make(SegmentRepository::class);
        $ids      = $segments->upsertMany('en', ['h1' => ['source' => 'A', 'normalized' => 'A', 'context' => '']]);

        $this->assertSame(['h1'], array_keys($ids));
        $this->assertSame($ids, $segments->upsertMany('en', ['h1' => ['source' => 'A', 'normalized' => 'A', 'context' => '']]));
    }
}
