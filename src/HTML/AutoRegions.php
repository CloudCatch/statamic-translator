<?php

declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\HTML;

/**
 * Template text a hand-written page asks to have translated automatically.
 *
 * A page that is written by hand is served as written, so the text in its template (headings, buttons,
 * menus) stays in the source language. A template can say which of that text should still be translated:
 *
 *   {{ translator:auto }} <h2>Welcome</h2> <a href="/docs">Read the docs</a> {{ /translator:auto }}
 *
 * The tag writes the content between two comments. This class finds them: it translates what is between
 * the pair when the page is hand-written, and on every other page just takes the comments out, since
 * those pages are either translated whole or not translated at all.
 */
final class AutoRegions
{
    private const PATTERN = '/<!--translator:auto-->(.*?)<!--\/translator:auto-->/s';

    public const OPEN = '<!--translator:auto-->';

    public const CLOSE = '<!--/translator:auto-->';

    public function has(string $html): bool
    {
        return str_contains($html, self::OPEN);
    }

    /**
     * Translate each marked region with the given function, and remove the markers.
     *
     * @param  callable(string): string  $translate  Takes a fragment of HTML, returns it translated.
     */
    public function translate(string $html, callable $translate): string
    {
        if (! $this->has($html)) {
            return $html;
        }

        $out = preg_replace_callback(self::PATTERN, static fn (array $m): string => $translate($m[1]), $html);

        return $this->strip(is_string($out) ? $out : $html);
    }

    /**
     * Remove the markers and keep what is between them.
     */
    public function strip(string $html): string
    {
        if (! $this->has($html)) {
            return $html;
        }

        $out = preg_replace(self::PATTERN, '$1', $html);

        // A marker left open, or a stray close, is dropped rather than shown in the page's source.
        return str_replace([self::OPEN, self::CLOSE], '', is_string($out) ? $out : $html);
    }
}
