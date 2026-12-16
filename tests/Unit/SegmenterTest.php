<?php

declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Tests\Unit;

use CloudCatch\StatamicTranslator\HTML\HtmlSegmenter;
use CloudCatch\StatamicTranslator\Support\Hooks;
use CloudCatch\StatamicTranslator\Support\MetricsCollector;
use CloudCatch\StatamicTranslator\Support\TextNormalizer;
use PHPUnit\Framework\TestCase;

/**
 * @covers \CloudCatch\StatamicTranslator\HTML\HtmlSegmenter
 */
final class SegmenterTest extends TestCase
{
    private HtmlSegmenter $segmenter;

    private MetricsCollector $metrics;

    protected function setUp(): void
    {
        parent::setUp();
        Hooks::flush();
        $this->metrics = new MetricsCollector;
        $this->segmenter = new HtmlSegmenter(new TextNormalizer, $this->metrics);
    }

    /**
     * Extract the source strings from an HTML fragment.
     *
     * @param  string  $html  HTML.
     * @return string[]
     */
    private function sources(string $html): array
    {
        return array_map(static fn ($s) => $s->source, $this->segmenter->extract($html));
    }

    public function test_extracts_visible_text_and_attributes(): void
    {
        $html = '<p>Hello world</p><img src="c.png" alt="A grey cat" title="Kitty">';
        $sources = $this->sources($html);

        $this->assertContains('Hello world', $sources);
        $this->assertContains('A grey cat', $sources);
        $this->assertContains('Kitty', $sources);
    }

    public function test_ignores_non_translatable_containers(): void
    {
        $html = '<p>Translate me</p>'
            .'<script>var greeting = "Hi there";</script>'
            .'<style>.a{content:"Nope";}</style>'
            .'<code>echo "keep";</code>'
            .'<pre>Preformatted block</pre>';

        $sources = $this->sources($html);

        $this->assertContains('Translate me', $sources);
        $this->assertNotContains('Preformatted block', $sources);
        $this->assertNotContains('echo "keep";', $sources);
        $this->assertNotContains('var greeting = "Hi there";', $sources);
    }

    public function test_rawtext_elements_do_not_swallow_the_rest_of_the_document(): void
    {
        // The tag processor reports <style> and <script> as single tokens with no
        // closing tag, so treating them as skip regions used to hide the whole page.
        $html = '<html><head><title>Home</title><style>.a{color:red}</style><style>.b{color:blue}</style>'
            .'<script>var a = 1;</script></head><body><h1>Translate me</h1><p>And me</p></body></html>';

        $sources = $this->sources($html);

        $this->assertContains('Translate me', $sources);
        $this->assertContains('And me', $sources);
        $this->assertContains('Home', $sources);
        $this->assertNotContains('var a = 1;', $sources);
    }

    public function test_implied_end_tags_do_not_leak_a_skip_region(): void
    {
        $html = '<div class="notranslate"><p>Do not touch</p></div><ul><li>One<li>Two</ul><p>After the list</p>';

        $sources = $this->sources($html);

        $this->assertContains('One', $sources);
        $this->assertContains('Two', $sources);
        $this->assertContains('After the list', $sources);
        $this->assertNotContains('Do not touch', $sources);
    }

    public function test_a_skip_region_survives_nested_elements_of_the_same_name(): void
    {
        $html = '<div class="notranslate"><div><div>Deeply hidden</div></div></div><p>Still translated</p>';

        $sources = $this->sources($html);

        $this->assertContains('Still translated', $sources);
        $this->assertNotContains('Deeply hidden', $sources);
    }

    public function test_attributes_of_an_excluded_element_are_left_alone(): void
    {
        $sources = $this->sources('<img src="c.png" alt="Brand name" class="notranslate"><p>Translate this</p>');

        $this->assertContains('Translate this', $sources);
        $this->assertNotContains('Brand name', $sources);
    }

    public function test_honors_exclusion_class_and_attribute(): void
    {
        $html = '<div class="notranslate"><p>Do not touch</p></div>'
            .'<div data-translator-ignore><span>Leave alone</span></div>'
            .'<p>Translate this</p>';

        $sources = $this->sources($html);

        $this->assertContains('Translate this', $sources);
        $this->assertNotContains('Do not touch', $sources);
        $this->assertNotContains('Leave alone', $sources);
    }

    public function test_the_admin_bar_and_developer_tools_are_never_translated(): void
    {
        $html = '<div id="wpadminbar"><ul><li><a href="/wp-admin/">Howdy, admin</a></li></ul></div>'
            .'<div id="query-monitor-main"><p>Database Queries</p></div>'
            .'<p>Translate this</p>';

        $sources = $this->sources($html);

        $this->assertContains('Translate this', $sources);
        $this->assertNotContains('Howdy, admin', $sources);
        $this->assertNotContains('Database Queries', $sources);
    }

    public function test_the_excluded_id_list_can_be_extended(): void
    {
        Hooks::addFilter('translator_exclude_ids', static fn (): array => ['ticker']);

        $sources = $this->sources('<div id="ticker"><span>ACME 41.20</span></div><p>Translate this</p>');

        $this->assertContains('Translate this', $sources);
        $this->assertNotContains('ACME 41.20', $sources);
    }

