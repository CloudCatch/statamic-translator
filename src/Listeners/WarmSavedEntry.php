<?php
declare(strict_types=1);

namespace Localepro\Statamic\Listeners;

use Localepro\Statamic\Jobs\WarmEntry;
use Localepro\Statamic\Language\LanguageConfigRepository;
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
