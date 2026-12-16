<?php

declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Language;

use CloudCatch\StatamicTranslator\Support\Locales;

/**
 * The site's own vocabulary: terms that must come out a particular way.
 *
 * Two kinds of rule, in one list. "Always translate X as Y" tells a provider
 * what this site calls a thing in a language, where a dictionary would offer
 * three choices. "Keep X as written" is the brand-name case, the same rule
 * the protected-terms list has always expressed, with the option of saying it
 * for one language only.
 *
 * A rule names a language or leaves it blank for every language. This class
 * is the one place the list is read, so DeepL's dictionaries, the masking
 * before a provider call, and the AI reviewer's prompt all agree on what a
 * rule means.
 */
final class Glossary
{
    /**
     * Most words a term may have.
     *
     * A term is a name or a short phrase. Past this it is a sentence, which
     * translation memory already handles, and which DeepL's dictionaries are
     * not built to match.
     */
    public const MAX_WORDS = 5;

    /**
     * Longest side of a rule, in bytes. DeepL's own limit per entry.
     */
    public const MAX_BYTES = 1024;

    /**
     * Keep only rules that name a real term for a language the site serves.
     *
     * Rebuilt rather than trusted: the list is sent to a provider as a
     * tab-separated file, so a tab or line break inside a term would split the
     * entry; and the same term for the same language twice would be two
     * dictionary entries for one source phrase, which DeepL refuses.
     *
     * @param  array<int, mixed>  $rules  Rules as submitted.
     * @param  string[]  $enabled  Enabled target locales.
     * @return array<int, array{term:string, locale:string, translation:string}>
     */
    public static function sanitize(array $rules, array $enabled): array
    {
        $clean = [];
        $seen = [];

        foreach ($rules as $rule) {
            if (! is_array($rule)) {
                continue;
            }

            $term = self::cleanSide((string) ($rule['term'] ?? ''));
            $words = preg_split('/\s+/u', $term);
            if ($term === '' || ! is_array($words) || count($words) > self::MAX_WORDS) {
                continue;
            }

            $locale = Locales::normalize((string) ($rule['locale'] ?? ''));
            if ($locale !== '' && ! in_array($locale, $enabled, true)) {
                continue;
            }

            $key = mb_strtolower($term).'|'.$locale;
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;

            $clean[] = [
                'term' => $term,
                'locale' => $locale,
                'translation' => self::cleanSide((string) ($rule['translation'] ?? '')),
            ];
        }

        return $clean;
    }

    /**
     * What a term must become in one language: term => translation.
     *
     * A rule that keeps the term as written maps it to itself, which is how
     * both DeepL and the AI reviewer are told to leave it alone. A rule for
     * the language itself outranks one for every language.
     *
     * @param  array<int, array{term:string, locale:string, translation:string}>  $rules  Sanitized rules.
     * @param  string  $locale  Target locale.
     * @return array<string, string>
     */
    public static function entriesFor(array $rules, string $locale): array
    {
        $locale = Locales::normalize($locale);
        $specific = [];
        $general = [];

        foreach ($rules as $rule) {
            $value = $rule['translation'] !== '' ? $rule['translation'] : $rule['term'];

            if ($rule['locale'] === $locale) {
                $specific[$rule['term']] = $value;
            } elseif ($rule['locale'] === '') {
                $general[$rule['term']] = $value;
            }
        }

        return $specific + $general;
    }

    /**
     * Terms that must stay as written in one language.
     *
     * @param  array<int, array{term:string, locale:string, translation:string}>  $rules  Sanitized rules.
     * @param  string  $locale  Target locale.
     * @return string[]
     */
    public static function keptFor(array $rules, string $locale): array
    {
        $kept = [];

        foreach (self::entriesFor($rules, $locale) as $term => $translation) {
            if ($term === $translation) {
                $kept[] = $term;
            }
        }

        return $kept;
    }

    /**
     * Terms whose rule for a language is not what it was, by language.
     *
     * A term is affected in a language when what {@see self::entriesFor()}
     * says about it there has changed: added, removed, or given a different
     * translation. Comparing the resolved view rather than the raw rows means
     * a rule rewritten without changing its effect disturbs nothing.
     *
     * @param  array<int, array{term:string, locale:string, translation:string}>  $before  Rules as they were.
     * @param  array<int, array{term:string, locale:string, translation:string}>  $after  Rules as they are now.
     * @param  string[]  $locales  Locales to compare in.
     * @return array<string, string[]> Term => locales in which its rule changed.
     */
    public static function changed(array $before, array $after, array $locales): array
    {
        $changed = [];

        foreach ($locales as $locale) {
            $was = self::entriesFor($before, $locale);
            $is = self::entriesFor($after, $locale);

            foreach (array_unique(array_merge(array_keys($was), array_keys($is))) as $term) {
                if (($was[$term] ?? null) !== ($is[$term] ?? null)) {
                    $changed[$term][] = $locale;
                }
            }
        }

        return $changed;
    }

    /**
     * One side of a rule, made safe to store and to send.
     *
     * @param  string  $text  Term or translation as submitted.
     */
    private static function cleanSide(string $text): string
    {
        $text = trim((string) preg_replace('/\s+/u', ' ', $text));

        if (strlen($text) > self::MAX_BYTES) {
            return '';
        }

        return $text;
    }
}
