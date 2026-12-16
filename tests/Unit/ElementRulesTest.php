<?php

declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Tests\Unit;

use CloudCatch\StatamicTranslator\HTML\ElementRules;
use CloudCatch\StatamicTranslator\HTML\HtmlProcessor;
use CloudCatch\StatamicTranslator\Support\Hooks;
use PHPUnit\Framework\TestCase;

/**
 * The element facts the segmenter and the link rewriter both depend on.
 *
 * Both passes open a "skip region" when an element opts out, so they have to
 * agree on what opting out looks like and which elements can hold a subtree at
 * all. A wrong answer here does not fail loudly -- it silently over- or
 * under-translates a page, or skips past a closing tag that was never emitted.
 *
 * @covers \CloudCatch\StatamicTranslator\HTML\ElementRules
 */
final class ElementRulesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Hooks::flush();
    }

    public function test_a_snapshot_answers_without_asking_the_filters_again(): void
    {
        $calls = 0;
        $spy = static function (array $classes) use (&$calls): array {
            $calls++;

            return $classes;
        };
        Hooks::addFilter('translator_exclude_classes', $spy);

        $snapshot = ElementRules::snapshot();
        $this->assertSame(1, $calls);

        $processor = $this->processor('<span class="amount">$13.50</span>');
        ElementRules::isExcluded($processor, 'SPAN', $snapshot);
        ElementRules::isExcluded($processor, 'SPAN', $snapshot);

        $this->assertSame(1, $calls);

        ElementRules::isExcluded($processor, 'SPAN');
        $this->assertSame(2, $calls);
    }

    public function tear_down(): void
    {
        remove_all_filters('translator_inline_elements');
        remove_all_filters('translator_exclude_classes');
        remove_all_filters('translator_exclude_ids');

        parent::tear_down();
    }

    /**
     * A processor positioned on the first tag of a fragment.
     *
     * @param  string  $html  Fragment with exactly one opening tag to inspect.
     */
    private function processor(string $html): HtmlProcessor
    {
        $processor = new HtmlProcessor($html);
        $processor->nextTag();

        return $processor;
    }

    public function test_inline_elements_are_recognised(): void
    {
        $this->assertTrue(ElementRules::isInline('A'));
        $this->assertTrue(ElementRules::isInline('STRONG'));
        $this->assertTrue(ElementRules::isInline('SPAN'));
    }

    public function test_block_elements_are_not_inline(): void
    {
        $this->assertFalse(ElementRules::isInline('P'));
        $this->assertFalse(ElementRules::isInline('DIV'));
        $this->assertFalse(ElementRules::isInline('LI'));
    }

    public function test_the_inline_list_is_filterable(): void
    {
        Hooks::addFilter('translator_inline_elements', static fn (): array => ['DIV']);

        $this->assertTrue(ElementRules::isInline('DIV'));
        $this->assertFalse(ElementRules::isInline('A'), 'A filtered list replaces the default rather than adding to it.');
    }

    public function test_void_elements_are_recognised(): void
    {
        $this->assertTrue(ElementRules::isVoid('BR'));
        $this->assertTrue(ElementRules::isVoid('IMG'));
        $this->assertFalse(ElementRules::isVoid('A'));
    }

    public function test_a_void_element_never_has_a_subtree(): void
    {
        $processor = $this->processor('<img src="x.png">');

        $this->assertFalse(ElementRules::hasSubtree($processor, 'IMG'));
    }

    public function test_a_self_closing_element_never_has_a_subtree(): void
    {
        // The HTML API only honours the self-closing flag on foreign content
        // (SVG/MathML); a non-void HTML tag written as <div/> still opens a
        // subtree. This exercises the self-closing branch on an element it
        // actually applies to.
        $processor = new HtmlProcessor('<svg><path d="M0 0"/></svg>');
        $processor->nextTag('path');

        $this->assertTrue($processor->hasSelfClosingFlag());
        $this->assertFalse(ElementRules::hasSubtree($processor, 'PATH'));
    }

    public function test_a_rawtext_element_never_has_a_subtree(): void
    {
        $processor = $this->processor('<script>alert(1)</script>');

        $this->assertFalse(ElementRules::hasSubtree($processor, 'SCRIPT'));
        $this->assertTrue(ElementRules::isRawtext('SCRIPT'));
    }

    public function test_an_ordinary_element_has_a_subtree(): void
    {
        $processor = $this->processor('<p>Hello</p>');

        $this->assertTrue(ElementRules::hasSubtree($processor, 'P'));
    }

    public function test_data_translator_ignore_excludes_an_element(): void
    {
        $processor = $this->processor('<div data-translator-ignore>Do not touch</div>');

        $this->assertTrue(ElementRules::isExcluded($processor, 'DIV'));
    }

    public function test_translate_no_excludes_an_element(): void
    {
        $processor = $this->processor('<p translate="no">Do not touch</p>');

        $this->assertTrue(ElementRules::isExcluded($processor, 'P'));
    }

    public function test_translate_no_on_html_itself_is_not_honoured(): void
    {
        // The SEO manager writes this to stop Chrome offering to re-translate the
        // page; it must not also turn every element on the page into an exclusion.
        $processor = $this->processor('<html translate="no"><body>Text</body></html>');

        $this->assertFalse(ElementRules::isExcluded($processor, 'HTML'));
    }

    public function test_an_excluded_id_excludes_an_element(): void
    {
        $processor = $this->processor('<div id="wpadminbar">Toolbar</div>');

        $this->assertTrue(ElementRules::isExcluded($processor, 'DIV'));
    }

    public function test_the_excluded_id_list_is_filterable(): void
    {
        Hooks::addFilter('translator_exclude_ids', static fn (): array => ['my-widget']);

        $processor = $this->processor('<div id="my-widget">Widget</div>');

        $this->assertTrue(ElementRules::isExcluded($processor, 'DIV'));
    }

    public function test_an_excluded_class_excludes_an_element(): void
    {
        $processor = $this->processor('<span class="notranslate">SKU</span>');

        $this->assertTrue(ElementRules::isExcluded($processor, 'SPAN'));
    }

    public function test_the_excluded_class_list_is_filterable(): void
    {
        Hooks::addFilter('translator_exclude_classes', static fn (): array => ['do-not-translate']);

        $processor = $this->processor('<span class="do-not-translate">Text</span>');
        $this->assertTrue(ElementRules::isExcluded($processor, 'SPAN'));

        // A filtered list replaces the default, so notranslate stops working.
        $processor = $this->processor('<span class="notranslate">Text</span>');
        $this->assertFalse(ElementRules::isExcluded($processor, 'SPAN'));
    }

    public function test_an_ordinary_element_is_not_excluded(): void
    {
        $processor = $this->processor('<p class="lead">Hello</p>');

        $this->assertFalse(ElementRules::isExcluded($processor, 'P'));
    }
}
