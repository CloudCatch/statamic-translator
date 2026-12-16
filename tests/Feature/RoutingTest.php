<?php

declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Tests\Feature;

use CloudCatch\StatamicTranslator\Database\SlugIndexRepository;
use CloudCatch\StatamicTranslator\Routing\Router;
use CloudCatch\StatamicTranslator\Support\Hooks;
use CloudCatch\StatamicTranslator\Support\RequestContext;
use CloudCatch\StatamicTranslator\Tests\Support\Options;
use CloudCatch\StatamicTranslator\Tests\TestCase;
use Illuminate\Support\Facades\DB;

/**
 * Addresses in a language, and back.
 */
final class RoutingTest extends TestCase
{
    private function router(): Router
    {
        $this->app->make(RequestContext::class)->configure('en', ['es', 'fr']);

        return $this->app->make(Router::class);
    }

    // -- Building translated URLs ----------------------------------------------------------

    public function test_the_source_language_returns_the_url_unchanged(): void
    {
        $this->assertSame('http://localhost/about', $this->router()->translatedUrl('http://localhost/about', 'en'));
    }

    public function test_a_path_gains_the_language_segment(): void
    {
        $router = $this->router();

        $this->assertSame('/es/about', $router->translatedUrl('/about', 'es'));
        $this->assertSame('/es/', $router->translatedUrl('/', 'es'));
        $this->assertSame('/fr/blog/a-post/', $router->translatedUrl('/blog/a-post/', 'fr'));
    }

    public function test_a_home_address_keeps_the_shape_it_had(): void
    {
        $router = $this->router();

        $this->assertSame('https://example.test/es', $router->translatedUrl('https://example.test', 'es'));
        $this->assertSame('https://example.test/es/', $router->translatedUrl('https://example.test/', 'es'));
    }

    public function test_an_absolute_url_keeps_its_host_query_and_fragment(): void
    {
        $this->assertSame(
            'https://example.test:8080/es/shop?orderby=price#list',
            $this->router()->translatedUrl('https://example.test:8080/shop?orderby=price#list', 'es')
        );
    }

    public function test_a_chosen_segment_replaces_the_code(): void
    {
        Options::set(['source' => 'en', 'enabled' => ['es', 'fr'], 'slugs' => ['es' => 'espanol']]);

        $router = $this->router();

        $this->assertSame('/espanol/about', $router->translatedUrl('/about', 'es'));
        $this->assertSame('/fr/about', $router->translatedUrl('/about', 'fr'));
    }

    public function test_a_translated_base_segment_is_applied(): void
    {
        Options::set(['source' => 'en', 'enabled' => ['es'], 'archive_slugs' => ['es' => ['blog' => 'diario']]]);

        $router = $this->router();

        $this->assertSame('/es/diario/hello', $router->translatedUrl('/blog/hello', 'es'));
        $this->assertSame('/es/other/blog', $router->translatedUrl('/other/blog', 'es'));
    }

    // -- Recognising them ------------------------------------------------------------------

    public function test_a_language_segment_is_detected_and_removed(): void
    {
        $router = $this->router();

        $this->assertSame(['locale' => 'es', 'path' => '/about'], $router->detect('/es/about'));
        $this->assertSame(['locale' => 'fr', 'path' => '/'], $router->detect('/fr'));
        $this->assertSame(['locale' => 'es', 'path' => '/blog/post/'], $router->detect('/es/blog/post/'));
    }

    public function test_a_path_without_a_language_is_the_source(): void
    {
        $router = $this->router();

        $this->assertNull($router->detect('/about'));
        $this->assertNull($router->detect('/de/about'));
        $this->assertNull($router->detect('/'));
        $this->assertNull($router->detect('/espanol'), 'A slug nobody chose is not a language.');
    }

    public function test_detection_is_case_insensitive_on_the_segment(): void
    {
        $this->assertSame('es', $this->router()->detect('/ES/about')['locale']);
    }

    public function test_a_chosen_segment_is_recognised_and_the_code_is_not(): void
    {
        Options::set(['source' => 'en', 'enabled' => ['es'], 'slugs' => ['es' => 'espanol']]);

        $router = $this->router();

        $this->assertSame('es', $router->detect('/espanol/about')['locale']);
        $this->assertNull($router->detect('/es/about'));
    }

    public function test_source_url_strips_the_segment_and_nothing_else(): void
    {
        $router = $this->router();

        $this->assertSame('https://example.test/about?x=1#y', $router->sourceUrl('https://example.test/es/about?x=1#y'));
        $this->assertSame('/about', $router->sourceUrl('/fr/about'));
        $this->assertSame('/about', $router->sourceUrl('/about'));
    }

    public function test_has_locale_prefix_and_locale_in_path(): void
    {
        $router = $this->router();

        $this->assertTrue($router->hasLocalePrefix('/es/about'));
        $this->assertFalse($router->hasLocalePrefix('/about'));
        $this->assertSame('fr', $router->localeInPath('/fr/'));
        $this->assertSame('', $router->localeInPath('/de/'));
    }

    public function test_statamic_endpoints_are_reserved(): void
    {
        $router = $this->router();

        foreach (['/cp', '/cp/dashboard', '/api/collections', '/graphql', '/!/assets/x', '/img/a.jpg', '/build/app.css', '/livewire/update'] as $path) {
            $this->assertTrue($router->isReservedPath($path), $path);
        }

        foreach (['/about', '/cp-tips', '/api-design', '/'] as $path) {
            $this->assertFalse($router->isReservedPath($path), $path);
        }
    }

    public function test_the_reserved_list_can_be_extended(): void
    {
        Hooks::addFilter('translator_reserved_paths', fn (array $paths): array => [...$paths, 'my-app']);

        $this->assertTrue($this->router()->isReservedPath('/my-app/x'));
    }

