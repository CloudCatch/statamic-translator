<?php
declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Tests\Feature;

use CloudCatch\StatamicTranslator\Database\SlugIndexRepository;
use CloudCatch\StatamicTranslator\StaticCaching\LanguageAwareApplicationCacher;
use CloudCatch\StatamicTranslator\StaticCaching\StaticPages;
use CloudCatch\StatamicTranslator\Tests\Support\MockProvider;
use CloudCatch\StatamicTranslator\Tests\TestCase;
use Statamic\Facades\StaticCache;

/**
 * Pages cached in one language never leak into another.
 */
final class StaticCachingTest extends TestCase
{
    private MockProvider $provider;

    protected function resolveApplicationConfiguration($app)
    {
        parent::resolveApplicationConfiguration($app);

        $app['config']->set('statamic.static_caching.strategy', 'application');
        $app['config']->set('statamic.static_caching.strategies.application', ['driver' => 'application', 'expiry' => null]);
        $app['config']->set('statamic.static_caching.exclude', ['class' => \Statamic\StaticCaching\DefaultUrlExcluder::class, 'urls' => []]);
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->provider = $this->useMockProvider();
        $this->makeEntry('about', 'About us');
    }

    private function cachedUrls(): array
    {
        return app(\Statamic\StaticCaching\Cacher::class)->getUrls()->values()->map(fn ($url) => (string) parse_url($url, PHP_URL_PATH))->sort()->values()->all();
    }

    public function test_the_cacher_is_ours(): void
    {
        $this->assertInstanceOf(LanguageAwareApplicationCacher::class, app(\Statamic\StaticCaching\Cacher::class));
    }

    public function test_each_language_is_cached_under_its_own_address(): void
    {
        $this->get('/about')->assertOk();
        $this->get('/es/about')->assertOk();
        $this->get('/fr/about')->assertOk();

        $this->assertSame(['/about', '/es/about', '/fr/about'], $this->cachedUrls());
    }

    public function test_a_cached_spanish_page_is_never_served_for_the_english_address(): void
    {
        $this->get('/es/about')->assertSee('[es] About us', false);

        $this->get('/about')->assertSee('<h1>About us</h1>', false)->assertDontSee('[es]', false);
        $this->get('/es/about')->assertSee('[es] About us', false);
        $this->get('/about')->assertSee('<h1>About us</h1>', false);
    }

    public function test_the_second_visit_in_a_language_costs_no_translation_at_all(): void
    {
        $this->get('/es/about');
        $calls = $this->provider->batch_calls;
        $queries = 0;
        \Illuminate\Support\Facades\DB::listen(function () use (&$queries): void {
            ++$queries;
        });

        $this->get('/es/about')->assertSee('[es] About us', false);

        $this->assertSame($calls, $this->provider->batch_calls);
        $this->assertSame(0, $queries, 'A cached page must not touch the translation tables.');
    }

    public function test_the_query_string_is_part_of_the_address(): void
    {
        $this->get('/es/about?page=2')->assertOk();
        $this->get('/es/about')->assertOk();

        $this->assertContains('/es/about', $this->cachedUrls());
    }

    public function test_changing_the_source_page_invalidates_its_translated_copies(): void
    {
        $this->get('/about');
        $this->get('/es/about');
        $this->get('/fr/about');
        $this->assertCount(3, $this->cachedUrls());

        app(\Statamic\StaticCaching\Cacher::class)->invalidateUrl('/about');

        $this->assertSame([], $this->cachedUrls());
    }

    public function test_translated_copies_under_translated_slugs_are_invalidated_too(): void
    {
        $entry = $this->makeEntry('contact', 'Contact');
        $this->app->make(SlugIndexRepository::class)->put('entry', (string) $entry->id(), 'es', 'contacto', 'contact');

        $this->get('/contact');
        $this->get('/es/contacto');
        $this->assertSame(['/contact', '/es/contacto'], $this->cachedUrls());

        app(\Statamic\StaticCaching\Cacher::class)->invalidateUrl('/contact');

        $this->assertSame([], $this->cachedUrls());
    }

    public function test_correcting_a_translation_refreshes_only_that_language(): void
    {
        $this->get('/about');
        $this->get('/es/about');
        $this->get('/fr/about');

        $this->app->make(StaticPages::class)->flushLanguages(['es']);

        $this->assertSame(['/about', '/fr/about'], $this->cachedUrls());
    }

    public function test_a_correction_in_the_control_panel_shows_on_the_cached_page(): void
    {
        $this->get('/es/about')->assertSee('[es] About us', false);
        $id = (int) \Illuminate\Support\Facades\DB::table(\CloudCatch\StatamicTranslator\Database\Tables::translations() . ' as t')
            ->join(\CloudCatch\StatamicTranslator\Database\Tables::segments() . ' as s', 's.id', '=', 't.segment_id')
            ->where('s.source_text', 'About us')->value('t.id');

        $this->actAsSuper();
        $this->patchJson("/cp/translator/translations/{$id}", ['text' => 'Quiénes somos'])->assertOk();

        $this->get('/es/about')->assertSee('Quiénes somos', false);
    }

    public function test_flushing_everything_removes_every_language(): void
    {
        $this->get('/es/about');
        $this->get('/fr/about');

        $this->app->make(StaticPages::class)->flushLanguages();

        $this->assertSame([], $this->cachedUrls());
    }
}
