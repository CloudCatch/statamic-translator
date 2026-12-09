<?php
declare(strict_types=1);

namespace Localepro\Statamic\Listeners;

use Localepro\Statamic\Language\SlugService;
use Statamic\Events\EntryDeleted;
use Statamic\Events\EntrySaved;
use Statamic\Events\TermDeleted;
use Statamic\Events\TermSaved;

/**
 * An entry or term was renamed, moved or deleted: the slug index follows.
 */
final class KeepSlugsInStep
{
    public function __construct(private readonly SlugService $slugs)
    {
    }

    public function handle(EntrySaved|EntryDeleted|TermSaved|TermDeleted $event): void
    {
        $object = $event instanceof EntrySaved || $event instanceof EntryDeleted ? $event->entry : $event->term;

        if ($event instanceof EntryDeleted || $event instanceof TermDeleted) {
            $this->slugs->forget($object);

            return;
        }

        $this->slugs->sync($object);
    }
}
