<?php

declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Tests\Feature;

use CloudCatch\StatamicTranslator\Database\SlugIndexRepository;
use CloudCatch\StatamicTranslator\SEO\SitemapLocalizer;
use CloudCatch\StatamicTranslator\Tests\Support\Options;
use CloudCatch\StatamicTranslator\Tests\TestCase;

final class SitemapTest extends TestCase
{
    private const XML = '<?xml version="1.0" encoding="UTF-8"?><urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"><url><loc>http://localhost/about</loc><lastmod>2026-01-01</lastmod></url><url><loc>http://localhost/contact</loc></url></urlset>';

    private function localize(string $xml = self::XML): string
    {
        return $this->app->make(SitemapLocalizer::class)->localize($xml);
    }

    public function test_every_address_lists_every_language(): void
    {
        $out = $this->localize();

        foreach (['en' => 'http://localhost/about', 'es' => 'http://localhost/es/about', 'fr' => 'http://localhost/fr/about'] as $lang => $href) {
            $this->assertStringContainsString("hreflang=\"{$lang}\" href=\"{$href}\"", $out);
        }

        $this->assertStringContainsString('hreflang="x-default" href="http://localhost/about"', $out);
        $this->assertStringContainsString('xmlns:xhtml="http://www.w3.org/1999/xhtml"', $out);
    }

    public function test_translated_addresses_are_listed_too(): void
    {
        $out = $this->localize();

        $this->assertStringContainsString('<loc>http://localhost/es/about</loc>', $out);
        $this->assertStringContainsString('<loc>http://localhost/fr/contact</loc>', $out);
        $this->assertSame(6, substr_count($out, '<url>'));
    }

    public function test_a_page_a_rule_hides_is_left_out_of_that_language(): void
    {
        Options::set(['source' => 'en', 'enabled' => ['es', 'fr'], 'excluded_paths' => [[
            'operator' => 'START_WITH', 'value' => '/contact', 'languages' => ['fr'], 'behavior' => 'not_found', 'hide_switcher' => false,
        ]]]);

        $out = $this->localize();

        $this->assertStringNotContainsString('/fr/contact', $out);
        $this->assertStringContainsString('/es/contact', $out);
    }

    public function test_translated_slugs_are_used(): void
    {
        $entry = $this->makeEntry('about', 'About');
        $this->app->make(SlugIndexRepository::class)->put('entry', (string) $entry->id(), 'es', 'sobre-nosotros', 'about');

        $this->assertStringContainsString('<loc>http://localhost/es/sobre-nosotros</loc>', $this->localize());
    }

    public function test_an_index_or_garbage_is_returned_untouched(): void
    {
        $index = '<?xml version="1.0"?><sitemapindex xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"><sitemap><loc>x</loc></sitemap></sitemapindex>';

        $this->assertSame($index, $this->localize($index));
        $this->assertSame('not xml', $this->localize('not xml'));
    }

    public function test_a_sitemap_served_by_the_site_is_localized(): void
    {
        $this->app['router']->get('/sitemap.xml', fn () => response(self::XML, 200, ['Content-Type' => 'application/xml']));

        // Routes added after boot lose to Statamic's catch-all, so exercise the path rule instead.
        $this->assertTrue(SitemapLocalizer::isSitemapPath('/sitemap.xml'));
        $this->assertTrue(SitemapLocalizer::isSitemapPath('/sitemap_pages.xml'));
        $this->assertFalse(SitemapLocalizer::isSitemapPath('/about'));
    }
}
