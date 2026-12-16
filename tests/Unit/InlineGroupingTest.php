<?php

declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Tests\Unit;

use CloudCatch\StatamicTranslator\HTML\HtmlSegmenter;
use CloudCatch\StatamicTranslator\Support\Hooks;
use CloudCatch\StatamicTranslator\Support\MetricsCollector;
use CloudCatch\StatamicTranslator\Support\TextNormalizer;
use PHPUnit\Framework\TestCase;

/**
 * A sentence that contains inline markup is translated as one sentence.
 *
 * @covers \CloudCatch\StatamicTranslator\HTML\HtmlSegmenter
 * @covers \CloudCatch\StatamicTranslator\HTML\GroupBuilder
 */
final class InlineGroupingTest extends TestCase
{
    private HtmlSegmenter $segmenter;

    private MetricsCollector $metrics;

    protected function setUp(): void
    {
        parent::setUp();
        Hooks::flush();

        Hooks::addFilter('translator_group_inline_markup', static fn (): bool => true);

        $this->metrics = new MetricsCollector;
        $this->segmenter = new HtmlSegmenter(new TextNormalizer, $this->metrics);
    }

    protected function tearDown(): void
    {
        Hooks::flush();
        parent::tearDown();
    }

    /**
     * The source strings discovered in a fragment.
     *
     * @param  string  $html  HTML.
     * @return string[]
     */
    private function sources(string $html): array
    {
        return array_map(static fn ($s) => $s->source, $this->segmenter->extract($html));
    }

    /**
     * Extract and immediately replace, the way the translation service does.
     *
     * @param  string  $html  HTML.
     * @param  array<string, string>  $translations  Translations keyed by source.
     */
    private function roundTrip(string $html, array $translations): string
    {
        $this->segmenter->extract($html);

        return $this->segmenter->replace($html, $translations);
    }

    public function test_an_element_wrapping_the_whole_sentence_is_not_part_of_it(): void
    {
        $this->assertSame(['About'], $this->sources('<li><a href="/about">About</a></li>'));
        $this->assertSame(['Important'], $this->sources('<p><strong>Important</strong></p>'));
    }

    public function test_the_translation_goes_back_inside_the_peeled_wrapper(): void
    {
        $out = $this->roundTrip('<li><a href="/about">About</a></li>', ['About' => 'Acerca de']);

        $this->assertSame('<li><a href="/about">Acerca de</a></li>', $out);
    }

    public function test_nested_wrappers_and_their_frame_are_all_peeled(): void
    {
        $html = "<li>\n\t<a href=\"/x\">\n\t\t<span class=\"icon\"></span><span>Facebook</span>\n\t</a>\n</li>";

        $this->assertSame(['Facebook'], $this->sources($html));
        $this->assertSame(
            "<li>\n\t<a href=\"/x\">\n\t\t<span class=\"icon\"></span><span>Facebook</span>\n\t</a>\n</li>",
            $this->roundTrip($html, ['Facebook' => 'Facebook']),
            'The frame around the word is not the translator\'s, so it comes back exactly as it was.'
        );
        $this->assertStringContainsString('<span>Fb</span>', $this->roundTrip($html, ['Facebook' => 'Fb']));
    }

    public function test_peeling_stops_at_the_first_element_with_text_beside_it(): void
    {
        $this->assertSame(
            ['<em data-lt="0">Fish can recover</em>.'],
            $this->sources('<p><strong><em>Fish can recover</em>.</strong></p>'),
            'The <strong> wraps everything and goes; the <em> has a full stop beside it and stays.'
        );
    }

    public function test_two_siblings_are_not_mistaken_for_one_wrapper(): void
    {
        $this->assertSame(
            ['<a data-lt="0">Terms</a> and <a data-lt="1">Privacy</a>'],
            $this->sources('<p><a href="/t">Terms</a> and <a href="/p">Privacy</a></p>')
        );
    }

