<?php
declare(strict_types=1);

namespace Localepro\Statamic\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Localepro\Statamic\Language\LanguageConfigRepository;
use Localepro\Statamic\Queue\PageWarmer;
use Statamic\Facades\Entry;

/**
 * Translate one entry into every language, in the background.
 */
final class WarmEntry implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 2;

    public function __construct(public readonly string $entryId)
    {
    }

    public function handle(PageWarmer $warmer, LanguageConfigRepository $config): void
    {
        $entry = Entry::find($this->entryId);

        if ($entry === null || ! $entry->published() || $entry->absoluteUrl() === null) {
            return;
        }

        foreach ($config->enabled() as $locale) {
            $warmer->warm((string) $entry->absoluteUrl(), $locale);
        }
    }
}
