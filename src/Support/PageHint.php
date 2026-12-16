<?php

declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Support;

/**
 * What a page is about, in a sentence or two, for a translation service to read.
 *
 * A navigation label, a button, an image's alt text: most of what a page sends
 * for translation is a handful of words with nothing around them, and a
 * handful of words is ambiguous in any language. "Home" is a place or a
 * section; "Book" is a verb or a noun; "Table" is furniture or data. A human
 * translator would glance at the page. This is that glance: the page's title
 * and description, which the service can read for context without translating
 * or billing them.
 *
 * Deliberately content rather than instruction. The services that accept a
 * hint are tuned to read surrounding prose, not commands, and "this is a
 * button label" would do more harm than good.
 */
final class PageHint
{
    /**
     * Longest hint kept, in characters.
     *
     * A title and a meta description fit comfortably; a page that stuffs its
     * description with keywords does not get to send a paragraph.
     */
    private const MAX_LENGTH = 600;

    /**
     * The hint for a rendered document, or '' when it has no title or description.
     *
     * @param  string  $html  Full page HTML.
     */
    public static function fromHtml(string $html): string
    {
        // Only the head carries what is wanted; stopping there keeps the regexes
        // off a megabyte of body on every page that needs one.
        $head_end = stripos($html, '</head>');
        $head = $head_end === false ? substr($html, 0, 65536) : substr($html, 0, $head_end);

        $parts = [];

        if (preg_match('#<title[^>]*>(.*?)</title>#is', $head, $m) === 1) {
            $parts[] = self::clean($m[1]);
        }

        $description = self::meta($head, 'description');
        if ($description === '') {
            $description = self::meta($head, 'og:description');
        }

        if ($description !== '') {
            $parts[] = $description;
        }

        $parts = array_values(array_filter($parts, static fn (string $part): bool => $part !== ''));

        if ($parts === []) {
            return '';
        }

        $hint = implode(' ', $parts);

        return mb_strlen($hint) > self::MAX_LENGTH
            ? rtrim(mb_substr($hint, 0, self::MAX_LENGTH))
            : $hint;
    }

    /**
     * The content of one meta tag, by its name or property.
     *
     * @param  string  $head  Document head.
     * @param  string  $key  Value of the name= or property= attribute.
     */
    private static function meta(string $head, string $key): string
    {
        $quoted = preg_quote($key, '#');

        // Attribute order is not fixed: WordPress and SEO plugins disagree on
        // whether name or content comes first.
        $patterns = [
            '#<meta\b[^>]*\b(?:name|property)\s*=\s*["\']'.$quoted.'["\'][^>]*\bcontent\s*=\s*["\']([^"\']*)["\']#i',
            '#<meta\b[^>]*\bcontent\s*=\s*["\']([^"\']*)["\'][^>]*\b(?:name|property)\s*=\s*["\']'.$quoted.'["\']#i',
        ];

        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $head, $m) === 1) {
                return self::clean($m[1]);
            }
        }

        return '';
    }

    /**
     * Plain prose from a fragment of markup: tags gone, entities decoded, whitespace collapsed.
     *
     * @param  string  $text  Raw text from the document.
     */
    private static function clean(string $text): string
    {
        $text = (string) preg_replace('/<[^>]*>/', ' ', $text);
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = (string) preg_replace('/\s+/u', ' ', $text);

        return trim($text);
    }
}
