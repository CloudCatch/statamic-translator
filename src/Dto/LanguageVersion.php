<?php

declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Dto;

/**
 * Per-object, per-language rendering mode.
 */
final class LanguageVersion
{
    public const MODE_AUTO = 'auto';

    public const MODE_CUSTOM = 'custom';

    public const MODE_LINKED = 'linked';

    public const MODE_DISABLED = 'disabled';

    /**
     * How one object should be rendered in one target language.
     *
     * @param  string  $locale  Target locale.
     * @param  string  $mode  One of the MODE_* constants.
     * @param  string|null  $object_id  Alternate object id for custom or linked mode.
     */
    public function __construct(
        public readonly string $locale,
        public readonly string $mode = self::MODE_AUTO,
        public readonly ?string $object_id = null
    ) {}

    /**
     * Valid mode identifiers.
     *
     * @return string[]
     */
    public static function modes(): array
    {
        return [self::MODE_AUTO, self::MODE_CUSTOM, self::MODE_LINKED, self::MODE_DISABLED];
    }
}
