<?php

declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Support;

/**
 * Developer extension points.
 *
 * Every tunable value in the addon passes through {@see Hooks::filter()} so a
 * site can adjust it from a service provider without forking the addon:
 *
 *     Hooks::addFilter('translator_formality', fn ($register, $locale) => 'more');
 */
final class Hooks
{
    /** @var array<string, array<int, array<int, callable>>> */
    private static array $filters = [];

    public static function addFilter(string $name, callable $callback, int $priority = 10): void
    {
        self::$filters[$name][$priority][] = $callback;
    }

    /**
     * @param  mixed  $value
     * @param  mixed  ...$args
     * @return mixed
     */
    public static function filter(string $name, $value, ...$args)
    {
        if (empty(self::$filters[$name])) {
            return $value;
        }

        ksort(self::$filters[$name]);

        foreach (self::$filters[$name] as $callbacks) {
            foreach ($callbacks as $callback) {
                $value = $callback($value, ...$args);
            }
        }

        return $value;
    }

    public static function flush(): void
    {
        self::$filters = [];
    }
}
