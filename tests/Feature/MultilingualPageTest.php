<?php

declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Tests\Feature;

use CloudCatch\StatamicTranslator\Database\SlugIndexRepository;
use CloudCatch\StatamicTranslator\Http\Middleware\TranslateResponse;
use CloudCatch\StatamicTranslator\SEO\SeoManager;
use CloudCatch\StatamicTranslator\Support\Hooks;
use CloudCatch\StatamicTranslator\Support\RequestContext;
use CloudCatch\StatamicTranslator\Tests\Support\MockProvider;
use CloudCatch\StatamicTranslator\Tests\Support\Options;
use CloudCatch\StatamicTranslator\Tests\TestCase;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * A real Statamic page, through the real frontend, in other languages.
 */
final class MultilingualPageTest extends TestCase
{
    private MockProvider $provider;

    protected function setUp(): void
    {
        parent::setUp();

        $this->provider = $this->useMockProvider();
        $this->makeEntry('about', 'About us');
    }

    private function config(array $values = []): void
    {
        Options::set(array_merge(['source' => 'en', 'enabled' => ['es', 'fr']], $values));
    }

    // -- The page itself -------------------------------------------------------------------

    public function test_the_source_page_renders_normally(): void
    {
        $this->get('/about')->assertOk()->assertSee('<h1>About us</h1>', false);

        $this->assertSame(0, $this->provider->batch_calls);
    }

    public function test_a_prefixed_page_is_translated_through_the_real_frontend(): void
    {
        $this->get('/es/about')
            ->assertOk()
            ->assertSee('<h1>[es] About us</h1>', false)
            ->assertHeader('Content-Language', 'es');
    }

    public function test_a_page_that_does_not_exist_is_a_404_in_the_language_asked_for(): void
    {
        $this->get('/es/nothing-here')->assertNotFound();
    }

    // -- Head signals ----------------------------------------------------------------------

    public function test_the_html_element_names_the_language_and_direction(): void
    {
        $this->get('/es/about')->assertSee('<html lang="es" dir="ltr" translate="no">', false);
    }

    public function test_a_right_to_left_language_gets_its_direction(): void
    {
        $this->config(['enabled' => ['ar']]);

        $this->get('/ar/about')->assertSee('lang="ar"', false)->assertSee('dir="rtl"', false);
    }

    public function test_translated_pages_opt_out_of_browser_translation(): void
    {
        $this->get('/es/about')
            ->assertSee('<meta name="google" content="notranslate" />', false)
            ->assertSee('translate="no"', false);
    }

    public function test_the_opt_out_can_be_turned_off(): void
    {
        Hooks::addFilter('translator_disable_browser_translation', fn () => false);

        $this->get('/es/about')->assertDontSee('notranslate', false)->assertDontSee('translate="no"', false);
    }

    public function test_the_source_page_is_left_alone_except_for_its_alternates(): void
    {
        $this->get('/about')
            ->assertSee('<html lang="en">', false)
            ->assertDontSee('translate="no"', false)
            ->assertDontSee('notranslate', false);
    }

    public function test_every_language_is_advertised_as_an_alternate_from_every_page(): void
    {
        foreach (['/about', '/es/about', '/fr/about'] as $path) {
            $response = $this->get($path);

            $response->assertSee('<link rel="alternate" hreflang="en" href="http://localhost/about" />', false);
            $response->assertSee('<link rel="alternate" hreflang="es" href="http://localhost/es/about" />', false);
            $response->assertSee('<link rel="alternate" hreflang="fr" href="http://localhost/fr/about" />', false);
            $response->assertSee('<link rel="alternate" hreflang="x-default" href="http://localhost/about" />', false);
        }
    }

    public function test_alternates_use_translated_slugs(): void
    {
        $entry = $this->makeEntry('contact', 'Contact');
        $this->app->make(SlugIndexRepository::class)->put('entry', (string) $entry->id(), 'es', 'contacto', 'contact');

        $this->get('/contact')
            ->assertSee('hreflang="es" href="http://localhost/es/contacto"', false)
            ->assertSee('hreflang="fr" href="http://localhost/fr/contact"', false);
    }

