<?php

declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Support;

/**
 * Normalizes source text for stable identity/lookup.
 *
 * Normalization is intentionally conservative: it collapses insignificant
 * whitespace but preserves meaningful punctuation and casing so that distinct
 * strings keep distinct identities.
 */
final class TextNormalizer
{
    /**
     * Normalize a string for hashing/lookup.
     *
     * - Normalizes CRLF/CR to LF.
     * - Collapses runs of whitespace (including non-breaking spaces) to one space.
     * - Trims leading/trailing whitespace.
     *
     * @param  string  $text  Raw text.
     * @return string Normalized text.
     */
    public function normalize(string $text): string
    {
        // Normalize newlines.
        $text = str_replace(["\r\n", "\r"], "\n", $text);

        // Treat non-breaking spaces and other unicode spaces as whitespace.
        $text = str_replace(["\xC2\xA0", "\xE2\x80\xAF", "\xE2\x80\x89"], ' ', $text);

        // Collapse any run of whitespace to a single space.
        $collapsed = preg_replace('/\s+/u', ' ', $text);
        if ($collapsed === null) {
            // Fallback for invalid UTF-8: use the non-unicode variant.
            $collapsed = preg_replace('/\s+/', ' ', $text) ?? $text;
        }

        return trim($collapsed);
    }

    /**
     * Whether a string contains at least one letter and is therefore worth translating.
     *
     * Pure numbers, currency amounts, and punctuation are skipped. An amount is
     * skipped even when it carries a magnitude letter -- "$375B" is a figure, not
     * a word -- so a stat tile with nothing but a sum never costs a provider call.
     *
     * @param  string  $text  Raw text.
     */
    public function isTranslatable(string $text): bool
    {
        $trimmed = trim((new CurrencyProtector)->protect($text));
        $trimmed = trim((string) preg_replace('/__LTM\d+__/', '', $trimmed));
        if ($trimmed === '') {
            return false;
        }

        if (preg_match('/\p{L}/u', $trimmed) === 1) {
            return true;
        }

        // Fallback when the PCRE unicode engine is unavailable.
        return preg_match('/[A-Za-z]/', $trimmed) === 1;
    }
}
