<?php

declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Listeners;

use CloudCatch\StatamicTranslator\Database\PageModeRepository;
use CloudCatch\StatamicTranslator\Language\SlugService;
use Statamic\Contracts\Taxonomies\Term;
use Statamic\Events\EntryDeleted;
use Statamic\Events\EntrySaved;
use Statamic\Events\TermDeleted;
use Statamic\Events\TermSaved;

/**
 * An entry or term was renamed, moved or deleted: the slug index follows.
 */
final class KeepSlugsInStep
{
    public function __construct(
        private readonly SlugService $slugs,
        private readonly PageModeRepository $modes
    ) {}

    public function handle(EntrySaved|EntryDeleted|TermSaved|TermDeleted $event): void
    {
        $object = $event instanceof EntrySaved || $event instanceof EntryDeleted ? $event->entry : $event->term;

        if ($event instanceof EntryDeleted || $event instanceof TermDeleted) {
            $this->slugs->forget($object);
            $this->modes->forget($object instanceof Term ? 'term' : 'entry', (string) $object->id());

            return;
        }

        $this->slugs->sync($object);
    }
}
