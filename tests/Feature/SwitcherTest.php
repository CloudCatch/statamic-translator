<?php
declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Tests\Feature;

use Illuminate\Support\Facades\Blade;
use CloudCatch\StatamicTranslator\Database\SlugIndexRepository;
use CloudCatch\StatamicTranslator\Frontend\Switcher;
use CloudCatch\StatamicTranslator\Support\RequestContext;
use CloudCatch\StatamicTranslator\Tests\Support\Options;
use CloudCatch\StatamicTranslator\Tests\TestCase;

final class SwitcherTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->useMockProvider();
        $this->makeEntry('about', 'About us')->set('template', 'switcher')->save();
    }

    private function config(array $values = []): void
    {
        Options::set(array_merge(['source' => 'en', 'enabled' => ['es', 'fr']], $values));
    }

    public function test_the_tag_renders_a_navigation_landmark_with_a_link_per_language(): void
    {
        $response = $this->get('/about');

        $response->assertOk()
            ->assertSee('<nav class="translator-switcher translator-switcher--list notranslate"', false)
            ->assertSee('hreflang="en"', false)
            ->assertSee('<a href="http://localhost/es/about" hreflang="es" lang="es">', false)
            ->assertSee('<a href="http://localhost/fr/about" hreflang="fr" lang="fr">', false);
    }

    public function test_the_current_language_is_marked_for_screen_readers(): void
    {
        $this->get('/es/about')->assertSee('hreflang="es" lang="es" aria-current="true"', false);
    }

    public function test_languages_are_named_in_themselves_by_default(): void
    {
        $this->get('/about')->assertSee('Español', false)->assertSee('Français', false);
    }

    public function test_the_loop_tag_exposes_each_language(): void
    {
        $this->get('/es/about')
            ->assertSee('<li data-locale="en" data-current="no">', false)
            ->assertSee('<li data-locale="es" data-current="yes">', false)
            ->assertSee('<li data-locale="fr" data-current="no">', false);
    }

    public function test_the_locale_tags_describe_the_request(): void
    {
        $this->get('/es/about')->assertSee('es|es|ltr|en', false);
        $this->get('/about')->assertSee('<p id="where">en|en|ltr|en</p>', false);
    }

    public function test_the_url_tag_gives_this_page_in_another_language(): void
    {
        $this->get('/about')->assertSee('<a id="es-url" href="http://localhost/es/about">', false);
    }

    public function test_links_use_translated_slugs(): void
    {
        $entry = \Statamic\Facades\Entry::query()->where('slug', 'about')->first();
        $this->app->make(SlugIndexRepository::class)->put('entry', (string) $entry->id(), 'es', 'sobre-nosotros', 'about');

        $this->get('/about')->assertSee('http://localhost/es/sobre-nosotros', false);
        $this->get('/es/sobre-nosotros')->assertOk()->assertSee('aria-current="true"', false);
    }

    public function test_a_language_a_rule_hides_is_not_offered(): void
    {
        $this->config(['excluded_paths' => [[
            'operator' => 'START_WITH', 'value' => '/about', 'languages' => ['fr'], 'behavior' => 'not_found', 'hide_switcher' => false,
        ]]]);

        $this->get('/about')->assertSee('hreflang="es"', false)->assertDontSee('<a href="http://localhost/fr/about" hreflang', false);
    }

    public function test_a_rule_can_take_the_switcher_off_the_page(): void
    {
        $this->config(['excluded_paths' => [[
            'operator' => 'START_WITH', 'value' => '/about', 'languages' => [], 'behavior' => 'not_translated', 'hide_switcher' => true,
        ]]]);

        $this->get('/es/about')->assertOk()->assertDontSee('translator-switcher__list', false);
    }

    public function test_the_stylesheet_is_on_a_page_with_a_switcher_and_only_there(): void
    {
        $this->get('/about')->assertSee('<style id="translator-switcher-css">', false);

        $this->makeEntry('plain', 'Plain');
        $this->get('/plain')->assertDontSee('translator-switcher-css', false);
    }

    public function test_the_dropdown_layout_adds_its_script_and_a_details_element(): void
    {
        $this->makeEntry('plain', 'Plain');
        $this->config(['switcher_floating' => true, 'switcher_floating_layout' => 'dropdown']);

        $this->get('/plain')
            ->assertSee('<details class="translator-switcher__disclosure">', false)
            ->assertSee('<script id="translator-switcher-js">', false);
    }

    public function test_the_list_layout_needs_no_script(): void
    {
        $this->get('/about')->assertDontSee('translator-switcher-js', false);
    }

    // -- The corner switcher ---------------------------------------------------------------

    public function test_the_corner_switcher_appears_when_asked_for(): void
    {
        $this->makeEntry('plain', 'Plain');
        $this->config(['switcher_floating' => true, 'switcher_floating_position' => 'top_left']);

        $this->get('/plain')
            ->assertSee('class="translator-floating translator-floating--top-left"', false)
            ->assertSee('--translator-floating-offset:24px', false)
            ->assertSee('<style id="translator-switcher-css">', false);
    }

    public function test_the_corner_switcher_is_off_by_default(): void
    {
        $this->makeEntry('plain', 'Plain');

        $this->get('/plain')->assertDontSee('class="translator-floating', false);
    }

    public function test_the_corner_steps_aside_for_a_page_with_its_own_switcher(): void
    {
        $this->config(['switcher_floating' => true]);

        $this->get('/about')->assertDontSee('class="translator-floating', false);
    }

    public function test_the_corner_can_stay_even_so(): void
    {
        $this->config(['switcher_floating' => true, 'switcher_floating_only_when_alone' => false]);

        $this->get('/about')->assertSee('class="translator-floating', false);
    }

    public function test_a_phone_can_be_denied_the_corner(): void
    {
        $this->makeEntry('plain', 'Plain');
        $this->config(['switcher_floating' => true, 'switcher_floating_on_mobile' => false]);

        $this->get('/plain')->assertSee('translator-floating--desktop', false);
    }

    // -- Blade and the PHP API -------------------------------------------------------------

    public function test_the_blade_component_renders_the_same_switcher(): void
    {
        $this->app->make(RequestContext::class)->configure('en', ['es', 'fr']);
        $this->app->make(RequestContext::class)->setSourceUrl('http://localhost/about');

        $html = Blade::render('<x-translator-switcher layout="list" />');

        $this->assertStringContainsString('translator-switcher--list', $html);
        $this->assertStringContainsString('http://localhost/es/about', $html);
    }

    public function test_the_blade_component_takes_options(): void
    {
        $this->app->make(RequestContext::class)->configure('en', ['es']);
        $this->app->make(RequestContext::class)->setSourceUrl('http://localhost/about');

        $html = Blade::render('<x-translator-switcher labels="code" :hide-current="true" />');

        $this->assertStringContainsString('hreflang="es"', $html);
        $this->assertStringNotContainsString('hreflang="en"', $html);
    }

    public function test_the_php_api_lists_the_links(): void
    {
        $this->app->make(RequestContext::class)->configure('en', ['es', 'fr']);
        $this->app->make(RequestContext::class)->setSourceUrl('http://localhost/about');

        $links = $this->app->make(Switcher::class)->links();

        $this->assertSame(['en', 'es', 'fr'], array_column($links, 'locale'));
        $this->assertSame('http://localhost/about', $links[0]['url']);
        $this->assertSame('http://localhost/es/about', $links[1]['url']);
    }

    public function test_the_links_can_be_filtered(): void
    {
        \CloudCatch\StatamicTranslator\Support\Hooks::addFilter('translator_switcher_links', fn (array $links): array => array_slice($links, 0, 1));

        $this->app->make(RequestContext::class)->configure('en', ['es']);

        $this->assertCount(1, $this->app->make(Switcher::class)->links());
    }

    public function test_the_markup_can_be_replaced_outright(): void
    {
        \CloudCatch\StatamicTranslator\Support\Hooks::addFilter('translator_switcher_render', fn ($markup) => '<b>mine</b>');

        $this->get('/about')->assertSee('<b>mine</b>', false)->assertDontSee('translator-switcher--list', false);
    }

    // -- Flags -----------------------------------------------------------------------------

    public function test_flags_are_shown_when_asked_for(): void
    {
        $this->config(['switcher_flags' => 'on']);

        $this->get('/about')->assertSee('<img class="translator-switcher__flag translator-switcher__flag--rectangle" src="http://localhost/!/translator/flags/es.svg"', false);
    }

    public function test_a_flag_is_served_from_the_addon(): void
    {
        $response = $this->get('/!/translator/flags/es.svg');

        $response->assertOk()->assertHeader('Content-Type', 'image/svg+xml');
        $this->assertStringContainsString('immutable', (string) $response->headers->get('Cache-Control'));
    }

    public function test_a_flag_that_does_not_exist_is_a_404(): void
    {
        $this->get('/!/translator/flags/zz.svg')->assertNotFound();
        $this->get('/!/translator/flags/..%2f..%2fcomposer.json')->assertNotFound();
    }
}
