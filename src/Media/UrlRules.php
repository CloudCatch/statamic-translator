<?php

declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Media;

use CloudCatch\StatamicTranslator\Support\Locales;

/**
 * Files that are not in the Media Library, and what each language shows instead.
 *
 * {@see MediaMap} answers for uploads: it knows every size an upload was cut to and
 * pairs them up. Plenty of what a page shows was never uploaded here, though.
 * A video on YouTube, a brochure on a file host, a badge the theme ships, an
 * image on another site. For those there is nothing to pair, only an address
 * and the address to use in its place, and that is all a rule is:
 *
 *     [ 'url' => 'https://youtu.be/dQw4w9WgXcQ', 'locale' => 'es', 'replacement' => 'https://youtu.be/9bZkp7q19f0' ]
 *
 * A rule names a language, or leaves it empty for every language.
 *
 * The rules live in the plugin's settings, which every request has already
 * read, so a page pays no query to learn that there are none.
 */
final class UrlRules
{
    /**
     * Most rules a site may keep.
     *
     * Every translated page reads the whole list. It is a list for the
     * exceptions, not a second Media Library.
     */
    public const MAX_RULES = 200;

    /**
     * Longest an address may be.
     */
    public const MAX_LENGTH = 2000;

    /**
     * Keep only rules that name two usable addresses for a language the site serves.
     *
     * @param  array<int, mixed>  $rules  Rules as submitted.
     * @param  string[]  $enabled  Enabled target locales.
     * @return array<int, array{url:string, locale:string, replacement:string}>
     */
    public static function sanitize(array $rules, array $enabled): array
    {
        $clean = [];
        $seen = [];

        foreach ($rules as $rule) {
            if (count($clean) >= self::MAX_RULES) {
                break;
            }

            if (! is_array($rule)) {
                continue;
            }

            $url = self::clean($rule['url'] ?? '');
            $replacement = self::clean($rule['replacement'] ?? '');

            if (! self::isAddress($url) || ! self::isAddress($replacement) || $url === $replacement) {
                continue;
            }

            $locale = Locales::normalize((string) ($rule['locale'] ?? ''));

            if ($locale !== '' && ! in_array($locale, $enabled, true)) {
                continue;
            }

            // The same address twice for one language would be two answers to
            // one question. Compared as the page pass compares them, so the
            // same file under http and https is one rule.
            $key = self::key($url, 'localhost').'|'.$locale;

            if (isset($seen[$key])) {
                continue;
            }

            $seen[$key] = true;

            $clean[] = [
                'url' => $url,
                'locale' => $locale,
                'replacement' => $replacement,
            ];
        }

        return $clean;
    }

    /**
     * Whether a string is an address a rule can be about.
     *
     * A whole address, or a path from the root of this site. Nothing else:
     * a rule's replacement is written into `src` and `href`, so a scheme
     * that runs script has no business here, and a relative path would mean
     * something different on every page.
     *
     * @param  string  $address  Address, as {@see self::clean()} leaves it.
     */
    public static function isAddress(string $address): bool
    {
        if ($address === '' || strlen($address) > self::MAX_LENGTH) {
            return false;
        }

        if (preg_match('/[\s<>"\\\\\x00-\x1f\x7f]/', $address) === 1) {
            return false;
        }

        return self::canonical(substr($address, 0, strcspn($address, '?#')), 'localhost') !== '';
    }

    /**
     * The replacements that apply in one language, keyed for lookup.
     *
     * A rule for the language itself outranks one for every language.
     *
     * @param  array<int, array{url:string, locale:string, replacement:string}>  $rules  Sanitized rules.
     * @param  string  $locale  Target locale.
     * @param  string  $site  This site's host, for rules written as a path.
     * @return array<string, string>
     */
    public static function resolve(array $rules, string $locale, string $site): array
    {
        $locale = Locales::normalize($locale);
        $specific = [];
        $general = [];

        foreach ($rules as $rule) {
            if ($rule['locale'] !== $locale && $rule['locale'] !== '') {
                continue;
            }

            $key = self::key($rule['url'], $site);

            if ($key === '') {
                continue;
            }

            if ($rule['locale'] === '') {
                $general[$key] ??= $rule['replacement'];
            } else {
                $specific[$key] ??= $rule['replacement'];
            }
        }

        return $specific + $general;
    }

    /**
     * An address without the part that says how it was fetched.
     *
     * `http://Example.com/a.png`, `https://example.com/a.png` and
     * `//example.com/a.png` are one file, and so is `/a.png` on this site.
     * All four become `//example.com/a.png`.
     *
     * @param  string  $path  Address with no query string or fragment.
     * @param  string  $site  This site's host, or an empty string when unknown.
     * @return string Empty when the address names no host and no root path.
     */
    public static function canonical(string $path, string $site): string
    {
        if (str_starts_with($path, '//')) {
            $rest = substr($path, 2);
        } elseif (strncasecmp($path, 'https://', 8) === 0) {
            $rest = substr($path, 8);
        } elseif (strncasecmp($path, 'http://', 7) === 0) {
            $rest = substr($path, 7);
        } elseif (str_starts_with($path, '/')) {
            return $site === '' ? '' : '//'.$site.$path;
        } else {
            return '';
        }

        $slash = strpos($rest, '/');
        $host = $slash === false ? $rest : substr($rest, 0, $slash);

        if ($host === '') {
            return '';
        }

        return '//'.strtolower($host).($slash === false ? '/' : substr($rest, $slash));
    }

    /**
     * What a rule's address is looked up by.
     *
     * @param  string  $url  Address as the rule states it.
     * @param  string  $site  This site's host.
     */
    private static function key(string $url, string $site): string
    {
        $video = VideoAddress::parse($url);

        if ($video !== null) {
            return $video->key();
        }

        // A fragment never reaches the server, so it is not part of which file.
        $fragment = strpos($url, '#');
        $url = $fragment === false ? $url : substr($url, 0, $fragment);
        $cut = strcspn($url, '?');
        $address = self::canonical(substr($url, 0, $cut), $site);

        return $address === '' ? '' : $address.substr($url, $cut);
    }

    /**
     * One side of a rule as it will be compared and written.
     *
     * An address copied out of a page's source has its ampersands written as
     * entities. The page pass reads attributes decoded, so the rule is too.
     *
     * @param  mixed  $address  Address as submitted.
     */
    public static function clean($address): string
    {
        if (! is_string($address)) {
            return '';
        }

        return str_replace(['&amp;', '&#038;', '&#38;'], '&', trim($address));
    }
}