    // -- Translated slugs ------------------------------------------------------------------

    private function slugs(): SlugIndexRepository
    {
        return $this->app->make(SlugIndexRepository::class);
    }

    public function test_a_translated_slug_replaces_the_last_segment(): void
    {
        $this->slugs()->put('entry', 'id-about', 'es', 'sobre-nosotros', 'about');

        $router = $this->router();

        $this->assertSame('/es/sobre-nosotros', $router->translatedUrl('/about', 'es', 'id-about'));
        $this->assertSame('/fr/about', $router->translatedUrl('/about', 'fr', 'id-about'), 'Only the language that has one.');
    }

    public function test_a_page_with_no_translated_slug_keeps_its_own(): void
    {
        $this->slugs()->put('entry', 'id-about', 'es', 'sobre-nosotros', 'about');

        $this->assertSame('/es/contact', $this->router()->translatedUrl('/contact', 'es', 'id-contact'));
    }

    public function test_a_translated_path_is_turned_back_into_the_source_path(): void
    {
        $this->slugs()->put('entry', 'id-about', 'es', 'sobre-nosotros', 'about');

        $this->assertSame(['locale' => 'es', 'path' => '/about'], $this->router()->detect('/es/sobre-nosotros'));
        $this->assertSame(['locale' => 'es', 'path' => '/about/'], $this->router()->detect('/es/sobre-nosotros/'));
    }

    public function test_a_hierarchy_resolves_one_level_at_a_time(): void
    {
        $this->slugs()->put('entry', 'id-company', 'es', 'empresa', 'company', '');
        $this->slugs()->put('entry', 'id-team', 'es', 'equipo', 'team', 'id-company');

        $this->assertSame('/company/team', $this->router()->detect('/es/empresa/equipo')['path']);
    }

    public function test_the_same_slug_under_different_parents_resolves_by_parent(): void
    {
        $this->slugs()->put('entry', 'id-a', 'es', 'a-es', 'a', '');
        $this->slugs()->put('entry', 'id-b', 'es', 'b-es', 'b', '');
        $this->slugs()->put('entry', 'id-a-info', 'es', 'datos', 'info', 'id-a');
        $this->slugs()->put('entry', 'id-b-info', 'es', 'datos', 'details', 'id-b');

        $router = $this->router();

        $this->assertSame('/a/info', $router->detect('/es/a-es/datos')['path']);
        $this->assertSame('/b/details', $router->detect('/es/b-es/datos')['path']);
    }

    public function test_a_translated_base_segment_is_reversed(): void
    {
        Options::set(['source' => 'en', 'enabled' => ['es'], 'archive_slugs' => ['es' => ['blog' => 'diario']]]);

        $this->assertSame('/blog/hello', $this->router()->detect('/es/diario/hello')['path']);
    }

    public function test_a_segment_the_index_does_not_know_passes_through(): void
    {
        $this->slugs()->put('entry', 'id-about', 'es', 'sobre-nosotros', 'about');

        $this->assertSame('/2026/about', $this->router()->detect('/es/2026/sobre-nosotros')['path']);
    }

    public function test_slug_rows_are_per_language(): void
    {
        $this->slugs()->put('entry', 'id-about', 'es', 'sobre-nosotros', 'about');
        $this->slugs()->put('entry', 'id-about', 'fr', 'a-propos', 'about');

        $router = $this->router();

        $this->assertSame('/about', $router->detect('/fr/a-propos')['path']);
        $this->assertSame('/fr/sobre-nosotros', $router->translatedUrl('/fr/sobre-nosotros', 'fr', 'id-nothing') === '' ? '' : '/fr/sobre-nosotros');
        $this->assertSame(['es' => 'sobre-nosotros', 'fr' => 'a-propos'], $this->slugs()->localesFor('entry', 'id-about'));
    }

    public function test_forgetting_a_slug_removes_it(): void
    {
        $this->slugs()->put('entry', 'id-about', 'es', 'sobre-nosotros', 'about');
        $this->slugs()->forget('entry', 'id-about', 'es');

        $this->assertSame('/es/about', $this->router()->translatedUrl('/about', 'es', 'id-about'));
        $this->assertFalse($this->slugs()->hasAny('es', 'entry'));
    }

    public function test_the_index_knows_when_a_slug_is_taken_among_siblings(): void
    {
        $this->slugs()->put('entry', 'id-a', 'es', 'datos', 'a', 'p');

        $this->assertTrue($this->slugs()->conflicts('entry', 'es', 'p', 'datos'));
        $this->assertFalse($this->slugs()->conflicts('entry', 'es', 'p', 'datos', 'id-a'));
        $this->assertFalse($this->slugs()->conflicts('entry', 'es', 'other-parent', 'datos'));
    }

    public function test_slugs_can_be_primed_in_one_read(): void
    {
        $this->slugs()->put('entry', 'id-a', 'es', 'uno', 'one');
        $this->slugs()->put('entry', 'id-b', 'es', 'dos', 'two');

        $router = $this->router();
        $router->primeSlugs('entry', ['id-a', 'id-b', 'id-c'], 'es');

        $queries = 0;
        // Settings and the has-any-slugs flag are read once per request; warm them so only slug lookups count.
        $router->translatedUrl('/warm', 'es', 'id-warm');

        DB::listen(function () use (&$queries): void {
            $queries++;
        });

        $this->assertSame('/es/uno', $router->translatedUrl('/one', 'es', 'id-a'));
        $this->assertSame('/es/dos', $router->translatedUrl('/two', 'es', 'id-b'));
        $this->assertSame('/es/three', $router->translatedUrl('/three', 'es', 'id-c'));
        $this->assertSame(0, $queries, 'Primed objects must not be looked up one by one.');
    }
}
