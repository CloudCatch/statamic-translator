<?php

declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Multisite;

use CloudCatch\StatamicTranslator\Support\Hooks;
use CloudCatch\StatamicTranslator\Support\Locales;
use Statamic\Contracts\Entries\Entry;
use Statamic\Facades\Data;
use Statamic\Facades\Site;
use Statamic\Sites\Site as StatamicSite;

/**
 * Which Statamic site, if any, holds the hand-written pages of a language.
 *
 * Statamic multisite (a Pro feature) gives each language its own localization of an entry, with its
 * own slug and its own content. This addon translates automatically by default and steps aside for
 * a page whose language has a localization marked "custom". The two meet here: a language belongs to
 * the site whose locale matches it, and the site that is the default one is the language the content
 * is written in, so it never stands for a target language.
 */
final class LocalizedSites
{
    public function available(): bool
    {
        try {
            return Site::hasMultiple();
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * The site that holds a language's own pages, or null when there is none.
     */
    public function forLocale(string $locale): ?StatamicSite
    {
        if (! $this->available() || $locale === '') {
            return null;
        }

        $found = null;

        foreach (Site::all() as $site) {
            if ($site->handle() === Site::default()->handle()) {
                continue;
            }

            if ($this->matches($site, $locale)) {
                $found = $site;
                break;
            }
        }

        /**
         * Filter the Statamic site that holds a language's own pages.
         *
         * @param  StatamicSite|null  $site  The site found by matching locales, or null.
         * @param  string  $locale  The language.
         */
        $found = Hooks::filter('translator_site_for_locale', $found, $locale);

        return $found instanceof StatamicSite ? $found : null;
    }

    /**
     * The site that holds a language's pages for one entry: the language's site, when the entry's
     * collection is kept in it. A collection that does not include the site cannot have a version there.
     */
    public function forEntry(Entry $entry, string $locale): ?StatamicSite
    {
        $site = $this->forLocale($locale);

        if ($site === null || ! $entry->collection()->sites()->contains($site->handle())) {
            return null;
        }

        return $site;
    }

    /**
     * The entry a visitor reading this language is meant to see, when it was written by hand.
     *
     * Null when the language has no site, the entry has no localization there, or that localization
     * is not published yet. In every one of those the page is translated automatically instead.
     */
    public function localization(Entry $entry, string $locale): ?Entry
    {
        $site = $this->forLocale($locale);

        if ($site === null) {
            return null;
        }

        $localized = $entry->root()->in($site->handle());

        if ($localized === null || ! $localized->published() || $localized->id() === $entry->root()->id()) {
            return null;
        }

        return $localized;
    }

    /**
     * The language and entry of a request that Statamic is serving from a site of its own.
     *
     * A page on `es.example.com` has no language segment for the router to find, but it is a page in
     * Spanish all the same. Null for the default site, for a site no language belongs to, and for a
     * request that is not an entry.
     *
     * @param  string[]  $locales  Enabled languages.
     * @return array{locale:string, entry:Entry}|null
     */
    public function forRequest(string $url, array $locales): ?array
    {
        if (! $this->available() || $locales === []) {
            return null;
        }

        try {
            $site = Site::findByUrl($url);
        } catch (\Throwable) {
            return null;
        }

        if ($site === null || $site->handle() === Site::default()->handle()) {
            return null;
        }

        $locale = $this->languageFor($site->handle(), $locales);

        if ($locale === '') {
            return null;
        }

        $entry = Data::findByRequestUrl($url);

        if (! $entry instanceof Entry || $entry->locale() !== $site->handle()) {
            return null;
        }

        return ['locale' => $locale, 'entry' => $entry];
    }

    /**
     * The language a Statamic site holds the pages of, or an empty string for a site that is none of them.
     *
     * @param  string[]  $locales
     */
    public function languageFor(string $siteHandle, array $locales): string
    {
        foreach ($locales as $locale) {
            if ($this->forLocale($locale)?->handle() === $siteHandle) {
                return $locale;
            }
        }

        return '';
    }

    /**
     * Languages that have a Statamic site of their own, keyed by language.
     *
     * @param  string[]  $locales
     * @return array<string, string> Language => site handle.
     */
    public function mapping(array $locales): array
    {
        $out = [];

        foreach ($locales as $locale) {
            $site = $this->forLocale($locale);

            if ($site !== null) {
                $out[$locale] = $site->handle();
            }
        }

        return $out;
    }

    private function matches(StatamicSite $site, string $locale): bool
    {
        $wanted = strtolower($locale);

        foreach ([$site->handle(), $site->locale(), $site->shortLocale()] as $candidate) {
            if ($candidate !== null && strtolower(str_replace('_', '-', (string) $candidate)) === strtolower(str_replace('_', '-', $wanted))) {
                return true;
            }
        }

        return Locales::normalize((string) $site->locale()) === Locales::normalize($locale);
    }
}
