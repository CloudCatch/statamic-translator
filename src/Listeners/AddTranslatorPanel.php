<?php
declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Listeners;

use CloudCatch\StatamicTranslator\Language\LanguageConfigRepository;
use CloudCatch\StatamicTranslator\Support\CpAccess;
use Statamic\Events\EntryBlueprintFound;
use Statamic\Statamic;

/**
 * Puts the translation panel in the sidebar of every entry's edit screen.
 *
 * Only in the control panel and only for someone who may use it: the blueprint is also read to render
 * the site, and a visitor never has a reason to see a field that is not there to be filled in.
 */
final class AddTranslatorPanel
{
    public const HANDLE = 'translator_panel';

    public function __construct(private readonly LanguageConfigRepository $config)
    {
    }

    public function handle(EntryBlueprintFound $event): void
    {
        if (! Statamic::isCpRoute() || $this->config->enabled() === [] || ! CpAccess::canSeeAnything()) {
            return;
        }

        $blueprint = $event->blueprint;

        if ($blueprint->hasField(self::HANDLE)) {
            return;
        }

        $blueprint->ensureField(self::HANDLE, [
            'type'        => 'translator',
            'display'     => 'Translation',
            'visibility'  => 'visible',
            'localizable' => true,
            'listable'    => false,
        ], $blueprint->hasTab('sidebar') ? 'sidebar' : null);
    }
}
