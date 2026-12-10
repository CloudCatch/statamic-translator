<?php
declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use CloudCatch\StatamicTranslator\Database\SlugIndexRepository;
use CloudCatch\StatamicTranslator\Database\Tables;
use CloudCatch\StatamicTranslator\Language\LanguageConfigRepository;
use CloudCatch\StatamicTranslator\Language\SlugService;
use CloudCatch\StatamicTranslator\Translation\TranslationService;
use Statamic\Facades\Entry;

/**
 * List translated slugs, suggest them with machine translation, or tidy the index.
 */
final class SlugsCommand extends Command
{
    protected $signature = 'translator:slugs
        {action=list : list, suggest or prune}
        {--locale= : Only this language}
        {--collection= : Only entries in this collection (suggest)}
        {--dry-run : Show what suggest would store without storing it}';

    protected $description = 'List, suggest or prune translated slugs';

    public function handle(SlugService $slugs, LanguageConfigRepository $config, TranslationService $translator): int
    {
        return match ((string) $this->argument('action')) {
            'list'    => $this->list(),
            'suggest' => $this->suggest($slugs, $config, $translator),
            'prune'   => $this->prune($slugs),
            default   => $this->fail('Unknown action. Use list, suggest or prune.'),
        };
    }

    private function list(): int
    {
        $rows = DB::table(Tables::slugs())
            ->when($this->option('locale'), fn ($q, $locale) => $q->where('locale', $locale))
            ->orderBy('locale')->orderBy('source_slug')
            ->get(['object_type', 'locale', 'source_slug', 'translated_slug', 'object_id']);

        if ($rows->isEmpty()) {
            $this->line('No translated slugs yet.');

            return self::SUCCESS;
        }

        $this->table(['Type', 'Language', 'Source slug', 'Translated slug', 'Id'], $rows->map(fn ($r): array => [$r->object_type, $r->locale, $r->source_slug, $r->translated_slug, $r->object_id])->all());

        return self::SUCCESS;
    }

    /**
     * Machine-translate the words of each entry's slug and store the result.
     *
     * A suggestion, not a decision: only entries with no translated slug are touched, nothing is
     * overwritten, and `--dry-run` shows the result first. Provider spend is the usual: stored once.
     */
    private function suggest(SlugService $slugs, LanguageConfigRepository $config, TranslationService $translator): int
    {
        $locales = $this->option('locale') ? [(string) $this->option('locale')] : $config->enabled();

        if ($locales === []) {
            $this->error('This site has no target languages.');

            return self::FAILURE;
        }

        $entries = Entry::query()
            ->when($this->option('collection'), fn ($q, $collection) => $q->where('collection', $collection))
            ->get()
            ->filter(fn ($entry) => $entry->published() && (string) $entry->slug() !== '' && $entry->url() !== null);

        $stored = 0;

        foreach ($locales as $locale) {
            $phrases = [];

            foreach ($entries as $entry) {
                if ($slugs->get($entry, $locale) === null) {
                    $phrases[(string) $entry->id()] = str_replace('-', ' ', (string) $entry->slug());
                }
            }

            if ($phrases === []) {
                continue;
            }

            $translated = $translator->translateStrings(array_values($phrases), $locale);

            foreach ($entries as $entry) {
                $phrase = $phrases[(string) $entry->id()] ?? null;
                $result = $phrase === null ? null : ($translated[$phrase] ?? null);

                if ($result === null) {
                    continue;
                }

                $slug = SlugService::fromText($result);

                if ($slug === '' || $slug === $entry->slug()) {
                    continue;
                }

                $this->line(sprintf('%s  /%s  →  /%s/%s', $locale, $entry->slug(), $locale, $slug));

                if (! $this->option('dry-run')) {
                    $slugs->set($entry, $locale, $slug);
                    ++$stored;
                }
            }
        }

        $this->info($this->option('dry-run') ? 'Dry run: nothing stored.' : "Stored {$stored} slug(s).");

        return self::SUCCESS;
    }

    private function prune(SlugService $slugs): int
    {
        $this->info('Removed ' . $slugs->pruneUnservedLanguages() . ' slug(s) for languages the site no longer serves.');

        return self::SUCCESS;
    }
}
