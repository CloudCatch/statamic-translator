<?php

declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Tests\Feature;

use CloudCatch\StatamicTranslator\Database\SlugIndexRepository;
use CloudCatch\StatamicTranslator\HTML\LinkRewriter;
use CloudCatch\StatamicTranslator\Language\LanguageConfigRepository;
use CloudCatch\StatamicTranslator\Routing\Router;
use CloudCatch\StatamicTranslator\Routing\SubjectResolver;
use CloudCatch\StatamicTranslator\Support\Hooks;
use CloudCatch\StatamicTranslator\Support\MetricsCollector;
use CloudCatch\StatamicTranslator\Support\RequestContext;
use CloudCatch\StatamicTranslator\Tests\Support\Options;
use CloudCatch\StatamicTranslator\Tests\TestCase;

/**
 * Internal links keep the visitor inside the language they are reading.
 *
 * @covers \CloudCatch\StatamicTranslator\HTML\LinkRewriter
 */
final class LinkRewriterTest extends TestCase
{
    private RequestContext $context;

    private MetricsCollector $metrics;

    private LinkRewriter $rewriter;

    protected function setUp(): void
    {
        parent::setUp();
        Hooks::flush();

        Options::set([
            'source' => 'en',
            'enabled' => ['es', 'fr'],
        ]);

        $this->context = new RequestContext;
        $this->context->configure('en', ['es', 'fr']);
        $this->context->setCurrentLocale('es');

        $this->metrics = new MetricsCollector;
        $this->rewriter = new LinkRewriter(
            new Router($this->context, new LanguageConfigRepository, new SlugIndexRepository, new SubjectResolver),
            $this->context,
            $this->metrics
        );
    }

    /**
     * Rewrite a fragment and return the result.
     *
     * @param  string  $html  Fragment.
     */
    private function rewrite(string $html): string
    {
        return $this->rewriter->rewrite($html, 'es');
    }

    /**
     * Assert that a fragment survives the pass unchanged.
     *
     * @param  string  $html  Fragment.
     */
    private function assertUntouched(string $html): void
    {
        $this->assertSame($html, $this->rewrite($html));
    }

    public function test_a_relative_internal_link_gains_the_locale_prefix(): void
    {
        $this->assertSame('<a href="/es/about/">About</a>', $this->rewrite('<a href="/about/">About</a>'));
    }

    public function test_an_absolute_internal_link_gains_the_locale_prefix(): void
    {
        $html = '<a href="'.url('/contact/').'">Contact</a>';

        $this->assertStringContainsString(url('/es/contact/'), $this->rewrite($html));
    }

    public function test_the_home_link_points_at_the_translated_home(): void
    {
        $this->assertSame('<a href="/es/">Home</a>', $this->rewrite('<a href="/">Home</a>'));
    }

    public function test_query_strings_and_fragments_survive(): void
    {
        $this->assertSame(
            '<a href="/es/shop/?orderby=price#list">Shop</a>',
            $this->rewrite('<a href="/shop/?orderby=price#list">Shop</a>')
        );
    }

    public function test_form_actions_and_page_links_are_rewritten(): void
    {
        $this->assertSame('<form action="/es/">', $this->rewrite('<form action="/">'));
        $this->assertSame(
            '<link rel="canonical" href="/es/page/2/">',
            $this->rewrite('<link rel="canonical" href="/page/2/">')
        );
        $this->assertSame(
            '<meta property="og:url" content="/es/about/">',
            $this->rewrite('<meta property="og:url" content="/about/">')
        );
    }

    public function test_hreflang_alternates_are_left_alone(): void
    {
        $this->assertUntouched('<link rel="alternate" hreflang="en" href="/about/">');
    }

    public function test_assets_and_stylesheets_are_left_alone(): void
    {
        $this->assertUntouched('<link rel="stylesheet" href="/build/assets/app.css">');
        $this->assertUntouched('<a href="/assets/2026/09/report.pdf">Report</a>');
        $this->assertUntouched('<a href="/logo.png">Logo</a>');
    }

    public function test_statamic_endpoints_are_left_alone(): void
    {
        $this->assertUntouched('<a href="/cp/dashboard">Dashboard</a>');
        $this->assertUntouched('<a href="/cp/auth/logout">Log out</a>');
        $this->assertUntouched('<a href="/api/collections/pages/entries">API</a>');
    }

    public function test_a_slug_merely_starting_with_a_reserved_word_still_gets_rewritten(): void
    {
        // /cp-tips/ is an ordinary page, not a reserved path; a
        // substring match on a reserved prefix used to leave it -- and its locale -- alone.
        $this->assertSame(
            '<a href="/es/cp-tips/">Tips</a>',
            $this->rewrite('<a href="/cp-tips/">Tips</a>')
        );
    }

    public function test_external_and_non_navigational_urls_are_left_alone(): void
    {
        $this->assertUntouched('<a href="https://another-site.test/about/">Elsewhere</a>');
        $this->assertUntouched('<a href="//cdn.another-site.test/x/">CDN</a>');
        $this->assertUntouched('<a href="mailto:hi@example.com">Mail</a>');
        $this->assertUntouched('<a href="tel:+15551234">Call</a>');
        $this->assertUntouched('<a href="#main">Skip to content</a>');
        $this->assertUntouched('<a href="javascript:void(0)">Menu</a>');
    }

    public function test_a_relative_link_is_left_alone_because_it_already_resolves_inside_the_locale(): void
    {
        $this->assertUntouched('<a href="about/">About</a>');
        $this->assertUntouched('<a href="?s=hello">Search</a>');
    }

