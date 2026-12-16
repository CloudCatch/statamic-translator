<?php

declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Providers;

use CloudCatch\StatamicTranslator\Support\Hooks;
use CloudCatch\StatamicTranslator\Support\Locales;

/**
 * Decides whether what a provider handed back is plausibly a translation.
 *
 * A machine translation service does not say "I could not translate this". It
 * returns something -- the source unchanged when it did not recognise the
 * language, or a fragment when it lost its place in a long sentence -- with a
 * 200 and a bill. Stored, that answer is served from memory for a day and sits
 * in the translations table until someone notices. Reported as a miss instead,
 * it is retried by the next provider in the chain for free, and if every
 * provider agrees the page falls back to the source text as it would have
 * anyway.
 *
 * The checks are deliberately coarse. A short string is left alone entirely:
 * a brand, a product code or "OK" coming back unchanged is correct, and a
 * one-word button has no length to be out of proportion with.
 */
final class TranslationQa
{
    /**
     * The source came back word for word.
     */
    public const PASSTHROUGH = 'passthrough';

    /**
     * The translation is far longer or shorter than the source.
     */
    public const LENGTH = 'length_outlier';

    /**
     * Fewest words before an unchanged answer counts as a refusal to translate.
     *
     * Below this a string is as likely a name, a code or a loanword as a
     * sentence, and names come back unchanged by design.
     */
    private const PASSTHROUGH_WORDS = 4;

    /**
     * Fewest words before the length of the answer says anything.
     *
     * Short strings vary wildly between languages -- "Shop" is "Boutique" --
     * so only a sentence has a proportion worth checking.
     */
    private const LENGTH_WORDS = 6;

    /**
     * A translation shorter than this fraction of its source is suspect.
     */
    private const SHORTEST = 0.33;

    /**
     * A translation longer than this multiple of its source is suspect.
     */
    private const LONGEST = 3.0;

    /**
     * Languages written without spaces between words, where a character is
     * roughly a word and a sentence is a fraction of its European length.
     *
     * @var string[]
     */
    private const COMPACT = ['ja', 'zh', 'ko'];

    /**
     * Why an answer should be refused, or null to keep it.
     *
     * @param  string  $source  Source text as sent, markers and protected tokens included.
     * @param  string  $text  What the provider returned.
     * @param  string  $source_locale  Source locale.
     * @param  string  $target_locale  Target locale.
     * @return string|null One of the class constants, or null when the answer stands.
     */
    public function verdict(string $source, string $text, string $source_locale, string $target_locale): ?string
    {
        $verdict = $this->judge($source, $text, $source_locale, $target_locale);

        /**
         * Filter whether a machine translation is refused and retried elsewhere.
         *
         * Null keeps the answer. A non-empty string refuses it and names why.
         *
         * @param  string|null  $verdict  Why the answer is refused, or null to keep it.
         * @param  string  $source  Source text as sent to the provider.
         * @param  string  $text  The provider's answer.
         * @param  string  $source_locale  Source locale.
         * @param  string  $target_locale  Target locale.
         */
        $verdict = Hooks::filter('translator_translation_qa', $verdict, $source, $text, $source_locale, $target_locale);

        return is_string($verdict) && $verdict !== '' ? $verdict : null;
    }

    /**
     * The checks themselves, before anyone has had a say.
     *
     * @param  string  $source  Source text as sent.
     * @param  string  $text  Provider answer.
     * @param  string  $source_locale  Source locale.
     * @param  string  $target_locale  Target locale.
     */
    private function judge(string $source, string $text, string $source_locale, string $target_locale): ?string
    {
        $from = Locales::languageOf($source_locale);
        $to = Locales::languageOf($target_locale);

        // Regional variants of one language -- en-GB to en-US -- legitimately
        // come back nearly or exactly unchanged.
        if ($from === '' || $from === $to) {
            return null;
        }

        $plain_source = $this->plain($source);
        $plain_text = $this->plain($text);

        // Nothing left to translate once the tags, prices and protected names
        // are taken out: whatever came back is as right as it can be.
        if (preg_match('/\p{L}/u', $plain_source) !== 1) {
            return null;
        }

        $source_words = $this->words($plain_source, $from);

        if ($source_words >= self::PASSTHROUGH_WORDS && trim($source) === trim($text)) {
            return self::PASSTHROUGH;
        }

        if ($source_words < self::LENGTH_WORDS) {
            return null;
        }

        $source_length = mb_strlen($plain_source);
        $text_length = mb_strlen($plain_text);

        if ($source_length === 0) {
            return null;
        }

        $ratio = $text_length / $source_length;

        $compact_from = in_array($from, self::COMPACT, true);
        $compact_to = in_array($to, self::COMPACT, true);

        // Into a compact script a sentence shrinks by design; out of one it
        // grows. Only the direction that cannot be explained by the script is
        // held against the answer.
        if (! $compact_to && $ratio < self::SHORTEST) {
            return self::LENGTH;
        }

        if (! $compact_from && $ratio > self::LONGEST) {
            return self::LENGTH;
        }

        return null;
    }

    /**
     * The words of a string, with markup and protected tokens removed.
     *
     * @param  string  $text  Text as sent or received.
     */
    private function plain(string $text): string
    {
        $text = (string) preg_replace('/<[^>]*>/', ' ', $text);
        $text = (string) preg_replace('/__LTM?\d+__/', ' ', $text);
        $text = (string) preg_replace('/\s+/u', ' ', $text);

        return trim($text);
    }

    /**
     * How many words a string has, in the sense its language counts them.
     *
     * @param  string  $plain  Text with markup already removed.
     * @param  string  $language  Bare language code.
     */
    private function words(string $plain, string $language): int
    {
        if ($plain === '') {
            return 0;
        }

        if (in_array($language, self::COMPACT, true)) {
            return mb_strlen(str_replace(' ', '', $plain));
        }

        $parts = preg_split('/\s+/u', $plain);

        return $parts === false ? 0 : count($parts);
    }
}