    public function test_the_standard_translate_no_attribute_opts_an_element_out(): void
    {
        $html = '<html translate="no"><body><p translate="no">Acme Cloud</p><p>Translate this</p></body></html>';

        $sources = $this->sources($html);

        $this->assertContains('Translate this', $sources);
        $this->assertNotContains('Acme Cloud', $sources);
    }

    public function test_a_link_element_title_is_browser_metadata(): void
    {
        $html = '<link rel="alternate" type="application/rss+xml" title="Site &raquo; Feed" href="/feed/">'
            .'<abbr title="World Health Organization">WHO</abbr>';

        $sources = $this->sources($html);

        $this->assertContains('World Health Organization', $sources);
        $this->assertNotContains('Site &raquo; Feed', $sources);
        $this->assertNotContains('Site » Feed', $sources);
    }

    public function test_an_icon_ligature_is_not_translated(): void
    {
        $sources = $this->sources('<span class="material-icons">search</span><p>Translate this</p>');

        $this->assertContains('Translate this', $sources);
        $this->assertNotContains('search', $sources);
    }

    public function test_replace_swaps_text_and_attributes(): void
    {
        $html = '<p>Hello world</p><img src="c.png" alt="A grey cat">';

        $out = $this->segmenter->replace(
            $html,
            [
                'Hello world' => 'Hola mundo',
                'A grey cat' => 'Un gato gris',
            ]
        );

        $this->assertStringContainsString('Hola mundo', $out);
        $this->assertStringContainsString('Un gato gris', $out);
        $this->assertStringNotContainsString('Hello world', $out);
    }

    public function test_replace_preserves_surrounding_whitespace(): void
    {
        $html = "<p>\n  Hello world\n</p>";
        $out = $this->segmenter->replace($html, ['Hello world' => 'Hola mundo']);

        $this->assertStringContainsString("\n  Hola mundo\n", $out);
    }

    public function test_excluded_content_is_untouched_on_replace(): void
    {
        $html = '<div class="notranslate"><p>Keep me</p></div>';
        $out = $this->segmenter->replace($html, ['Keep me' => 'Traducido']);

        $this->assertStringContainsString('Keep me', $out);
        $this->assertStringNotContainsString('Traducido', $out);
    }

    public function test_title_tag_is_translatable(): void
    {
        $sources = $this->sources('<title>Welcome home</title>');
        $this->assertContains('Welcome home', $sources);
    }

    public function test_search_and_social_meta_are_translatable(): void
    {
        $html = '<meta name="description" content="A shop for cats">'
            .'<meta property="og:title" content="Cat shop">'
            .'<meta property="og:description" content="Everything for cats">'
            .'<meta name="twitter:title" content="Cat shop on Twitter">';

        $sources = $this->sources($html);

        $this->assertContains('A shop for cats', $sources);
        $this->assertContains('Cat shop', $sources);
        $this->assertContains('Everything for cats', $sources);
        $this->assertContains('Cat shop on Twitter', $sources);
    }

    public function test_machine_readable_meta_is_left_alone(): void
    {
        $html = '<meta name="generator" content="WordPress 7.1">'
            .'<meta property="og:type" content="article">'
            .'<meta name="viewport" content="width=device-width, initial-scale=1">';

        $sources = $this->sources($html);

        $this->assertNotContains('WordPress 7.1', $sources);
        $this->assertNotContains('article', $sources);
        $this->assertNotContains('width=device-width, initial-scale=1', $sources);
    }

    public function test_button_labels_in_value_attributes_are_translatable(): void
    {
        $html = '<input type="submit" value="Add to cart">'
            .'<input type="reset" value="Start over">'
            .'<button value="Save changes">Save</button>';

        $sources = $this->sources($html);

        $this->assertContains('Add to cart', $sources);
        $this->assertContains('Start over', $sources);
        $this->assertContains('Save changes', $sources);
    }

    public function test_data_values_of_text_inputs_are_not_translatable(): void
    {
        $sources = $this->sources('<input type="text" name="city" value="Barcelona">');

        $this->assertNotContains('Barcelona', $sources);
    }

    public function test_link_and_cell_label_data_attributes_are_translatable(): void
    {
        $html = '<a href="/x" data-title="Read more" data-tooltip="Opens the article">Read</a>'
            .'<td data-title="Price">10</td>'
            .'<div data-title="Not a label">x</div>';

        $sources = $this->sources($html);

        $this->assertContains('Read more', $sources);
        $this->assertContains('Opens the article', $sources);
        $this->assertContains('Price', $sources);
        $this->assertNotContains('Not a label', $sources);
    }

    public function test_new_attributes_are_replaced_too(): void
    {
        $html = '<meta name="description" content="A shop for cats"><input type="submit" value="Add to cart">';
        $out = $this->segmenter->replace(
            $html,
            [
                'A shop for cats' => 'Una tienda para gatos',
                'Add to cart' => 'Añadir al carrito',
            ]
        );

        $this->assertStringContainsString('content="Una tienda para gatos"', $out);
        $this->assertStringContainsString('value="Añadir al carrito"', $out);
    }
}
