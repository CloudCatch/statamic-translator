<?php

declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Support;

use CloudCatch\StatamicTranslator\HTML\InlineMarkup;

/**
 * Keeps monetary amounts out of the hands of a translation provider.
 *
 * Machine translators localize money: DeepL turns "$13.50" into "13,50 €" on the
 * way to French. It converts the notation but not the value, so a page ends up
 * quoting a dollar figure with a euro sign — a wrong price rather than a clumsy
 * one. Nothing about an amount needs translating, so each one is swapped for an
 * opaque token before the text is sent and put back verbatim afterwards.
 *
 * Unlike {@see TermProtector} the things being protected are discovered in the
 * text rather than configured, so an instance carries the amounts it found and
 * belongs to exactly one segment.
 */
final class CurrencyProtector
{
    /**
     * Currency codes recognised beside a number.
     */
    private const CODES = 'USD|EUR|GBP|CAD|AUD|NZD|JPY|CHF|CNY|INR|MXN|BRL|SEK|NOK|DKK|ZAR|PLN|SGD|HKD';

    /**
     * A number that begins and ends with a digit, so trailing sentence punctuation stays outside.
     */
    private const NUMBER = '\d(?:[\d.,]*\d)?';

    /**
     * A magnitude glued to the number: "$375B", "$1.2M", "€2bn", "$500K".
     *
     * Letters only, and only when nothing word-like follows, so "$5Beta" is
     * five dollars and a word. A spelled-out "million" is left to the
     * translator, which is right: Spanish has no "B" for billion.
     */
    private const MAGNITUDE = '(?:(?:bn|mn|tn|[KMBT])(?![\p{L}\d]))?';

    /**
     * Amounts found in this segment, in the order they were replaced.
     *
     * @var string[]
     */
    private array $amounts = [];

    /**
     * Replace every monetary amount with a token.
     *
     * @param  string  $text  Source text.
     */
    public function protect(string $text): string
    {
        $this->amounts = [];

        if ($text === '') {
            return $text;
        }

        $replaced = preg_replace_callback(
            $this->pattern(),
            function (array $found): string {
                $this->amounts[] = $found[0];

                return $this->token(count($this->amounts) - 1);
            },
            $text
        );

        return is_string($replaced) ? $replaced : $text;
    }

    /**
     * Put every amount back, spelled as the source spelled it.
     *
     * @param  string  $text  Translated text.
     */
    public function restore(string $text): string
    {
        foreach ($this->amounts as $index => $amount) {
            // A callback, because "$13.50" in a replacement string would be read as
            // a backreference rather than a price.
            $replaced = preg_replace_callback(
                '/'.preg_quote($this->token($index), '/').'/i',
                static fn (): string => $amount,
                $text
            );

            if (is_string($replaced)) {
                $text = $replaced;
            }
        }

        return $text;
    }

    /**
     * Whether the provider handed back every token it was given.
     *
     * A dropped token means the amount would vanish from the page, which is worse
     * than the currency being relabelled, so the caller falls back to the source.
     *
     * @param  string  $text  Translated text, before restoring.
     */
    public function survived(string $text): bool
    {
        foreach (array_keys($this->amounts) as $index) {
            if (! str_contains(strtolower($text), strtolower($this->token($index)))) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether this segment held any amount at all.
     */
    public function isActive(): bool
    {
        return $this->amounts !== [];
    }

    /**
     * The placeholder standing in for an amount.
     *
     * Shaped like {@see TermProtector}'s token but distinct from it, so restoring
     * one never disturbs the other.
     *
     * @param  int  $index  Amount index.
     */
    private function token(int $index): string
    {
        return '__LTM'.$index.'__';
    }

    /**
     * The expression matching a monetary amount.
     *
     * Covers a currency symbol or ISO code on either side of the number, which is
     * the difference between "$13.50", "13,50 €" and "13.50 USD", with or without
     * a magnitude letter on the number.
     *
     * A symbol may sit in an inline element of its own -- a stat tile's
     * `<sup>$</sup>375B` -- which reaches this code as a marker around the
     * symbol. The whole of it is the amount: taking only `$</sup>375B` would
     * leave the provider an opening marker with no partner, and the figure is
     * no less a dollar figure for the typography.
     */
    private function pattern(): string
    {
        $number = self::NUMBER.self::MAGNITUDE;
        $codes = self::CODES;
        $marker = InlineMarkup::ATTRIBUTE;

        $symbol = '(?:<(?<tag>[a-z][a-z0-9]*) '.$marker.'="\d+">\h*\p{Sc}\h*<\/\k<tag>>|\p{Sc})';

        $pattern = '/'.$symbol.'\h?'.$number
            .'|(?<!%)'.$number.'\h?\p{Sc}'
            .'|\b(?:'.$codes.')\h?'.$number
            .'|'.$number.'\h?(?:'.$codes.')\b/iu';

        /**
         * Filter the expression used to find monetary amounts.
         *
         * @param  string  $pattern  A PCRE pattern; every match is withheld from the provider.
         */
        return (string) Hooks::filter('translator_currency_pattern', $pattern);
    }
}
