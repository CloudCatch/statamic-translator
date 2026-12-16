<?php

declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Memory;

use CloudCatch\StatamicTranslator\HTML\ElementRules;
use CloudCatch\StatamicTranslator\HTML\HtmlProcessor;
use CloudCatch\StatamicTranslator\HTML\InlineMarkup;

/**
 * Translates Weglot's inline markup into ours, so a site leaving Weglot keeps
 * every translation it already paid for.
 *
 * Weglot exports a sentence with inline elements much as we store one: the
 * real attributes are stripped and each element is numbered in document order.
 * Only the spelling differs. Weglot writes
 *
 *     Read our <a wg-1="">pricing guide</a> today.
 *
 * where our memory holds
 *
 *     Read our <a data-lt="0">pricing guide</a> today.
 *
 * Numbering starts at one rather than zero, the number is the attribute name
 * rather than its value, and the text between markers is raw rather than
 * character-encoded. Each of those is mechanical to undo; once undone, the
 * string hashes to the same identity our own segmenter produces for the same
 * paragraph, and the translation is found on the next page render.
 */
final class WeglotMarkup
{
    /**
     * Attribute name prefix Weglot numbers inline elements with.
     */
    private const PREFIX = 'wg-';

    /**
     * Whether a string carries Weglot inline markers.
     *
     * @param  string  $text  Source or translation text.
     */
    public static function hasMarkers(string $text): bool
    {
        return preg_match('/<[a-z][a-z0-9]*\s+wg-\d+\s*=/i', $text) === 1;
    }

    /**
     * Rewrite Weglot markers as our own.
     *
     * Text without Weglot markers is returned untouched, so this is safe to
     * call on every string of a file that may or may not have come from Weglot.
     *
     * @param  string  $text  Text with `wg-N` markers.
     */
    public static function toMarkers(string $text): string
    {
        if (! self::hasMarkers($text) || ! class_exists(HtmlProcessor::class)) {
            return $text;
        }

        $processor = new HtmlProcessor($text);
        $out = '';

        while ($processor->nextToken()) {
            if ((string) $processor->tokenType() !== '#tag') {
                $out .= InlineMarkup::encode($processor->modifiableText());

                continue;
            }

            $tag = strtoupper((string) $processor->tag());

            if ($processor->isTagCloser()) {
                $out .= InlineMarkup::close($tag);

                continue;
            }

            $index = self::index($processor);

            if ($index === null) {
                // An element Weglot did not number is one it did not treat as a
                // marker. Kept as a bare tag so both sides of the unit still agree.
                $out .= sprintf('<%s>', strtolower($tag));

                continue;
            }

            $out .= ElementRules::isVoid($tag)
                ? InlineMarkup::void($tag, $index)
                : InlineMarkup::open($tag, $index);
        }

        return $out;
    }

    /**
     * Our marker number for the element under the cursor, or null when Weglot
     * left it unnumbered.
     *
     * @param  HtmlProcessor  $processor  Processor positioned on an opening tag.
     */
    private static function index(HtmlProcessor $processor): ?int
    {
        $names = $processor->attributeNamesWithPrefix(self::PREFIX);

        if (! is_array($names) || $names === []) {
            return null;
        }

        $number = substr((string) $names[0], strlen(self::PREFIX));

        if (! ctype_digit($number) || (int) $number < 1) {
            return null;
        }

        return (int) $number - 1;
    }
}
