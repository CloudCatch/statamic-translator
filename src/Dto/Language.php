<?php

declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Dto;

/**
 * A configured language.
 */
final class Language
{
    /**
     * A language that visitors can switch the site into.
     *
     * @param  string  $locale  Short locale/prefix, e.g. "es".
     * @param  string  $label  Human-readable name, e.g. "Spanish".
     * @param  string  $html_lang  Value for the html lang attribute, e.g. "es".
     */
    public function __construct(
        public readonly string $locale,
        public readonly string $label,
        public readonly string $html_lang
    ) {}
}
