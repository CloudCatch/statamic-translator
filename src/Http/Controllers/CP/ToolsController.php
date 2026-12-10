<?php
declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Http\Controllers\CP;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use CloudCatch\StatamicTranslator\Cache\Invalidator;
use CloudCatch\StatamicTranslator\Connectors\ConnectorCredentials;
use CloudCatch\StatamicTranslator\Contracts\StreamingMemoryFormat;
use CloudCatch\StatamicTranslator\Database\SegmentRepository;
use CloudCatch\StatamicTranslator\Database\TranslationRepository;
use CloudCatch\StatamicTranslator\Dto\TranslationRequest;
use CloudCatch\StatamicTranslator\Language\LanguageConfigRepository;
use CloudCatch\StatamicTranslator\Memory\MemoryDoctor;
use CloudCatch\StatamicTranslator\Memory\MemoryExporter;
use CloudCatch\StatamicTranslator\Memory\MemoryFormats;
use CloudCatch\StatamicTranslator\Memory\MemoryImporter;
use CloudCatch\StatamicTranslator\Providers\MachineTranslationProviderResolver;
use CloudCatch\StatamicTranslator\Providers\ProviderCircuit;
use CloudCatch\StatamicTranslator\Providers\SpendGuard;
use CloudCatch\StatamicTranslator\Support\CpAccess;
use CloudCatch\StatamicTranslator\Support\Locales;
use CloudCatch\StatamicTranslator\Support\UsageTracker;
use Statamic\Http\Controllers\CP\CpController;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * What the site has spent, which providers are up, and how to move the memory in and out.
 */
class ToolsController extends CpController
{
    public function __construct(
        Request $request,
        private readonly LanguageConfigRepository $config,
        private readonly UsageTracker $usage,
        private readonly SpendGuard $guard,
        private readonly MachineTranslationProviderResolver $resolver,
        private readonly ProviderCircuit $circuit,
        private readonly ConnectorCredentials $credentials,
        private readonly TranslationRepository $translations,
        private readonly SegmentRepository $segments,
        private readonly MemoryFormats $formats,
        private readonly MemoryExporter $exporter,
        private readonly MemoryImporter $importer,
        private readonly MemoryDoctor $doctor,
        private readonly Invalidator $invalidator
    ) {
        parent::__construct($request);
    }

    public function show(): Response
    {
        CpAccess::authorize(CpAccess::TOOLS);

        $statuses = $this->translations->countByStatus();

        return Inertia::render('translator::Tools/Index', [
            'providerAlerts' => app(\CloudCatch\StatamicTranslator\Providers\ProviderAlerts::class)->all(),
            'spend'     => $this->guard->summary(),
            'usage'     => $this->usage(),
            'providers' => $this->providers(),
            'memory'    => [
                'translations' => array_sum($statuses),
                'byStatus'     => (object) $statuses,
                'segments'     => array_sum($this->segments->countBySourceLocale()),
            ],
            'locales'   => array_map(fn (string $code): array => ['code' => $code, 'name' => Locales::label($code)], $this->config->enabled()),
            'formats'   => MemoryFormats::IDS,
            'limits'    => ['importBytes' => $this->maxImportBytes()],
            'urls'      => [
                'export'       => cp_route('translator.tools.export'),
                'import'       => cp_route('translator.tools.import'),
                'doctor'       => cp_route('translator.tools.doctor'),
                'flushCache'   => cp_route('translator.tools.flush-cache'),
                'testProvider' => cp_route('translator.tools.test-provider'),
                'closeCircuit' => cp_route('translator.tools.close-circuit'),
            ],
        ]);
    }

    /**
     * The whole memory, or the part a filter picks, as a file.
     */
    public function export(Request $request): StreamedResponse
    {
        CpAccess::authorize(CpAccess::TOOLS);

        $format = $this->formats->make((string) $request->query('format', 'jsonl'));

        abort_if($format === null, 422, 'Unknown format.');

        $filters = array_filter([
            'locale' => (string) $request->query('locale', ''),
            'status' => (string) $request->query('status', ''),
            'human'  => $request->boolean('human'),
        ], static fn ($value): bool => $value !== '' && $value !== false);

        $name = 'translator-memory-' . gmdate('Y-m-d') . '.' . $format->extension();

        return response()->streamDownload(function () use ($filters, $format): void {
            $out = fopen('php://output', 'w');

            if ($out !== false) {
                $this->exporter->writeTo($filters, $format, $out);
                fclose($out);
            }
        }, $name, ['Content-Type' => $format->contentType()]);
    }

