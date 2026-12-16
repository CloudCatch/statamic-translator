<?php

declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Support;

/**
 * XML escaping for the XLIFF writer.
 */
final class Xml
{
    public static function escape(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_XML1 | ENT_SUBSTITUTE, 'UTF-8');
    }
}
