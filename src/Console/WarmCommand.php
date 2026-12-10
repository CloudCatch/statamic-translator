<?php
declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Console;

use Illuminate\Console\Command;
use CloudCatch\StatamicTranslator\Language\LanguageConfigRepository;
use CloudCatch\StatamicTranslator\Queue\PageWarmer;
use Statamic\Facades\Entry;

/**
 * Translate the whole site ahead of visitors.
 */
final class WarmCommand extends Command
{
    protected $signature = 'translator:warm
        {--locale= : Only this language}
        {--collection= : Only entries in this collection}
        {--limit=0 : Stop after this many pages}';

    protected $description = 'Translate pages ahead of visitors, so the first one never waits';

    public function handle(PageWarmer $warmer, LanguageConfigRepository $config): int
    {
        $locales = $this->option('locale') ? [(string) $this->option('locale')] : $config->enabled();

        if ($locales === [] || ! $config->isEnabled($locales[0])) {
            $this->error('Name a language the site is translated into, or enable some under Settings.');

            return self::FAILURE;
        }

        $entries = Entry::query()
            ->when($this->option('collection'), fn ($q, $c) => $q->where('collection', $c))
            ->get()
            ->filter(fn ($entry) => $entry->published() && $entry->absoluteUrl() !== null)
            ->values();

        $limit = (int) $this->option('limit');

        if ($limit > 0) {
            $entries = $entries->take($limit);
        }

        $done = 0;
        $skipped = 0;
        $failed = 0;

        foreach ($entries as $entry) {
            foreach ($locales as $locale) {
                $status = $warmer->warm((string) $entry->absoluteUrl(), $locale);

                if ($status === null) {
                    ++$skipped;
                } elseif ($status >= 200 && $status < 400) {
                    ++$done;
                } else {
                    ++$failed;
                    $this->warn("{$locale} {$entry->url()} answered {$status}");
                }
            }
        }

        $this->info("Warmed {$done} page(s); {$skipped} not offered in that language; {$failed} failed.");

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
