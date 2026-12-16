<?php

declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Providers;

use CloudCatch\StatamicTranslator\HTML\InlineMarkup;

/**
 * Glossary rules as Microsoft Translator's inline dynamic dictionary.
 *
 * Microsoft has no glossary resource to sync; instead a request may wrap a
 * phrase in `<mstrans:dictionary translation="…">phrase</mstrans:dictionary>`
 * and the engine translates around it, inflecting and placing the given
 * translation. So the site's glossary reaches Microsoft the same way it
 * reaches DeepL -- as the real word, not a mask -- with no job, no state and
 * nothing to fall out of date.
 *
 * Microsoft honours the markup only when English is one side of the pair and
 * the source language is named rather than detected; the provider names it.
 */
final class MicrosoftDynamicDictionary
{
    private const OPEN = '<mstrans:dictionary translation="%s">';

    private const CLOSE = '</mstrans:dictionary>';

    /**
     * Wrap every glossary term in the text that has a translation of its own.
     *
     * Kept-as-written rules are already masks by the time text gets here, so
     * an entry mapping a term to itself is skipped rather than wrapped twice.
     *
     * @param  string  $text  Text as it will be sent, markers and entities included.
     * @param  array<string, string>  $entries  Term => translation for the target language.
     * @param  bool  $is_html  Whether the request is in HTML mode, where plain
     *                         strings have been entity-encoded and tags must not
     *                         be written into.
     */
    public static function apply(string $text, array $entries, bool $is_html): string
    {
        $entries = array_filter(
            $entries,
            static fn (string $translation, string $term): bool => $term !== '' && $translation !== '' && $term !== $translation,
            ARRAY_FILTER_USE_BOTH
        );

        if ($entries === []) {
            return $text;
        }

        if (! $is_html) {
            return self::wrap($text, $entries, false);
        }

        // Only the text between tags: a term inside an attribute -- `<a
        // title="cart">` -- must stay an attribute, and a tag must stay a tag.
        $parts = preg_split('/(<[^>]*>)/', $text, -1, PREG_SPLIT_DELIM_CAPTURE);

        if (! is_array($parts)) {
            return $text;
        }

        foreach ($parts as $index => $part) {
            if ($part === '' || $part[0] === '<') {
                continue;
            }

            $parts[$index] = self::wrap($part, $entries, true);
        }

        return implode('', $parts);
    }

    /**
     * Remove any dictionary markup an engine echoed back instead of consuming.
     *
     * @param  string  $text  Translated text.
     */
    public static function strip(string $text): string
    {
        if (! str_contains($text, 'mstrans:dictionary')) {
            return $text;
        }

        return (string) preg_replace('#</?mstrans:dictionary[^>]*>#i', '', $text);
    }

    /**
     * Wrap whole-word occurrences of each term in a run of text.
     *
     * Longer terms first, so "Acme Cloud" is wrapped before "Acme" can claim
     * half of it. Matching is case-insensitive like the protector's, but the
     * text wrapped is the text as written, which is what Microsoft compares.
     *
     * @param  string  $text  Run of text with no tags in it.
     * @param  array<string, string>  $entries  Term => translation.
     * @param  bool  $encoded  Whether the text is entity-encoded.
     */
    private static function wrap(string $text, array $entries, bool $encoded): string
    {
        uksort($entries, static fn (string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a));

        // Each wrapped phrase is parked behind a control-character token until
        // every term has had its turn, so a shorter term can never match
        // inside the markup, or the phrase, of a longer one.
        $parked = [];

        foreach ($entries as $term => $translation) {
            $needle = $encoded ? InlineMarkup::encode($term) : $term;
            $open = sprintf(self::OPEN, InlineMarkup::encode($translation));
            $pattern = '/'.self::boundary($needle, true).preg_quote($needle, '/').self::boundary($needle, false).'/iu';

            $wrapped = preg_replace_callback(
                $pattern,
                static function (array $hit) use ($open, &$parked): string {
                    $token = "\x00".count($parked)."\x00";
                    $parked[$token] = $open.$hit[0].self::CLOSE;

                    return $token;
                },
                $text
            );

            if (is_string($wrapped)) {
                $text = $wrapped;
            }
        }

        return $parked === [] ? $text : strtr($text, $parked);
    }

    /**
     * Word boundary for a term, omitted when its edge is not a word character.
     *
     * @param  string  $term  Term as it will be matched.
     * @param  bool  $leading  Whether this is the boundary before the term.
     */
    private static function boundary(string $term, bool $leading): string
    {
        $edge = $leading ? mb_substr($term, 0, 1) : mb_substr($term, -1);

        return preg_match('/\w/u', $edge) === 1 ? '\b' : '';
    }
}