    public function test_a_sentence_around_a_link_is_one_segment(): void
    {
        $sources = $this->sources('<p>Read our <a href="/pricing">pricing guide</a> today.</p>');

        $this->assertSame(['Read our <a data-lt="0">pricing guide</a> today.'], $sources);
    }

    public function test_the_link_target_never_reaches_the_provider(): void
    {
        $sources = $this->sources('<p>Read our <a href="/pricing?utm=x" class="btn">pricing guide</a>.</p>');

        $this->assertStringNotContainsString('utm', $sources[0]);
        $this->assertStringNotContainsString('btn', $sources[0]);
    }

    public function test_the_translation_goes_back_around_the_untouched_link(): void
    {
        $out = $this->roundTrip(
            '<p>Read our <a href="/pricing">pricing guide</a> today.</p>',
            ['Read our <a data-lt="0">pricing guide</a> today.' => 'Lee hoy nuestra <a data-lt="0">guía de precios</a>.']
        );

        $this->assertSame('<p>Lee hoy nuestra <a href="/pricing">guía de precios</a>.</p>', $out);
    }

    public function test_a_translation_that_loses_the_link_is_not_applied(): void
    {
        $out = $this->roundTrip(
            '<p>Read our <a href="/pricing">pricing guide</a> today.</p>',
            ['Read our <a data-lt="0">pricing guide</a> today.' => 'Lee hoy nuestra guía de precios.']
        );

        $this->assertSame('<p>Read our <a href="/pricing">pricing guide</a> today.</p>', $out);
        $this->assertSame(1, $this->metrics->count('html.structure_mismatch'));
    }

    public function test_block_elements_end_a_sentence(): void
    {
        $sources = $this->sources('<p>First sentence</p><p>Second sentence</p>');

        $this->assertSame(['First sentence', 'Second sentence'], $sources);
    }

    public function test_a_nested_block_splits_the_sentence(): void
    {
        $sources = $this->sources('<div>Before <div>inside</div> after</div>');

        $this->assertSame(['Before', 'inside', 'after'], $sources);
    }

    public function test_nested_inline_markup_survives(): void
    {
        $html = '<p>Buy <a href="/x">our <strong>best</strong> plan</a> now.</p>';

        $this->assertSame(
            ['Buy <a data-lt="0">our <strong data-lt="1">best</strong> plan</a> now.'],
            $this->sources($html)
        );

        $out = $this->roundTrip(
            $html,
            [
                'Buy <a data-lt="0">our <strong data-lt="1">best</strong> plan</a> now.' => 'Compra ahora <a data-lt="0">nuestro <strong data-lt="1">mejor</strong> plan</a>.',
            ]
        );

        $this->assertSame('<p>Compra ahora <a href="/x">nuestro <strong>mejor</strong> plan</a>.</p>', $out);
    }

    public function test_a_line_break_is_a_marker_not_a_boundary(): void
    {
        $this->assertSame(
            ['First line<br data-lt="0">second line'],
            $this->sources('<p>First line<br>second line</p>')
        );
    }

    public function test_an_excluded_span_ends_the_sentence_and_is_left_alone(): void
    {
        $html = '<p>Ask for <span class="notranslate">Acme Cloud</span> support</p>';
        $sources = $this->sources($html);

        $this->assertSame(['Ask for', 'support'], $sources);

        $out = $this->roundTrip(
            $html,
            [
                'Ask for' => 'Pide',
                'support' => 'soporte',
            ]
        );

        $this->assertStringContainsString('Acme Cloud', $out);
        $this->assertStringContainsString('Pide', $out);
        $this->assertStringContainsString('soporte', $out);
    }