    public function test_the_pass_is_idempotent(): void
    {
        $once = $this->rewrite('<a href="/about/">About</a>');
        $twice = $this->rewrite($once);

        $this->assertSame($once, $twice);
    }

    public function test_a_link_to_another_locale_is_left_alone(): void
    {
        $this->assertUntouched('<a href="/fr/about/">Français</a>');
    }

    public function test_an_excluded_subtree_keeps_its_own_links(): void
    {
        $switcher = '<ul class="notranslate"><li><a href="/about/">English</a></li></ul>';

        $this->assertUntouched($switcher);
        $this->assertUntouched('<div data-translator-ignore><a href="/about/">About</a></div>');
    }

    public function test_an_exclusion_ends_with_its_element(): void
    {
        $html = '<div class="notranslate"><a href="/a/">A</a></div><a href="/b/">B</a>';

        $this->assertSame(
            '<div class="notranslate"><a href="/a/">A</a></div><a href="/es/b/">B</a>',
            $this->rewrite($html)
        );
    }

    public function test_a_void_element_cannot_swallow_the_rest_of_the_document(): void
    {
        $html = '<img class="notranslate" src="/logo.png"><a href="/about/">About</a>';

        $this->assertStringContainsString('/es/about/', $this->rewrite($html));
    }

    public function test_source_language_requests_are_untouched(): void
    {
        $html = '<a href="/about/">About</a>';

        $this->assertSame($html, $this->rewriter->rewrite($html, 'en'));
    }

    public function test_the_filter_can_turn_rewriting_off(): void
    {
        Hooks::addFilter('translator_rewrite_links', static fn (): bool => false);

        $this->assertUntouched('<a href="/about/">About</a>');

        Hooks::flush(); // 'translator_rewrite_links', static fn(): bool => false );
    }

    public function test_the_filter_can_change_a_rewritten_url(): void
    {
        $filter = static fn (): string => '/es/elsewhere/';
        Hooks::addFilter('translator_rewrite_link', $filter);

        $this->assertSame('<a href="/es/elsewhere/">About</a>', $this->rewrite('<a href="/about/">About</a>'));

        Hooks::flush(); // 'translator_rewrite_link', $filter );
    }

    public function test_paths_belonging_to_another_site_on_the_host_are_left_alone(): void
    {
        $filter = static fn (): array => ['/site2/'];
        Hooks::addFilter('translator_foreign_paths', $filter);

        $this->assertUntouched('<a href="/site2/about/">Other site</a>');
        $this->assertSame('<a href="/es/about/">Ours</a>', $this->rewrite('<a href="/about/">Ours</a>'));

        Hooks::flush(); // 'translator_foreign_paths', $filter );
    }

    public function test_social_metadata_names_the_translated_page(): void
    {
        $html = '<meta property="og:url" content="/blog/">'
            .'<meta name="twitter:url" content="/blog/">'
            .'<meta property="og:locale" content="en_US">';

        $out = $this->rewrite($html);

        $this->assertStringContainsString('<meta property="og:url" content="/es/blog/">', $out);
        $this->assertStringContainsString('<meta name="twitter:url" content="/es/blog/">', $out);
        $this->assertStringContainsString('<meta property="og:locale" content="es_ES">', $out);
    }

    public function test_the_og_locale_territory_can_be_overridden(): void
    {
        $filter = static fn (): string => 'es_MX';
        Hooks::addFilter('translator_og_locale', $filter);

        $this->assertStringContainsString(
            'content="es_MX"',
            $this->rewrite('<meta property="og:locale" content="en_US">')
        );

        Hooks::flush(); // 'translator_og_locale', $filter );
    }

    public function test_other_meta_tags_are_left_alone(): void
    {
        $this->assertUntouched('<meta name="description" content="Visit /about/ today">');
        $this->assertUntouched('<meta property="og:image" content="/assets/hero.png">');
    }

    public function test_rewritten_links_are_counted(): void
    {
        $this->rewrite('<a href="/a/">A</a><a href="/b/">B</a><a href="https://another-site.test/">C</a>');

        $this->assertSame(2, $this->metrics->count('html.links_rewritten'));
        $this->assertNotNull($this->metrics->duration('links'));
    }

    public function test_a_realistic_page_keeps_every_internal_link_in_the_locale(): void
    {
        $html = '<!DOCTYPE html><html><head>'
            .'<link rel="stylesheet" href="/build/style.css">'
            .'<link rel="canonical" href="/blog/">'
            .'<link rel="alternate" hreflang="fr" href="/fr/blog/">'
            .'</head><body>'
            .'<nav><a href="/">Home</a><a href="/blog/">Blog</a></nav>'
            .'<ul class="translator-switcher notranslate"><li><a href="/blog/">EN</a></li></ul>'
            .'<form action="/"><input name="s"></form>'
            .'<a href="https://another-site.test">WordPress</a>'
            .'</body></html>';

        $out = $this->rewrite($html);

        $this->assertStringContainsString('<a href="/es/">Home</a>', $out);
        $this->assertStringContainsString('<a href="/es/blog/">Blog</a>', $out);
        $this->assertStringContainsString('<link rel="canonical" href="/es/blog/">', $out);
        $this->assertStringContainsString('<form action="/es/">', $out);
        $this->assertStringContainsString('<link rel="stylesheet" href="/build/style.css">', $out);
        $this->assertStringContainsString('<link rel="alternate" hreflang="fr" href="/fr/blog/">', $out);
        $this->assertStringContainsString('<li><a href="/blog/">EN</a></li>', $out);
        $this->assertStringContainsString('<a href="https://another-site.test">WordPress</a>', $out);
    }
}