    public function test_a_page_that_already_has_alternates_keeps_its_own(): void
    {
        $this->app['view']->addLocation(__DIR__.'/../__fixtures__/views');
        $this->app->make('view')->share('x', 1);

        Hooks::addFilter('translator_should_translate_request', fn ($yes) => $yes);

        // Route with its own hreflang in the head.
        $this->app['router']->get('/own-alternates', fn () => response(
            '<html><head><title>T</title><link rel="alternate" hreflang="de" href="http://x.test/de" /></head><body>x</body></html>',
            200,
            ['Content-Type' => 'text/html']
        ));

        // Routes added after boot lose to Statamic's catch-all, so assert on the processor directly.
        $html = '<html><head><title>T</title><link rel="alternate" hreflang="de" href="http://x.test/de" /></head><body>x</body></html>';
        $out = $this->app->make(SeoManager::class)->apply($html);

        $this->assertSame(1, substr_count($out, 'hreflang='));
    }

    public function test_a_control_panel_on_a_custom_route_is_never_translated(): void
    {
        $ignored = new \ReflectionMethod(TranslateResponse::class, 'isIgnoredPath');
        $middleware = $this->app->make(TranslateResponse::class);

        $this->assertFalse($ignored->invoke($middleware, Request::create('/backstage/dashboard')));

        config()->set('statamic.cp.route', 'backstage');

        $this->assertTrue($ignored->invoke($middleware, Request::create('/backstage')));
        $this->assertTrue($ignored->invoke($middleware, Request::create('/backstage/dashboard')));
        $this->assertFalse($ignored->invoke($middleware, Request::create('/backstagepass')));
    }

    public function test_a_fragment_without_a_head_is_not_touched(): void
    {
        $fragment = '<div>Hello</div>';

        $this->assertSame($fragment, $this->app->make(SeoManager::class)->apply($fragment));
    }

    // -- Links -----------------------------------------------------------------------------

    public function test_links_stay_inside_the_language_but_endpoints_do_not(): void
    {
        $this->get('/es/about')
            ->assertSee('<a href="/es/">', false)
            ->assertSee('<a href="/es/about">', false)
            ->assertSee('<a href="/cp/dashboard">', false)
            ->assertDontSee('href="/about"', false);
    }

    public function test_the_canonical_link_names_the_translated_page(): void
    {
        $this->get('/es/about')->assertSee('<link rel="canonical" href="http://localhost/es/about">', false);
    }

    // -- Chosen segments, renamed segments -------------------------------------------------

    public function test_a_chosen_segment_serves_the_page(): void
    {
        $this->config(['slugs' => ['es' => 'espanol']]);

        $this->get('/espanol/about')->assertOk()->assertSee('[es] About us', false)->assertSee('href="/espanol/about"', false);
    }

    public function test_the_old_segment_goes_to_the_new_one_permanently(): void
    {
        $this->config(['slugs' => ['es' => 'espanol']]);

        $response = $this->get('/es/about?ref=1');

        $response->assertStatus(301);
        $this->assertSame('http://localhost/espanol/about?ref=1', $response->headers->get('Location'));
    }

    // -- Translated slugs ------------------------------------------------------------------

    public function test_a_translated_slug_serves_the_page(): void
    {
        $entry = $this->makeEntry('contact', 'Contact');
        $this->app->make(SlugIndexRepository::class)->put('entry', (string) $entry->id(), 'es', 'contacto', 'contact');

        $this->get('/es/contacto')->assertOk()->assertSee('<h1>[es] Contact</h1>', false);
    }

    public function test_the_source_slug_under_a_language_is_sent_to_the_translated_one(): void
    {
        $entry = $this->makeEntry('contact', 'Contact');
        $this->app->make(SlugIndexRepository::class)->put('entry', (string) $entry->id(), 'es', 'contacto', 'contact');

        $response = $this->get('/es/contact');

        $response->assertStatus(301);
        $this->assertSame('http://localhost/es/contacto', $response->headers->get('Location'));
    }

