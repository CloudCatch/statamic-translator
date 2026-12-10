<?php
declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Http\Controllers\CP;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use CloudCatch\StatamicTranslator\Connectors\ConnectorCredentials;
use CloudCatch\StatamicTranslator\Connectors\ConnectorRegistrar;
use CloudCatch\StatamicTranslator\Frontend\FloatingSwitcher;
use CloudCatch\StatamicTranslator\Frontend\Flags;
use CloudCatch\StatamicTranslator\Frontend\Switcher;
use CloudCatch\StatamicTranslator\Frontend\SwitcherAssets;
use CloudCatch\StatamicTranslator\Frontend\SwitcherOptions;
use CloudCatch\StatamicTranslator\Language\LanguageConfigRepository;
use CloudCatch\StatamicTranslator\Routing\ExcludedPaths;
use CloudCatch\StatamicTranslator\Support\CpAccess;
use CloudCatch\StatamicTranslator\Support\Locales;
use Statamic\Facades\Collection;
use Statamic\Facades\Taxonomy;
use Statamic\Http\Controllers\CP\CpController;

/**
 * Which languages the site is in, and how it behaves in them.
 */
class SettingsController extends CpController
{
    /**
     * What the control panel may change. Everything else is deployment configuration.
     *
     * @var string[]
     */
    private const EDITABLE = [
        'source', 'enabled', 'slugs', 'archive_slugs', 'immediate', 'mt_provider', 'microsoft_region', 'microsoft_cloud',
        'formality', 'auto_redirect', 'excluded_paths', 'protected_terms', 'glossary', 'brand_voice', 'language_instructions',
        'warmup', 'dynamic', 'translate_email', 'monthly_character_limit', 'allow_provider_outside_production', 'language_flags',
        'switcher_layout', 'switcher_labels', 'switcher_flags', 'switcher_flag_shape',
        'switcher_floating', 'switcher_floating_position', 'switcher_floating_offset', 'switcher_floating_layout',
        'switcher_floating_on_mobile', 'switcher_floating_only_when_alone',
    ];

    public function __construct(
        Request $request,
        private readonly LanguageConfigRepository $config,
        private readonly ConnectorCredentials $credentials,
        private readonly Flags $flags
    ) {
        parent::__construct($request);
    }

    public function show(): Response
    {
        CpAccess::authorize(CpAccess::SETTINGS);

        return Inertia::render('translator::Settings/Index', [
            'providerAlerts' => app(\CloudCatch\StatamicTranslator\Providers\ProviderAlerts::class)->all(),
            'settings' => $this->settings(),
            'options'  => $this->options(),
            'urls'     => [
                'save'    => cp_route('translator.settings.update'),
                'preview' => cp_route('translator.settings.preview'),
            ],
        ]);
    }

    public function update(Request $request): JsonResponse
    {
        CpAccess::authorize(CpAccess::SETTINGS);

        $submitted = array_intersect_key((array) $request->input('settings', []), array_flip(self::EDITABLE));
        $before    = $this->config->all();

        $this->config->save($submitted);

        $after = $this->config->all();

        return response()->json([
            'settings' => $this->settings(),
            'warnings' => $this->warnings($submitted, $after),
            'changed'  => array_keys(array_filter(
                array_intersect_key($after, $submitted),
                static fn ($value, $key): bool => $value !== ($before[$key] ?? null),
                ARRAY_FILTER_USE_BOTH
            )),
        ]);
    }

    /**
     * The switcher as it would render with the settings on screen, before they are saved.
     */
    public function preview(Request $request): JsonResponse
    {
        CpAccess::authorize(CpAccess::SETTINGS);

        $switcher = app(Switcher::class);
        $assets   = app(SwitcherAssets::class);

        $html = $switcher->preview(
            (string) $request->input('layout', 'list'),
            (string) $request->input('labels', 'native'),
            (string) $request->input('flags', ''),
            (string) $request->input('flag_shape', '')
        );

        return response()->json(['html' => $html, 'css' => str_replace(['<style id="translator-switcher-css">', '</style>'], '', $assets->styleTag())]);
    }

    /**
     * @return array<string, mixed>
     */
    private function settings(): array
    {
        return array_intersect_key($this->config->all(), array_flip(self::EDITABLE));
    }

    /**
     * Everything a form needs to offer a choice.
     *
     * @return array<string, mixed>
     */
    private function options(): array
    {
        $providers = [];

        foreach (ConnectorRegistrar::definitions() as $id => $definition) {
            $providers[] = [
                'id'        => $id,
                'name'      => $definition['name'],
                'connected' => $this->credentials->isConnected($id),
                'env'       => $definition['env'],
                'url'       => $definition['url'],
            ];
        }

        $catalog = [];

        foreach (Locales::catalog() as $code => $label) {
            $catalog[] = ['code' => $code, 'name' => $label, 'native' => Locales::native($code)];
        }

        return [
            'locales'        => $catalog,
            'providers'      => $providers,
            'switcher'       => SwitcherOptions::settingChoices(),
            'floating'       => ['positions' => FloatingSwitcher::POSITIONS, 'layouts' => FloatingSwitcher::LAYOUTS],
            'registers'      => LanguageConfigRepository::REGISTERS,
            'flagRegions'    => $this->flags->shipped(),
            'rules'          => [
                'kinds'     => ExcludedPaths::KINDS,
                'operators' => ExcludedPaths::OPERATORS,
                'behaviors' => ExcludedPaths::BEHAVIORS,
            ],
            'collections'    => Collection::all()->map(fn ($c): array => ['handle' => $c->handle(), 'title' => $c->title()])->values(),
            'taxonomies'     => Taxonomy::all()->map(fn ($t): array => ['handle' => $t->handle(), 'title' => $t->title()])->values(),
            'environment'    => app()->environment(),
        ];
    }

    /**
     * What the form sent that did not survive, so nobody wonders where their rule went.
     *
     * @param array<string, mixed> $submitted
     * @param array<string, mixed> $saved
     * @return string[]
     */
    private function warnings(array $submitted, array $saved): array
    {
        $warnings = [];

        $dropped = static fn (string $key): int => max(0, count((array) ($submitted[$key] ?? [])) - count((array) ($saved[$key] ?? [])));

        if ($dropped('excluded_paths') > 0) {
            $warnings[] = $dropped('excluded_paths') . ' exclusion rule(s) were not saved: a rule needs a value, and a pattern must be valid and cheap to run.';
        }

        if ($dropped('slugs') > 0) {
            $warnings[] = 'A language segment was not saved: it must be lower-case letters, numbers and dashes, and not another language\'s code.';
        }

        if ($dropped('glossary') > 0) {
            $warnings[] = $dropped('glossary') . ' glossary rule(s) were not saved.';
        }

        return $warnings;
    }
}
