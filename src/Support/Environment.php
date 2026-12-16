<?php

declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Support;

/**
 * Reads deployment configuration from the environment.
 */
final class Environment
{
    public static function get(string $name): string
    {
        if ($name === '') {
            return '';
        }

        $value = $_ENV[$name] ?? $_SERVER[$name] ?? getenv($name);

        return is_string($value) ? trim($value) : '';
    }

    /**
     * Kept for parity with the WordPress edition, where a setting can also be a PHP constant.
     */
    public static function constant(string $name): string
    {
        if ($name === '' || ! defined($name)) {
            return '';
        }

        $value = constant($name);

        return is_string($value) ? trim($value) : '';
    }

    public static function flag(string $name): bool
    {
        $value = self::get($name);

        if ($value === '' && defined($name)) {
            $value = constant($name);
        }

        if (is_bool($value)) {
            return $value;
        }

        return is_scalar($value) && in_array(strtolower(trim((string) $value)), ['1', 'true', 'yes', 'on'], true);
    }
}