    public function test_links_to_a_page_use_its_translated_slug(): void
    {
        $entry = $this->makeEntry('pricing', 'Pricing');
        $this->app->make(SlugIndexRepository::class)->put('entry', (string) $entry->id(), 'es', 'precios', 'pricing');

        $this->get('/es/about')->assertSee('<a href="/es/precios">pricing guide</a>', false);
    }

    // -- Exclusion rules -------------------------------------------------------------------

    private function rule(string $behavior, array $extra = []): void
    {
        $this->config(['excluded_paths' => [array_merge([
            'operator' => 'START_WITH', 'value' => '/about', 'languages' => [], 'behavior' => $behavior, 'hide_switcher' => false,
        ], $extra)]]);
    }

    public function test_a_not_found_rule_answers_as_though_the_page_is_missing(): void
    {
        $this->rule('not_found');

        $this->get('/es/about')->assertNotFound();
        $this->get('/about')->assertOk();
        $this->assertSame(0, $this->provider->batch_calls);
    }

    public function test_a_redirect_rule_sends_the_visitor_to_the_source_page(): void
    {
        $this->rule('redirect');

        $response = $this->get('/es/about');

        $response->assertStatus(302);
        $this->assertSame('http://localhost/about', $response->headers->get('Location'));
    }

    public function test_a_not_translated_rule_serves_source_text_and_says_so(): void
    {
        $this->rule('not_translated');

        $this->get('/es/about')
            ->assertOk()
            ->assertSee('<h1>About us</h1>', false)
            ->assertSee('<html lang="en" dir="ltr">', false)
            ->assertDontSee('translate="no"', false);

        $this->assertSame(0, $this->provider->batch_calls);
    }

    public function test_a_rule_for_one_language_leaves_the_others_translated(): void
    {
        $this->rule('not_found', ['languages' => ['fr']]);

        $this->get('/fr/about')->assertNotFound();
        $this->get('/es/about')->assertOk()->assertSee('[es] About us', false);
    }

    public function test_a_language_a_rule_hides_is_left_out_of_the_alternates(): void
    {
        $this->rule('not_found', ['languages' => ['fr']]);

        $this->get('/about')
            ->assertSee('hreflang="es"', false)
            ->assertDontSee('hreflang="fr"', false);
    }

    public function test_a_language_a_rule_only_leaves_untranslated_is_still_advertised(): void
    {
        $this->rule('not_translated', ['languages' => ['fr']]);

        $this->get('/about')->assertSee('hreflang="fr"', false);
    }

    // -- Redirects the page makes itself ---------------------------------------------------

    public function test_a_redirect_the_page_makes_stays_inside_the_language(): void
    {
        $this->app['router']->get('/es-less', fn () => redirect('/about'));

        // Statamic's catch-all would win for a route added now, so exercise the rule directly.
        $response = new RedirectResponse('http://localhost/thanks');

        $middleware = $this->app->make(TranslateResponse::class);
        $this->app->make(RequestContext::class)->configure('en', ['es', 'fr']);
        $this->app->make(RequestContext::class)->setCurrentLocale('es');

        $method = new \ReflectionMethod($middleware, 'keepLanguageOnRedirect');
        $out = $method->invoke($middleware, $response);

        $this->assertSame('http://localhost/es/thanks', $out->headers->get('Location'));
    }

    public function test_an_external_redirect_is_left_alone(): void
    {
        $response = new RedirectResponse('https://elsewhere.test/pay');

        $middleware = $this->app->make(TranslateResponse::class);
        $this->app->make(RequestContext::class)->configure('en', ['es']);
        $this->app->make(RequestContext::class)->setCurrentLocale('es');

        $out = (new \ReflectionMethod($middleware, 'keepLanguageOnRedirect'))->invoke($middleware, $response);

        $this->assertSame('https://elsewhere.test/pay', $out->headers->get('Location'));
    }
}
