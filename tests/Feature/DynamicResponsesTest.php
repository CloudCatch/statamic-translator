<?php

declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Tests\Feature;

use CloudCatch\StatamicTranslator\Tests\Support\Options;
use CloudCatch\StatamicTranslator\Tests\TestCase;
use CloudCatch\StatamicTranslator\Translation\TranslationService;

/**
 * JSON an API or script fetches is read in the language of the page that asked.
 */
final class DynamicResponsesTest extends TestCase
{
    protected function defineRoutes($router): void
    {
        $router->get('/feed/things', fn () => response()->json([
            'data' => [[
                'title' => 'Hello world',
                'slug' => 'hello-world',
                'status' => 'published',
                'url' => '/about',
                'author' => ['name' => 'Bill Smith'],
                'content' => '<p>Some copy</p>',
            ]],
        ]));
        $router->post('/graphql', fn () => response()->json(['data' => ['entry' => ['title' => 'Hello world']]]));
        $router->post('/feed/things', fn () => response()->json(['title' => 'Hello world']));
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->useMockProvider();
        $this->makeEntry('about', 'About us');

        Options::set(['source' => 'en', 'enabled' => ['es', 'fr'], 'dynamic' => true]);
    }

    private function warm(): void
    {
        // Memory is filled by rendering, so the JSON can be answered without a provider.
        $service = app(TranslationService::class);
        $service->translateStrings(['Hello world'], 'es');
        $service->translateHtml('<p>Some copy</p>', 'es');
    }

    public function test_it_is_off_by_default(): void
    {
        Options::set(['dynamic' => false]);

        $this->withHeaders(['X-Translator-Locale' => 'es'])->getJson('/feed/things')->assertJsonPath('data.0.title', 'Hello world');
    }

    public function test_the_header_names_the_language(): void
    {
        $this->warm();

        $response = $this->withHeaders(['X-Translator-Locale' => 'es'])->getJson('/feed/things');

        $response->assertJsonPath('data.0.title', '[es] Hello world');
        $response->assertJsonPath('data.0.content', '<p>[es] Some copy</p>');
        $response->assertJsonPath('data.0.url', '/es/about');
        $response->assertHeader('Content-Language', 'es');
    }

    public function test_data_keys_and_people_are_left_alone(): void
    {
        $this->warm();

        $response = $this->withHeaders(['X-Translator-Locale' => 'es'])->getJson('/feed/things');

        $response->assertJsonPath('data.0.slug', 'hello-world');
        $response->assertJsonPath('data.0.status', 'published');
        $response->assertJsonPath('data.0.author.name', 'Bill Smith');
    }

    public function test_the_referring_page_names_the_language(): void
    {
        $this->warm();

        $this->withHeaders(['Referer' => 'http://localhost/es/about'])->getJson('/feed/things')
            ->assertJsonPath('data.0.title', '[es] Hello world');
    }

    public function test_a_foreign_referer_says_nothing(): void
    {
        $this->warm();

        $this->withHeaders(['Referer' => 'http://elsewhere.test/es/about'])->getJson('/feed/things')
            ->assertJsonPath('data.0.title', 'Hello world');
    }

    public function test_the_source_language_is_untouched(): void
    {
        $this->warm();

        $this->withHeaders(['X-Translator-Locale' => 'en'])->getJson('/feed/things')->assertJsonPath('data.0.title', 'Hello world');
    }

    public function test_the_response_varies_on_what_names_the_language(): void
    {
        $this->warm();

        $vary = (string) $this->getJson('/feed/things')->headers->get('Vary');

        $this->assertStringContainsString('X-Translator-Locale', $vary);
        $this->assertStringContainsString('Referer', $vary);
    }

    public function test_it_never_spends_a_provider(): void
    {
        $provider = $this->useMockProvider();

        $this->withHeaders(['X-Translator-Locale' => 'fr'])->getJson('/feed/things')->assertJsonPath('data.0.title', 'Hello world');

        $this->assertSame(0, $provider->calls ?? 0);
    }

    public function test_graphql_queries_are_translated(): void
    {
        $this->warm();

        $this->withHeaders(['X-Translator-Locale' => 'es'])->postJson('/graphql', ['query' => '{ entry { title } }'])
            ->assertJsonPath('data.entry.title', '[es] Hello world');
    }

    public function test_other_writes_are_not(): void
    {
        $this->warm();

        $this->withHeaders(['X-Translator-Locale' => 'es'])->postJson('/feed/things')->assertJsonPath('title', 'Hello world');
    }

    public function test_signed_in_users_get_the_source(): void
    {
        $this->warm();
        $this->actAsSuper();

        $this->withHeaders(['X-Translator-Locale' => 'es'])->getJson('/feed/things')->assertJsonPath('data.0.title', 'Hello world');
    }
}
