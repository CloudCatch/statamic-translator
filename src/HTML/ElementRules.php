<?php

declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\HTML;

use CloudCatch\StatamicTranslator\Support\Hooks;

/**
 * Element facts shared by every pass over the rendered HTML.
 *
 * Both the segmenter and the link rewriter open "skip regions" when an element
 * opts out, so they have to agree on two things: what opting out looks like, and
 * which elements can hold a subtree at all. An element that never emits a closing
 * tag must never open a region, or everything after it is silently skipped.
 */
final class ElementRules
{
    /**
     * Void elements, which never have a closing tag.
     */
    private const VOID = [
        'AREA',
        'BASE',
        'BR',
        'COL',
        'EMBED',
        'HR',
        'IMG',
        'INPUT',
        'LINK',
        'META',
        'PARAM',
        'SOURCE',
        'TRACK',
        'WBR',
    ];

    /**
     * Elements the tokenizer swallows whole.
     *
     * {@see HtmlProcessor} reports these as a single token: their content is
     * the token's modifiable text and no closing tag is ever emitted.
     */
    private const RAWTEXT = [
        'SCRIPT',
        'STYLE',
        'TEXTAREA',
        'TITLE',
        'IFRAME',
        'XMP',
        'NOEMBED',
        'NOFRAMES',
        'PLAINTEXT',
    ];

    /**
     * Elements that live inside a sentence rather than around it.
     *
     * Text either side of one of these belongs to the same sentence and has to be
     * translated as one string. Anything not listed here ends the sentence.
     */
    private const INLINE = [
        'A',
        'ABBR',
        'B',
        'BDI',
        'BDO',
        'BR',
        'CITE',
        'DATA',
        'DEL',
        'DFN',
        'EM',
        'I',
        'INS',
        'KBD',
        'MARK',
        'Q',
        'S',
        'SAMP',
        'SMALL',
        'SPAN',
        'STRONG',
        'SUB',
        'SUP',
        'TIME',
        'U',
        'VAR',
        'WBR',
    ];

    /**
     * Elements whose subtree is furniture rather than page content.
     *
     * The control panel bar and developer tools render their own interfaces into the front end
     * for logged-in users. Those strings are already localized, no visitor
     * ever sees them, and sending them to a provider bills for the privilege of
     * storing an admin menu in the translation memory.
     */
    private const EXCLUDED_IDS = [
        'wpadminbar',
        'query-monitor',
        'query-monitor-main',
    ];

    /**
     * Classes whose text is a glyph name rather than prose.
     *
     * Ligature icon fonts render the text "search" as a magnifying glass, so a
     * translated node becomes the wrong icon or a literal word. Anything a
     * particular plugin marks up as data -- a price, a counter -- is added by
     * that plugin's integration through `translator_exclude_classes`.
     */
    private const EXCLUDED_CLASSES = [
        'notranslate',

        // Ligature icon fonts.
        'material-icons',
        'material-icons-outlined',
        'material-symbols-outlined',
        'material-symbols-rounded',
        'material-symbols-sharp',
    ];

    /**
     * Every filtered list at once, for a pass that asks about many elements.
     *
     * The three questions below each go through a filter, and a walker asks
     * them for every tag in the document: several thousand dispatches on a
     * long page to be told the same three lists. A walker takes one of these
     * at the top and hands it back on each call, so the site is asked once
     * per document rather than once per element.
     *
     * @return array{inline: string[], classes: string[], ids: string[]}
     */
    public static function snapshot(): array
    {
        return [
            'inline' => self::inlineTags(),
            'classes' => self::excludedClasses(),
            'ids' => self::excludedIds(),
        ];
    }

    /**
     * Whether an element sits inside a sentence.
     *
     * @param  string  $tag  Upper-case tag name.
     * @param  array{inline: string[], classes: string[], ids: string[]}|null  $snapshot  Lists from {@see snapshot()}, or null to ask the filters.
     */
    public static function isInline(string $tag, ?array $snapshot = null): bool
    {
        return in_array($tag, $snapshot['inline'] ?? self::inlineTags(), true);
    }

