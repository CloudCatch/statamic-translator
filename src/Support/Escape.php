<?php

declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Support;

/**
 * Output escaping for the markup the addon writes itself.
 */
final class Escape
{
    public static function html(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    public static function attr(string $text): string
    {
        return self::html($text);
    }

    /**
     * A URL safe to put in an href or src: web and relative addresses only, entity-escaped.
     */
    public static function url(string $url): string
    {
        $url = trim($url);

        if ($url === '') {
            return '';
        }

        if (preg_match('#^([a-z][a-z0-9+.-]*):#i', $url, $scheme) === 1 && ! in_array(strtolower($scheme[1]), ['http', 'https', 'mailto', 'tel'], true)) {
            return '';
        }

        return self::html($url);
    }
}
