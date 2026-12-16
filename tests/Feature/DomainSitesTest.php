<?php

declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Tests\Feature;

use CloudCatch\StatamicTranslator\Database\PageModeRepository;
use CloudCatch\StatamicTranslator\Routing\LanguageRedirector;
use CloudCatch\StatamicTranslator\Routing\Router;
use CloudCatch\StatamicTranslator\Tests\Support\Options;
use CloudCatch\StatamicTranslator\Tests\TestCase;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry;
use Statamic\Facades\Site;

/**
 * A language that lives on a domain of its own, next to the languages translated under a prefix.
 */
final class DomainSitesTest extends TestCase
{
    private \Statamic\Contracts\Entries\Entry $about;

    protected function setUp(): void
    {
        parent::setUp();

        $this->useMockProvider();

        Site::setSites([
            'en' => ['name' => 'English', 'locale' => 'en_US', 'url' => 'http://localhost'],
            'es' => ['name' => 'Spanish', 'locale' => 'es_ES', 'url' => 'http://es.example.test'],
        ]);

        Collection::make('pages')->routes(['en' => '/{slug}', 'es' => '/{slug}'])->sites(['en', 'es'])->save();

        $this->about = Entry::make()->collection('pages')->locale('en')->slug('about')->data(['title' => 'About us'])->published(true);
        $this->about->save();

        $this->about->makeLocalization('es')->slug('sobre')->data(['title' => 'Sobre nosotros'])->published(true)->save();

        Options::set(['source' => 'en', 'enabled' => ['es', 'fr']]);
        app(PageModeRepository::class)->setMode('entry', (string) $this->about->id(), 'es', PageModeRepository::CUSTOM);
    }

    public function test_the_page_on_the_domain_is_served_as_written(): void
    {
        $this->get('http://es.example.test/sobre')->assertOk()->assertSee('Sobre nosotros', false)->assertDontSee('[es]', false);
    }

    public function test_it_knows_it_is_spanish_and_lists_every_alternate(): void
    {
        $html = $this->get('http://es.example.test/sobre')->assertOk()->getContent();

        $this->assertMatchesRegularExpression('/<html[^>]*lang="es/', $html);
        $this->assertStringContainsString('hreflang="en" href="http://localhost/about"', $html);
        $this->assertStringContainsString('hreflang="es" href="http://es.example.test/sobre"', $html);
        $this->assertStringContainsString('hreflang="fr" href="http://localhost/fr/about"', $html);
    }

    public function test_the_source_page_points_at_the_domain(): void
    {
        $html = $this->get('http://localhost/about')->assertOk()->getContent();

        $this->assertStringContainsString('hreflang="es" href="http://es.example.test/sobre"', $html);
        $this->assertStringContainsString('hreflang="fr" href="http://localhost/fr/about"', $html);
    }

    public function test_links_on_a_page_of_its_own_are_left_as_written(): void
    {
        $this->get('http://es.example.test/sobre')->assertOk()->assertSee('href="/pricing"', false);
    }

    public function test_a_link_to_another_domain_carries_the_choice(): void
    {
        $router = app(Router::class);

        $this->assertSame('http://es.example.test/sobre?translator_lang=es', $router->withChoice('http://es.example.test/sobre', 'es'));
        $this->assertSame('http://localhost/about', $router->withChoice('http://localhost/about', 'en'));
    }

    public function test_a_choice_that_arrives_becomes_a_cookie_and_goes_away(): void
    {
        $response = $this->get('http://localhost/about?translator_lang=en&ref=mail');

        $response->assertRedirect('http://localhost/about?ref=mail');
        $this->assertSame('en', $response->getCookie(LanguageRedirector::COOKIE, false)?->getValue());
    }

    public function test_a_nonsense_choice_is_dropped_without_a_cookie(): void
    {
        $response = $this->get('http://localhost/about?translator_lang=xx');

        $response->assertRedirect('http://localhost/about');
        $this->assertNull($response->getCookie(LanguageRedirector::COOKIE, false));
    }

    public function test_the_prefix_still_translates_the_other_languages(): void
    {
        $this->get('http://localhost/fr/about')->assertOk()->assertSee('[fr] About us', false);
    }

    public function test_a_first_time_visitor_is_sent_to_the_domain_of_their_language(): void
    {
        Options::set(['source' => 'en', 'enabled' => ['es', 'fr'], 'auto_redirect' => true]);

        $this->withHeaders(['Accept-Language' => 'es-MX,es;q=0.9', 'User-Agent' => 'Mozilla/5.0 Safari/605.1.15'])
            ->get('http://localhost/about')
            ->assertRedirect('http://es.example.test/sobre');
    }

    public function test_someone_who_chose_english_stays_on_english(): void
    {
        Options::set(['source' => 'en', 'enabled' => ['es', 'fr'], 'auto_redirect' => true]);

        $this->withHeaders(['Accept-Language' => 'es-MX,es;q=0.9', 'User-Agent' => 'Mozilla/5.0 Safari/605.1.15'])
            ->withUnencryptedCookies([LanguageRedirector::COOKIE => 'en'])
            ->get('http://localhost/about')
            ->assertOk();
    }

    public function test_a_page_left_on_automatic_translation_shows_the_translated_original(): void
    {
        app(PageModeRepository::class)->setMode('entry', (string) $this->about->id(), 'es', PageModeRepository::AUTO);

        $html = $this->get('http://es.example.test/sobre')->assertOk()->getContent();

        $this->assertStringContainsString('[es] About us', $html);
        $this->assertStringNotContainsString('Sobre nosotros', $html);
        $this->assertMatchesRegularExpression('/<html[^>]*lang="es/', $html);
    }

    public function test_a_page_set_to_the_original_text_stays_in_it(): void
    {
        app(PageModeRepository::class)->setMode('entry', (string) $this->about->id(), 'es', PageModeRepository::SOURCE);

        $this->get('http://es.example.test/sobre')->assertOk()->assertSee('About us', false)->assertDontSee('[es]', false);
    }

    public function test_a_page_hidden_in_the_language_is_not_found_on_its_domain(): void
    {
        app(PageModeRepository::class)->setMode('entry', (string) $this->about->id(), 'es', PageModeRepository::DISABLED);

        $this->get('http://es.example.test/sobre')->assertNotFound();
    }

    public function test_marked_template_text_is_translated_on_a_domain_page_written_by_hand(): void
    {
        $this->about->set('template', 'hybrid')->save();
        $this->about->in('es')->set('template', 'hybrid')->save();

        $html = $this->get('http://es.example.test/sobre')->assertOk()->getContent();

        $this->assertStringContainsString('Sobre nosotros', $html);
        $this->assertStringContainsString('[es] Read our guide today.', $html);
        $this->assertStringContainsString('Fixed footer text.', $html);
        $this->assertStringNotContainsString('[es] Fixed', $html);
    }
}
