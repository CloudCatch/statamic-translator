<?php

declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Tests\Unit;

use CloudCatch\StatamicTranslator\Support\PageHint;
use PHPUnit\Framework\TestCase;

/**
 * @covers \CloudCatch\StatamicTranslator\Support\PageHint
 */
final class PageHintTest extends TestCase
{
    public function test_title_and_description_make_the_hint(): void
    {
        $html = '<html><head><title>Oak &amp; Ash – Handmade Furniture</title>'
            .'<meta name="description" content="Solid wood tables made to order."></head>'
            .'<body><p>Home</p></body></html>';

        $this->assertSame('Oak & Ash – Handmade Furniture Solid wood tables made to order.', PageHint::fromHtml($html));
    }

    public function test_a_title_alone_is_enough(): void
    {
        $this->assertSame('Contact', PageHint::fromHtml('<html><head><title> Contact </title></head><body></body></html>'));
    }

    public function test_attribute_order_does_not_matter(): void
    {
        $html = '<head><meta content="Tables made to order." name="description"></head>';

        $this->assertSame('Tables made to order.', PageHint::fromHtml($html));
    }

    public function test_open_graph_description_stands_in_for_a_missing_one(): void
    {
        $html = '<head><title>Shop</title><meta property="og:description" content="Everything we make." /></head>';

        $this->assertSame('Shop Everything we make.', PageHint::fromHtml($html));
    }

    public function test_a_page_with_nothing_to_say_has_no_hint(): void
    {
        $this->assertSame('', PageHint::fromHtml('<html><head></head><body><p>Home</p></body></html>'));
        $this->assertSame('', PageHint::fromHtml('<p>Fragment without a head</p>'));
    }

    public function test_markup_inside_the_title_is_dropped_and_whitespace_collapsed(): void
    {
        $html = "<head><title>\n  Oak <span>and</span>\n Ash  </title></head>";

        $this->assertSame('Oak and Ash', PageHint::fromHtml($html));
    }

    public function test_a_stuffed_description_is_cut_short(): void
    {
        $html = '<head><title>T</title><meta name="description" content="'.str_repeat('keyword ', 200).'"></head>';

        $hint = PageHint::fromHtml($html);

        $this->assertLessThanOrEqual(600, mb_strlen($hint));
        $this->assertStringStartsWith('T keyword', $hint);
    }

    public function test_only_the_head_is_read(): void
    {
        $html = '<html><head><title>Real</title></head><body><title>Decoy</title>'
            .'<meta name="description" content="Decoy"></body></html>';

        $this->assertSame('Real', PageHint::fromHtml($html));
    }
}
