<?php
declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Listeners;

use CloudCatch\StatamicTranslator\Jobs\WarmEntry;
use CloudCatch\StatamicTranslator\Language\LanguageConfigRepository;
use Statamic\Events\EntrySaved;

/**
 * With warm-up on, saving an entry translates it in the background so the first visitor does not wait.
 */
final class WarmSavedEntry
{
    public function __construct(private readonly LanguageConfigRepository $config)
    {
    }

    public function handle(EntrySaved $event): void
    {
        if (! $this->config->all()['warmup'] || $this->config->enabled() === [] || ! $event->entry->published()) {
            return;
        }

        WarmEntry::dispatch((string) $event->entry->id());
    }
}
