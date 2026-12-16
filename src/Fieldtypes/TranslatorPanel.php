<?php

declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Fieldtypes;

use CloudCatch\StatamicTranslator\Listeners\AddTranslatorPanel;
use Statamic\Contracts\Entries\Entry;
use Statamic\Fields\Fieldtype;

/**
 * The translation panel on an entry's edit screen.
 *
 * Not a field that holds anything: it is added to the entry's sidebar by the addon, never saved, and
 * renders the controls for how the page is translated. See {@see AddTranslatorPanel}.
 */
class TranslatorPanel extends Fieldtype
{
    protected static $handle = 'translator';

    protected $component = 'translator';

    protected $selectable = false;

    protected $categories = ['special'];

    protected $icon = 'globe-arrow';

    public function preload(): array
    {
        $parent = $this->field()?->parent();

        if (! $parent instanceof Entry || ! $parent->id()) {
            return ['url' => null];
        }

        return ['url' => cp_route('translator.entry.show', ['id' => $parent->id()])];
    }

    public function preProcess($data)
    {
        return null;
    }

    public function process($data)
    {
        return null;
    }
}
