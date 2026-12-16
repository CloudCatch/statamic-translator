<?php

declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Dto;

/**
 * Lifecycle status of a stored translation.
 */
enum TranslationStatus: string
{
    case Pending = 'pending';
    case Translated = 'translated';
    case Manual = 'manual';
    case Stale = 'stale';
    case Failed = 'failed';

    /**
     * All status values as strings.
     *
     * @return string[]
     */
    public static function values(): array
    {
        return array_map(static fn (self $s): string => $s->value, self::cases());
    }
}
