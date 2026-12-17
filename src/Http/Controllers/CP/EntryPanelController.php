<?php

declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Http\Controllers\CP;

use CloudCatch\StatamicTranslator\Database\PageModeRepository;
use CloudCatch\StatamicTranslator\Language\LanguageConfigRepository;
use CloudCatch\StatamicTranslator\Multisite\EntryTranslator;
use CloudCatch\StatamicTranslator\Multisite\LocalizedSites;
use CloudCatch\StatamicTranslator\Providers\MachineTranslationProviderResolver;
use CloudCatch\StatamicTranslator\Support\Locales;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Statamic\Contracts\Entries\Entry as EntryContract;
use Statamic\Facades\Entry;
use Statamic\Facades\User;
use Statamic\Http\Controllers\CP\CpController;

/**
 * What the panel on an entry's edit screen shows and does.
 *
 * On the entry in the site's own language it sets how each language treats the page, and starts a
 * hand-written version. On a localization it translates the page from the original with the connected
 * provider, so an editor starts from a draft and not from a blank page.
 */
class EntryPanelController extends CpController
{
    public function __construct(
        Request $request,
        private readonly LanguageConfigRepository $config,
        private readonly PageModeRepository $modes,
        private readonly LocalizedSites $sites,
        private readonly EntryTranslator $translator,
        private readonly MachineTranslationProviderResolver $providers
    ) {
        parent::__construct($request);
    }

    public function show(string $id): JsonResponse
    {
        $entry = $this->entry($id, 'view');

        return response()->json($this->state($entry));
    }

    public function mode(Request $request, string $id): JsonResponse
    {
        $entry = $this->entry($id, 'edit');
        $root = $entry->root();
        $locale = (string) $request->input('locale');
        $mode = (string) $request->input('mode');

        abort_unless($this->config->isEnabled($locale), 422, 'That language is not one the site is translated into.');
        abort_unless($mode === PageModeRepository::AUTO || in_array($mode, PageModeRepository::MODES, true), 422);

        if ($mode === PageModeRepository::CUSTOM) {
            abort_if($this->sites->forEntry($entry, $locale) === null, 422, 'This language has no site of its own to hold a hand-written page. Check that the collection is kept in that site.');
        }

        // "Use this version" from the version itself: going live means being published too, and
        // publishing is its own ability. Someone who may only edit is refused before anything changes.
        $publishing = $mode === PageModeRepository::CUSTOM && $request->boolean('publish') && ! $entry->isRoot() && ! $entry->published();

        abort_if($publishing && ! $this->canPublish($entry), 403);

        $this->modes->setMode('entry', (string) $root->id(), $locale, $mode);

        if ($publishing) {
            $entry->published(true)->save();
        }

        return response()->json($this->state($entry));
    }

    public function copy(Request $request, string $id): JsonResponse
    {
        $entry = $this->entry($id, 'edit');
        $locale = (string) $request->input('locale');
        $site = $this->sites->forEntry($entry, $locale);

        abort_unless($this->config->isEnabled($locale) && $site !== null, 422, 'This language has no site of its own.');

        $copy = $this->translator->copy($entry, $site->handle());

        return response()->json($this->state($entry) + ['editUrl' => $copy->editUrl()]);
    }

    public function translate(string $id): JsonResponse
    {
        $entry = $this->entry($id, 'edit');

        abort_if($entry->isRoot(), 422, 'Open the version in another language to translate it.');

        $locale = $this->sites->languageFor($entry->locale(), $this->config->enabled());

        abort_if($locale === '', 422, 'This site is not one a language is translated into.');
        abort_unless($this->connected(), 422, 'No translation provider is connected. Add a key to your environment first.');

        $result = $this->translator->translate($entry, $locale);

        return response()->json($this->state(Entry::find($entry->id())) + ['result' => $result]);
    }

    private function canPublish(EntryContract $entry): bool
    {
        return (bool) User::current()?->can('publish', $entry);
    }

    private function entry(string $id, string $ability): EntryContract
    {
        $entry = Entry::find($id);

        abort_if($entry === null, 404);
        abort_unless(User::current()?->can($ability, $entry), 403);

        return $entry;
    }

    /**
     * @return array<string, mixed>
     */
    private function state(EntryContract $entry): array
    {
        $root = $entry->root();
        $languages = [];
        $current = '';

        foreach ($this->config->enabled() as $code) {
            $site = $this->sites->forEntry($entry, $code);
            $local = $site === null ? null : $root->in($site->handle());

            if ($local !== null && $local->id() === $root->id()) {
                $local = null;
            }

            if ($site !== null && $entry->locale() === $site->handle() && ! $entry->isRoot()) {
                $current = $code;
            }

            $languages[] = [
                'code' => $code,
                'name' => Locales::label($code),
                'native' => Locales::native($code),
                'mode' => $this->modes->modeFor('entry', (string) $root->id(), $code),
                'canHandwrite' => $site !== null,
                'site' => $site?->handle(),
                'localization' => $local === null ? null : [
                    'id' => $local->id(),
                    'editUrl' => $local->editUrl(),
                    'published' => $local->published(),
                ],
            ];
        }

        return [
            'isRoot' => $entry->isRoot(),
            'canPublish' => $this->canPublish($entry),
            'rootId' => $root->id(),
            'source' => Locales::label($this->config->source()),
            'current' => $current,
            'languages' => $languages,
            'multisite' => $this->sites->available(),
            'provider' => $this->providerLabel(),
            'urls' => [
                'mode' => cp_route('translator.entry.mode', ['id' => $entry->id()]),
                'copy' => cp_route('translator.entry.copy', ['id' => $entry->id()]),
                'translate' => cp_route('translator.entry.translate', ['id' => $entry->id()]),
            ],
        ];
    }

    private function connected(): bool
    {
        return $this->providerLabel() !== null;
    }

    /**
     * The name of the provider a translation would go to, or null when none is connected.
     */
    private function providerLabel(): ?string
    {
        foreach ($this->providers->providers() as $provider) {
            if ($provider->isAvailable()) {
                return $provider->getLabel();
            }
        }

        return null;
    }
}
