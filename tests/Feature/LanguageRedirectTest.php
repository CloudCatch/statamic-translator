<?php

declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Tests\Feature;

use CloudCatch\StatamicTranslator\Routing\LanguageRedirector;
use CloudCatch\StatamicTranslator\Support\Hooks;
use CloudCatch\StatamicTranslator\Tests\Support\Options;
use CloudCatch\StatamicTranslator\Tests\TestCase;
use Illuminate\Testing\TestResponse;

/**
 * A first-time visitor lands in the language their browser asks for.
 */
final class LanguageRedirectTest extends TestCase
{
    private const BROWSER = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.0 Safari/605.1.15';

    protected function setUp(): void
    {
        parent::setUp();

        $this->useMockProvider();
        $this->makeEntry('about', 'About us');
        $this->enable();
    }

    private function enable(array $extra = []): void
    {
        Options::set(array_merge(['source' => 'en', 'enabled' => ['es', 'fr'], 'auto_redirect' => true], $extra));
    }

    private function visit(string $uri, string $acceptLanguage = 'es-MX,es;q=0.9,en;q=0.5', array $headers = [], array $cookies = []): TestResponse
    {
        return $this->withHeaders(array_merge(['Accept-Language' => $acceptLanguage, 'User-Agent' => self::BROWSER], $headers))
            ->withUnencryptedCookies($cookies)
            ->get($uri);
    }

    public function test_it_is_off_by_default(): void
    {
        $this->enable(['auto_redirect' => false]);

        $this->visit('/about')->assertOk();
    }

    public function test_a_browser_asking_for_spanish_is_sent_to_spanish(): void
    {
        $response = $this->visit('/about');

        $response->assertStatus(302);
        $this->assertSame('http://localhost/es/about', $response->headers->get('Location'));
    }

    public function test_the_query_string_survives(): void
    {
        $this->assertSame('http://localhost/es/about?ref=mail', $this->visit('/about?ref=mail')->headers->get('Location'));
    }

    public function test_the_home_page_redirects_too(): void
    {
        $this->app['router']->get('/', fn () => 'home');

        $this->visit('/')->assertStatus(302);
    }

    public function test_a_regional_tag_finds_its_language(): void
    {
        $this->assertSame('http://localhost/fr/about', $this->visit('/about', 'fr-CA')->headers->get('Location'));
    }

    public function test_the_best_weighted_language_wins(): void
    {
        $this->assertSame('http://localhost/fr/about', $this->visit('/about', 'es;q=0.4,fr;q=0.8')->headers->get('Location'));
    }

    public function test_a_browser_preferring_the_source_language_stays_put(): void
    {
        $this->visit('/about', 'en-US,en;q=0.9,es;q=0.4')->assertOk();
    }

    public function test_a_language_the_site_does_not_serve_stays_put(): void
    {
        $this->visit('/about', 'de-DE,de;q=0.9')->assertOk();
    }

    public function test_no_header_stays_put(): void
    {
        $this->visit('/about', '')->assertOk();
    }

    public function test_the_cookie_beats_the_header(): void
    {
        $response = $this->visit('/about', 'es', [], [LanguageRedirector::COOKIE => 'fr']);

        $this->assertSame('http://localhost/fr/about', $response->headers->get('Location'));
    }

    public function test_a_visitor_who_chose_the_source_language_is_never_second_guessed(): void
    {
        $this->visit('/about', 'es', [], [LanguageRedirector::COOKIE => 'en'])->assertOk();
    }

    public function test_a_translated_page_never_redirects(): void
    {
        $this->visit('/es/about', 'fr')->assertOk();
    }

    public function test_a_crawler_sees_the_page_it_asked_for(): void
    {
        foreach (['Googlebot/2.1 (+http://www.google.com/bot.html)', 'curl/8.4.0', 'Mozilla/5.0 (compatible; bingbot/2.0)', ''] as $agent) {
            $this->visit('/about', 'es', ['User-Agent' => $agent])->assertOk();
        }
    }

    public function test_only_a_page_that_exists_is_a_destination(): void
    {
        $this->visit('/nothing-here')->assertNotFound();
    }

    public function test_a_page_a_rule_hides_in_that_language_is_not_a_destination(): void
    {
        $this->enable(['excluded_paths' => [[
            'operator' => 'START_WITH', 'value' => '/about', 'languages' => ['es'], 'behavior' => 'not_found', 'hide_switcher' => false,
        ]]]);

        $this->visit('/about')->assertOk();
    }

    public function test_a_form_post_is_never_redirected(): void
    {
        $this->withHeaders(['Accept-Language' => 'es', 'User-Agent' => self::BROWSER])->post('/about')->assertSuccessful();
    }

    public function test_an_ajax_request_is_never_redirected(): void
    {
        $this->visit('/about', 'es', ['X-Requested-With' => 'XMLHttpRequest'])->assertOk();
    }

    public function test_the_redirect_can_be_overridden(): void
    {
        Hooks::addFilter('translator_redirect_locale', fn () => '');

        $this->visit('/about')->assertOk();
    }

    // -- Remembering ------------------------------------------------------------------------

    public function test_reading_a_language_remembers_it(): void
    {
        $response = $this->visit('/es/about', 'en');

        $cookie = collect($response->headers->getCookies())->first(fn ($c) => $c->getName() === LanguageRedirector::COOKIE);

        $this->assertNotNull($cookie);
        $this->assertSame('es', $cookie->getValue());
        $this->assertFalse($cookie->isHttpOnly(), 'Browser script reads it.');
    }

    public function test_the_cookie_is_not_set_again_when_it_already_says_so(): void
    {
        $response = $this->visit('/es/about', 'en', [], [LanguageRedirector::COOKIE => 'es']);

        $this->assertNull(collect($response->headers->getCookies())->first(fn ($c) => $c->getName() === LanguageRedirector::COOKIE));
    }

    public function test_the_source_language_sets_no_cookie(): void
    {
        $this->enable(['auto_redirect' => false]);

        $response = $this->visit('/about');

        $this->assertNull(collect($response->headers->getCookies())->first(fn ($c) => $c->getName() === LanguageRedirector::COOKIE));
    }

    public function test_responses_vary_on_what_decides_them(): void
    {
        $vary = (string) $this->visit('/es/about', 'en')->headers->get('Vary');

        $this->assertStringContainsString('Accept-Language', $vary);
        $this->assertStringContainsString('Cookie', $vary);
    }

    public function test_without_redirection_nothing_varies_on_the_browser(): void
    {
        $this->enable(['auto_redirect' => false]);

        $this->assertStringNotContainsString('Accept-Language', (string) $this->visit('/about', 'es')->headers->get('Vary'));
    }
}