    /**
     * CSS classes that opt an element's subtree out, lower-case.
     *
     * @return string[]
     */
    public static function excludedClasses(): array
    {
        /**
         * Filter the list of CSS classes that exclude an element's subtree.
         *
         * @param  string[]  $excluded  Excluded class names.
         */
        $excluded = (array) Hooks::filter('translator_exclude_classes', self::EXCLUDED_CLASSES);

        return array_map('strtolower', array_map('strval', $excluded));
    }

    /**
     * Element ids that opt their subtree out, lower-case.
     *
     * @return string[]
     */
    public static function excludedIds(): array
    {
        /**
         * Filter the element ids whose subtree is left untranslated.
         *
         * @param  string[]  $excluded  Element ids, without a leading hash.
         */
        $excluded = (array) Hooks::filter('translator_exclude_ids', self::EXCLUDED_IDS);

        return array_map('strtolower', array_map('strval', $excluded));
    }

    /**
     * Every element treated as part of a sentence, upper-case.
     *
     * @return string[]
     */
    public static function inlineTags(): array
    {
        /**
         * Filter the elements treated as part of a sentence.
         *
         * @param  string[]  $inline  Upper-case tag names.
         */
        return array_values(array_filter((array) Hooks::filter('translator_inline_elements', self::INLINE), 'is_string'));
    }

    /**
     * Whether an element is void, and so can only ever be a marker in a sentence.
     *
     * @param  string  $tag  Upper-case tag name.
     */
    public static function isVoid(string $tag): bool
    {
        return in_array($tag, self::VOID, true);
    }

    /**
     * Whether an opening tag can contain tokens that still need skipping.
     *
     * @param  HtmlProcessor  $processor  Processor positioned on an opening tag.
     * @param  string  $tag  Upper-case tag name.
     */
    public static function hasSubtree(HtmlProcessor $processor, string $tag): bool
    {
        return ! $processor->hasSelfClosingFlag()
            && ! in_array($tag, self::VOID, true)
            && ! in_array($tag, self::RAWTEXT, true);
    }

    /**
     * Whether the tokenizer swallows this element whole.
     *
     * @param  string  $tag  Upper-case tag name.
     */
    public static function isRawtext(string $tag): bool
    {
        return in_array($tag, self::RAWTEXT, true);
    }

    /**
     * Whether the current element opts its subtree out of translation.
     *
     * An element opts out with `translate="no"`, `data-translator-ignore`, an
     * excluded class such as `notranslate`, or an excluded id such as the admin bar.
     *
     * @param  HtmlProcessor  $processor  Processor positioned on an opening tag.
     * @param  string  $tag  Upper-case tag name.
     * @param  array{inline: string[], classes: string[], ids: string[]}|null  $snapshot  Lists from {@see snapshot()}, or null to ask the filters.
     */
    public static function isExcluded(HtmlProcessor $processor, string $tag = '', ?array $snapshot = null): bool
    {
        $ignore = $processor->attribute('data-translator-ignore');
        if ($ignore !== null) {
            return true;
        }

        // The document-level translate="no" is aimed at Chrome's translate bar and
        // is written by our own SEO manager, so honouring it here would skip the page.
        if ($tag !== 'HTML' && strtolower((string) $processor->attribute('translate')) === 'no') {
            return true;
        }

        if (self::hasExcludedId($processor, $snapshot['ids'] ?? null)) {
            return true;
        }

        $class = $processor->attribute('class');
        if (is_string($class)) {
            $classes = preg_split('/\s+/', strtolower(trim($class)));
            $classes = $classes === false ? [] : $classes;

            if (array_intersect($classes, $snapshot['classes'] ?? self::excludedClasses()) !== []) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the element's id is on the excluded list.
     *
     * @param  HtmlProcessor  $processor  Processor positioned on an opening tag.
     * @param  string[]|null  $excluded  Excluded ids, or null to ask the filter.
     */
    private static function hasExcludedId(HtmlProcessor $processor, ?array $excluded = null): bool
    {
        $id = $processor->attribute('id');
        if (! is_string($id) || $id === '') {
            return false;
        }

        return in_array(strtolower(trim($id)), $excluded ?? self::excludedIds(), true);
    }
}
