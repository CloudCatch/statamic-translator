<?php

declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Console;

use CloudCatch\StatamicTranslator\Database\SlugIndexRepository;
use CloudCatch\StatamicTranslator\Language\LanguageConfigRepository;
use CloudCatch\StatamicTranslator\Language\SlugService;
use Illuminate\Console\Command;
use Statamic\Facades\Data;
use Statamic\Facades\Entry;

/**
 * Show or set the address an entry has in a language.
 */
final class SlugCommand extends Command
{
    protected $signature = 'translator:slug
        {entry : Entry id, or its URL such as /about}
        {locale : Language code, such as es}
        {slug? : The slug to use in that language. Leave out to see the current one; pass an empty string to remove it.}';

    protected $description = 'Show or set the translated slug of an entry';

    public function handle(SlugService $slugs, LanguageConfigRepository $config, SlugIndexRepository $index): int
    {
        $locale = (string) $this->argument('locale');

        if (! $config->isEnabled($locale)) {
            $this->error("'{$locale}' is not one of the languages this site is translated into (".implode(', ', $config->enabled()).').');

            return self::FAILURE;
        }

        $entry = $this->findEntry((string) $this->argument('entry'));

        if ($entry === null) {
            $this->error('No entry found for that id or URL.');

            return self::FAILURE;
        }

        $new = $this->argument('slug');

        if ($new === null) {
            $current = $slugs->get($entry, $locale);

            $this->line($current === null ? "/{$entry->slug()} has no translated slug in {$locale}." : "/{$entry->slug()} is /{$locale}/{$current}");

            return self::SUCCESS;
        }

        $stored = $slugs->set($entry, $locale, (string) $new);

        $this->info($stored === '' ? "Removed. {$locale} now uses /{$entry->slug()}." : "Saved: /{$locale}/{$stored}".($stored !== SlugService::clean((string) $new) ? ' (changed to stay unique)' : ''));

        return self::SUCCESS;
    }

    private function findEntry(string $reference): ?\Statamic\Contracts\Entries\Entry
    {
        if (str_starts_with($reference, '/')) {
            $found = Data::findByRequestUrl(url($reference));

            return $found instanceof \Statamic\Contracts\Entries\Entry ? $found : null;
        }

        return Entry::find($reference);
    }
}