    public function test_an_excluded_element_nested_in_an_open_marker_does_not_corrupt_it(): void
    {
        $html = '<p>Buy our <a href="/x">super <span class="notranslate">SKU</span> item</a> now.</p>';
        $sources = $this->sources($html);

        // The excluded span forces the sentence to end while <a> is still open.
        // Left unclosed, that marker would reach a provider as broken HTML; here
        // it is auto-closed, so the fragment up to the exclusion is well-formed
        // on its own and the text after the exclusion starts a new sentence.
        $this->assertSame(
            ['Buy our <a data-lt="0">super </a>', 'item now.'],
            $sources
        );

        $out = $this->roundTrip(
            $html,
            [
                'Buy our <a data-lt="0">super </a>' => 'Compra nuestro <a data-lt="0">súper </a>',
                'item now.' => 'artículo ya.',
            ]
        );

        $this->assertStringNotContainsString('data-lt', $out);
        $this->assertStringContainsString('<a href="/x">súper', $out);
        $this->assertStringContainsString('<span class="notranslate">SKU</span>', $out);
        $this->assertStringContainsString('artículo ya.', $out);
    }

    public function test_whitespace_around_the_sentence_is_preserved(): void
    {
        $out = $this->roundTrip(
            "<p>\n  Hello <em>world</em>\n</p>",
            ['Hello <em data-lt="0">world</em>' => 'Hola <em data-lt="0">mundo</em>']
        );

        $this->assertSame("<p>\n  Hola <em>mundo</em>\n</p>", $out);
    }

    public function test_text_that_moves_out_of_an_inline_element_is_not_lost(): void
    {
        $out = $this->roundTrip(
            '<p><em>Buy</em> now</p>',
            ['<em data-lt="0">Buy</em> now' => '<em data-lt="0">Compra</em> ahora ya']
        );

        $this->assertSame('<p><em>Compra</em> ahora ya</p>', $out);
    }

    public function test_attributes_are_still_translated_inside_a_sentence(): void
    {
        $html = '<p>See <a href="/x" title="Our pricing">pricing</a></p>';
        $sources = $this->sources($html);

        $this->assertContains('Our pricing', $sources);
        $this->assertContains('See <a data-lt="0">pricing</a>', $sources);

        $out = $this->roundTrip(
            $html,
            [
                'Our pricing' => 'Nuestros precios',
                'See <a data-lt="0">pricing</a>' => 'Ver <a data-lt="0">precios</a>',
            ]
        );

        $this->assertStringContainsString('title="Nuestros precios"', $out);
        $this->assertStringContainsString('>precios</a>', $out);
    }

    public function test_a_sentence_with_no_markup_is_unchanged_by_grouping(): void
    {
        $this->assertSame(['Add to cart'], $this->sources('<button>Add to cart</button>'));
    }

    public function test_a_list_translates_item_by_item(): void
    {
        $sources = $this->sources('<ul><li>One item</li><li>Two <b>bold</b> item</li></ul>');

        $this->assertSame(['One item', 'Two <b data-lt="0">bold</b> item'], $sources);
    }

    public function test_grouping_can_be_turned_off(): void
    {
        Hooks::flush();
        Hooks::addFilter('translator_group_inline_markup', static fn (): bool => false);

        $this->assertSame(
            ['Read our', 'pricing guide', 'today.'],
            $this->sources('<p>Read our <a href="/pricing">pricing guide</a> today.</p>')
        );
    }

    public function test_text_beside_a_marker_is_character_encoded(): void
    {
        $sources = $this->sources('<p>Fish &amp; chips from <b>Joe &amp; Sons</b> today</p>');

        $this->assertSame(['Fish &amp; chips from <b data-lt="0">Joe &amp; Sons</b> today'], $sources);
    }

    public function test_an_encoded_translation_is_written_back_decoded(): void
    {
        $html = '<p>Fish &amp; chips from <b>Joe</b> today</p>';
        $out = $this->segmenter->replace(
            $html,
            [
                'Fish &amp; chips from <b data-lt="0">Joe</b> today' => 'Pescado &amp; patatas de <b data-lt="0">Joe</b> hoy',
            ]
        );

        $this->assertStringContainsString('Pescado &amp; patatas de <b>Joe</b> hoy', $out);
    }
}