    /**
     * Read a file into the memory, or say what reading it would do.
     */
    public function import(Request $request): JsonResponse
    {
        CpAccess::authorize(CpAccess::TOOLS);

        $request->validate([
            'file'     => ['required', 'file', 'max:' . (int) ceil($this->maxImportBytes() / 1024)],
            'strategy' => ['nullable', 'in:fill,overwrite'],
        ]);

        $file     = $request->file('file');
        $path     = $file->getRealPath();
        $contents = (string) file_get_contents($path);
        $format   = $this->formats->detect($contents, (string) $file->getClientOriginalName());

        abort_if($format === null, 422, 'That file is not a format Statamic Translator reads.');

        $strategy = $request->input('strategy') === 'overwrite' ? TranslationRepository::OVERWRITE : TranslationRepository::FILL;
        $dryRun   = $request->boolean('dry_run');

        @set_time_limit(300);

        $report = $format instanceof StreamingMemoryFormat
            ? $this->importer->importStream($format, $path, $strategy, $dryRun)
            : $this->importer->import($format, $contents, $strategy, $dryRun);

        // Imported rows are the newest word on those strings; nothing cached may outlive them.
        if (! $dryRun) {
            $this->invalidator->flushAll();
        }

        return response()->json(['format' => $format->id(), 'dryRun' => $dryRun, 'report' => $report]);
    }

    /**
     * Inspect the memory for rows stored under a stale identity, and repair them when asked.
     */
    public function doctor(Request $request): JsonResponse
    {
        CpAccess::authorize(CpAccess::TOOLS);

        $fix    = $request->boolean('fix');
        $report = $this->doctor->inspect($fix);

        if ($fix) {
            $this->invalidator->flushAll();
        }

        return response()->json(['fixed' => $fix, 'report' => $report]);
    }

    public function flushCache(): JsonResponse
    {
        CpAccess::authorize(CpAccess::TOOLS);

        $this->invalidator->flushAll();

        return response()->json(['flushed' => true]);
    }

    /**
     * One short sentence through one provider, to prove a key and a language pair work.
     *
     * Never stored, and the text is fixed: this cannot be used to send anything a person chooses to a provider.
     */
    public function testProvider(Request $request): JsonResponse
    {
        CpAccess::authorize(CpAccess::TOOLS);

        $provider = $this->resolver->get((string) $request->input('provider'));
        $target   = (string) $request->input('locale', $this->config->enabled()[0] ?? '');

        abort_if($provider === null, 422, 'Unknown provider.');
        abort_unless($this->config->isEnabled($target), 422, 'That language is not one the site is translated into.');

        $source = $this->config->source();

        if (! $provider->isAvailable()) {
            return response()->json(['ok' => false, 'error' => 'Not connected. Add its API key to the environment.']);
        }

        if (! $provider->supports($source, $target)) {
            return response()->json(['ok' => false, 'error' => 'This provider does not translate that language pair.']);
        }

        $started = microtime(true);
        $result  = $provider->translateBatch(['test' => new TranslationRequest('test', 'Hello, world.')], $source, $target);
        $ms      = (int) round((microtime(true) - $started) * 1000);
        $text    = $result->get('test')?->text;

        return response()->json([
            'ok'    => $text !== null && $text !== '',
            'text'  => $text,
            'ms'    => $ms,
            'error' => $text === null || $text === '' ? ($result->error ?? 'No translation came back.') : null,
        ]);
    }

    /**
     * Let a provider that was paused try again now.
     */
    public function closeCircuit(Request $request): JsonResponse
    {
        CpAccess::authorize(CpAccess::TOOLS);

        $this->circuit->close((string) $request->input('provider'));

        return response()->json(['providers' => $this->providers()]);
    }

    // ------------------------------------------------------------------------------------------

    /**
     * @return array<int, array<string, mixed>>
     */
    private function providers(): array
    {
        $out = [];

        foreach ($this->resolver->providers() as $provider) {
            $id    = $provider->getId();
            $state = $this->circuit->isOpen($id) ? $this->circuit->openAll([$id])[$id] ?? null : null;

            $out[] = [
                'id'        => $id,
                'name'      => $provider->getLabel(),
                'connected' => $provider->isAvailable(),
                'paused'    => $state === null ? null : ['reason' => $state['reason'], 'until' => $state['until']],
            ];
        }

        return $out;
    }

    /**
     * @return array<int, array{month:string, characters:int, segments:int, requests:int, providers:array<string, array<string, int>>}>
     */
    private function usage(): array
    {
        $months = [];

        foreach ($this->usage->all() as $month => $providers) {
            $months[] = [
                'month'      => $month,
                'characters' => array_sum(array_column($providers, 'characters')),
                'segments'   => array_sum(array_column($providers, 'segments')),
                'requests'   => array_sum(array_column($providers, 'requests')),
                'providers'  => $providers,
            ];
        }

        return $months;
    }

    private function maxImportBytes(): int
    {
        return (int) config('translator.max_import_bytes', 20 * 1024 * 1024);
    }
}
