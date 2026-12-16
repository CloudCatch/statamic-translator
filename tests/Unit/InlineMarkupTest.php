<?php

declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Tests\Unit;

use CloudCatch\StatamicTranslator\HTML\InlineMarkup;
use PHPUnit\Framework\TestCase;

/**
 * Marker vocabulary for sentences that contain inline markup.
 *
 * @covers \CloudCatch\StatamicTranslator\HTML\InlineMarkup
 */
final class InlineMarkupTest extends TestCase
{
    public function test_markers_keep_the_original_tag_name(): void
    {
        $this->assertSame('<a data-lt="1">', InlineMarkup::open('A', 1));
        $this->assertSame('</a>', InlineMarkup::close('A'));
        $this->assertSame('<br data-lt="2">', InlineMarkup::void('BR', 2));
    }

    public function test_a_sentence_splits_into_markers_and_regions(): void
    {
        $parsed = InlineMarkup::parse('Read our <a data-lt="1">pricing guide</a> today.');

        $this->assertSame(['a#1', '/a'], $parsed['signature']);
        $this->assertSame(['Read our ', 'pricing guide', ' today.'], $parsed['regions']);
    }

    public function test_a_sentence_without_markup_is_one_region(): void
    {
        $parsed = InlineMarkup::parse('Add to cart');

        $this->assertSame([], $parsed['signature']);
        $this->assertSame(['Add to cart'], $parsed['regions']);
    }

    public function test_there_is_always_one_more_region_than_marker(): void
    {
        $parsed = InlineMarkup::parse('<strong data-lt="1">Now</strong>');

        $this->assertCount(2, $parsed['signature']);
        $this->assertCount(3, $parsed['regions']);
        $this->assertSame(['', 'Now', ''], $parsed['regions']);
    }

    public function test_a_translation_that_moves_words_across_a_link_is_aligned(): void
    {
        $regions = InlineMarkup::align(
            'Read our <a data-lt="1">pricing guide</a> today.',
            'Lee hoy nuestra <a data-lt="1">guía de precios</a>.'
        );

        $this->assertSame(['Lee hoy nuestra ', 'guía de precios', '.'], $regions);
    }

    public function test_an_empty_region_is_allowed(): void
    {
        $regions = InlineMarkup::align(
            'Read our <a data-lt="1">pricing guide</a> today.',
            '<a data-lt="1">Guía de precios</a>'
        );

        $this->assertSame(['', 'Guía de precios', ''], $regions);
    }

    public function test_attribute_quoting_from_the_provider_does_not_matter(): void
    {
        $regions = InlineMarkup::align(
            'Read our <a data-lt="1">pricing guide</a>.',
            "Lee nuestra <a data-lt='1' >guía de precios</a>."
        );

        $this->assertSame(['Lee nuestra ', 'guía de precios', '.'], $regions);
    }

    public function test_a_dropped_marker_is_a_mismatch(): void
    {
        $this->assertNull(
            InlineMarkup::align(
                'Read our <a data-lt="1">pricing guide</a> today.',
                'Lee hoy nuestra guía de precios.'
            )
        );
    }

    public function test_a_renumbered_marker_is_a_mismatch(): void
    {
        $this->assertNull(
            InlineMarkup::align(
                'Read our <a data-lt="1">pricing guide</a> today.',
                'Lee hoy nuestra <a data-lt="2">guía de precios</a>.'
            )
        );
    }

    public function test_an_invented_tag_is_a_mismatch(): void
    {
        $this->assertNull(
            InlineMarkup::align(
                'Read our <a data-lt="1">pricing guide</a> today.',
                'Lee hoy nuestra <a data-lt="1">guía</a> <b>de precios</b>.'
            )
        );
    }

    public function test_reordered_markers_are_a_mismatch(): void
    {
        $this->assertNull(
            InlineMarkup::align(
                '<em data-lt="1">Buy</em> <strong data-lt="2">now</strong>',
                '<strong data-lt="2">Ahora</strong> <em data-lt="1">compra</em>'
            )
        );
    }

    public function test_nested_markers_round_trip(): void
    {
        $source = 'Read <a data-lt="1">our <strong data-lt="2">best</strong> guide</a>.';
        $translation = 'Lee <a data-lt="1">nuestra <strong data-lt="2">mejor</strong> guía</a>.';

        $this->assertSame(
            ['Lee ', 'nuestra ', 'mejor', ' guía', '.'],
            InlineMarkup::align($source, $translation)
        );
    }

    public function test_an_element_the_provider_split_in_two_is_rejoined(): void
    {
        $regions = InlineMarkup::align(
            'The <a data-lt="0">2025 Impact Report</a> is out.',
            'El <a data-lt="0">Informe</a> <a data-lt="0">de Impacto 2025</a> ya está disponible.'
        );

        $this->assertSame(
            ['El ', 'Informe de Impacto 2025', ' ya está disponible.'],
            $regions
        );
    }

    public function test_rejoining_only_applies_to_halves_of_the_same_element(): void
    {
        // Two different numbers are two different elements, however alike they look.
        $this->assertNull(
            InlineMarkup::align(
                '<a data-lt="0">Buy</a> or rent',
                '<a data-lt="0">Compra</a> <a data-lt="1">o alquila</a>'
            )
        );
    }

    public function test_rejoining_takes_the_words_between_the_halves_with_it(): void
    {
        // The words sat inside the element in the source, so inside is where they go.
        $regions = InlineMarkup::align(
            '<a data-lt="0">Buy or rent</a> today',
            '<a data-lt="0">Compra</a> <a data-lt="0">o alquila</a> hoy'
        );

        $this->assertSame(['', 'Compra o alquila', ' hoy'], $regions);
    }

    public function test_a_void_marker_round_trips(): void
    {
        $regions = InlineMarkup::align(
            'First line<br data-lt="1">second line',
            'Primera línea<br data-lt="1">segunda línea'
        );

        $this->assertSame(['Primera línea', 'segunda línea'], $regions);
    }

    public function test_sanitize_manual_keeps_the_markers(): void
    {
        $this->assertSame(
            'Consulta nuestra <a data-lt="0">guía de precios</a> hoy.',
            InlineMarkup::sanitizeManual('Consulta nuestra <a data-lt="0">guía de precios</a> hoy.')
        );
    }

    public function test_sanitize_manual_strips_real_attributes(): void
    {
        $this->assertSame(
            'Hola <a data-lt="0">mundo</a>',
            InlineMarkup::sanitizeManual('Hola <a href="https://evil.test" onclick="x()" data-lt="0">mundo</a>')
        );
    }

    public function test_sanitize_manual_drops_block_level_tags(): void
    {
        // The tag goes; kses keeps its inner text, which is fine for an override.
        $this->assertSame(
            'texto',
            InlineMarkup::sanitizeManual('<div class="x">texto</div>')
        );
    }

    public function test_sanitize_manual_leaves_plain_text_alone(): void
    {
        $this->assertSame('Añadir al carrito', InlineMarkup::sanitizeManual('Añadir al carrito'));
    }
}
