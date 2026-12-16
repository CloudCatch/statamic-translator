<?php

declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Support;

/**
 * Translates the addon's own interface strings when a translator is available.
 *
 * The core classes are also exercised without an application, where Laravel's
 * translator does not exist, so they fall back to the English source.
 */
final class Text
{
    /**
     * @param  array<string, scalar>  $replace
     */
    public static function t(string $text, array $replace = []): string
    {
        if (function_exists('app') && app()->bound('translator')) {
            $translated = __($text, $replace);

            return is_string($translated) ? $translated : $text;
        }

        return $replace === [] ? $text : strtr($text, array_combine(
            array_map(static fn (string $key): string => ':'.$key, array_keys($replace)),
            array_map('strval', $replace)
        ));
    }
}
