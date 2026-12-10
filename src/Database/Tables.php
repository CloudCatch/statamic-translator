<?php
declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Database;

/**
 * Table names, so the prefix is configured in one place.
 */
final class Tables
{
    public static function segments(): string
    {
        return self::prefix() . 'segments';
    }

    public static function translations(): string
    {
        return self::prefix() . 'translations';
    }

    public static function slugs(): string
    {
        return self::prefix() . 'slugs';
    }

    public static function pageModes(): string
    {
        return self::prefix() . 'page_modes';
    }

    private static function prefix(): string
    {
        return (string) config('translator.table_prefix', 'translator_');
    }
}
