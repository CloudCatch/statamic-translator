<?php
declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Http\Controllers\CP;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use CloudCatch\StatamicTranslator\Cache\Invalidator;
use CloudCatch\StatamicTranslator\Database\SegmentRepository;
use CloudCatch\StatamicTranslator\Database\TranslationRepository;
use CloudCatch\StatamicTranslator\Dto\TranslationStatus;
use CloudCatch\StatamicTranslator\HTML\InlineMarkup;
use CloudCatch\StatamicTranslator\Language\LanguageConfigRepository;
use CloudCatch\StatamicTranslator\Support\CpAccess;
use CloudCatch\StatamicTranslator\Support\Locales;
use CloudCatch\StatamicTranslator\Translation\TranslationService;
use Statamic\Http\Controllers\CP\CpController;

/**
 * Every translation the site holds: read it, correct it, lock it, ask for it again.
 */
class TranslationsController extends CpController
{
    private const PER_PAGE_MAX = 100;

    public function __construct(
        Request $request,
        private readonly TranslationRepository $translations,
        private readonly SegmentRepository $segments,
        private readonly LanguageConfigRepository $config,
        private readonly Invalidator $invalidator,
        private readonly TranslationService $translator
    ) {
        parent::__construct($request);
    }

    public function index(): Response
    {
        CpAccess::authorize(CpAccess::VIEW);

        return Inertia::render('translator::Translations/Index', [
            'providerAlerts' => app(\CloudCatch\StatamicTranslator\Providers\ProviderAlerts::class)->all(),
            'locales'  => $this->localeOptions(),
            'statuses' => TranslationStatus::values(),
            'canEdit'  => CpAccess::can(CpAccess::EDIT),
            'urls'     => [
                'list'   => cp_route('translator.translations.list'),
                'bulk'   => cp_route('translator.translations.bulk'),
                'item'   => cp_route('translator.translations.update', ['id' => '__ID__']),
                'export' => CpAccess::can(CpAccess::TOOLS) ? cp_route('translator.tools.export') : null,
            ],
        ]);
    }

    public function list(Request $request): JsonResponse
    {
        CpAccess::authorize(CpAccess::VIEW);

        $filters = array_filter([
            'locale'  => (string) $request->query('locale', ''),
            'status'  => (string) $request->query('status', ''),
            'search'  => trim((string) $request->query('search', '')),
            'manual'  => (string) $request->query('manual', ''),
            'orderby' => (string) $request->query('orderby', ''),
            'order'   => (string) $request->query('order', ''),
        ], static fn (string $value): bool => $value !== '');

        $perPage = min(self::PER_PAGE_MAX, max(5, (int) $request->query('per_page', 25)));
        $total   = $this->translations->count($filters);
        $last    = max(1, (int) ceil($total / $perPage));
        $page    = min($last, max(1, (int) $request->query('page', 1)));

        $rows = $this->translations->browse($filters, $perPage, ($page - 1) * $perPage);

        return response()->json([
            'data'  => array_map(fn (object $row): array => $this->present($row), $rows),
            'meta'  => ['total' => $total, 'page' => $page, 'perPage' => $perPage, 'lastPage' => $last],
            'stats' => $this->translations->countByStatus(),
        ]);
    }

    /**
     * Correct a translation by hand. An empty value hands the row back to the machine.
     */
    public function update(Request $request, int $id): JsonResponse
    {
        CpAccess::authorize(CpAccess::EDIT);

        $row = $this->find($id);
        $text = trim((string) $request->input('text', ''));

        if ($text === '') {
            $this->translations->revertToAutomatic($id);
        } else {
            $this->translations->saveManual($id, $this->clean($text, (string) $this->sourceOf($row)));
        }

        $this->forget($row);

        return response()->json(['data' => $this->presentById($id)]);
    }

    public function lock(int $id): JsonResponse
    {
        CpAccess::authorize(CpAccess::EDIT);

        $row = $this->find($id);

        // A lock is a promise about a value, so there has to be one to promise.
        abort_unless($row->effective() !== null && $row->effective() !== '', 422, 'There is nothing to lock yet.');

        \Illuminate\Support\Facades\DB::table(\CloudCatch\StatamicTranslator\Database\Tables::translations())
            ->where('id', $id)->update(['is_locked' => true, 'updated_at' => now()]);

        $this->forget($row);

        return response()->json(['data' => $this->presentById($id)]);
    }

    public function unlock(int $id): JsonResponse
    {
        CpAccess::authorize(CpAccess::EDIT);

        $row = $this->find($id);

        $this->translations->unlock($id);
        $this->forget($row);

        return response()->json(['data' => $this->presentById($id)]);
    }

    public function revert(int $id): JsonResponse
    {
        CpAccess::authorize(CpAccess::EDIT);

        $row = $this->find($id);

        $this->translations->revertToAutomatic($id);
        $this->forget($row);

        return response()->json(['data' => $this->presentById($id)]);
    }

    /**
     * Throw the machine's answer away and ask again.
     */
    public function regenerate(int $id): JsonResponse
    {
        CpAccess::authorize(CpAccess::EDIT);

        $row = $this->find($id);

        abort_if($row->is_locked || $row->isManual(), 422, 'A translation someone wrote or locked is never replaced by the machine.');

        return response()->json(['data' => $this->regenerateOne($row)]);
    }

    public function destroy(int $id): JsonResponse
    {
        CpAccess::authorize(CpAccess::EDIT);

        $row = $this->find($id);

        $this->translations->delete($id);
        $this->forget($row);

        return response()->json(['deleted' => true]);
    }

    /**
     * One action on many rows.
     */
    public function bulk(Request $request): JsonResponse
    {
        CpAccess::authorize(CpAccess::EDIT);

        $action = (string) $request->input('action');
        $ids    = array_slice(array_values(array_unique(array_map('intval', (array) $request->input('ids', [])))), 0, 200);

        abort_unless(in_array($action, ['delete', 'lock', 'unlock', 'revert', 'regenerate'], true), 422, 'Unknown action.');

        $done    = 0;
        $skipped = 0;

        foreach ($ids as $id) {
            $row = $this->translations->get($id);

            if ($row === null) {
                continue;
            }

            switch ($action) {
                case 'delete':
                    $this->translations->delete($id);
                    break;
                case 'lock':
                    if ($row->effective() === null || $row->effective() === '') {
                        ++$skipped;
                        continue 2;
                    }
                    \Illuminate\Support\Facades\DB::table(\CloudCatch\StatamicTranslator\Database\Tables::translations())->where('id', $id)->update(['is_locked' => true, 'updated_at' => now()]);
                    break;
                case 'unlock':
                    $this->translations->unlock($id);
                    break;
                case 'revert':
                    $this->translations->revertToAutomatic($id);
                    break;
                case 'regenerate':
                    if ($row->is_locked || $row->isManual()) {
                        ++$skipped;
                        continue 2;
                    }
                    $this->regenerateOne($row);
                    ++$done;
                    continue 2;
            }

            $this->forget($row);
            ++$done;
        }

        return response()->json(['done' => $done, 'skipped' => $skipped]);
    }

    // ------------------------------------------------------------------------------------------

    private function regenerateOne(\CloudCatch\StatamicTranslator\Dto\Translation $row): array
    {
        $source = (string) $this->sourceOf($row);

        $this->translations->resetAutomatic($row->id);
        $this->forget($row);

        $this->translator->translateStrings([$source], $row->locale, str_contains($source, InlineMarkup::ATTRIBUTE));

        return $this->presentById($row->id);
    }

    private function find(int $id): \CloudCatch\StatamicTranslator\Dto\Translation
    {
        $row = $this->translations->get($id);

        abort_if($row === null, 404);

        return $row;
    }

    private function sourceOf(\CloudCatch\StatamicTranslator\Dto\Translation $row): ?string
    {
        return $this->segments->find($row->segment_id)?->source_text;
    }

    /**
     * A hand-written value, made safe. A marked-up sentence keeps only its inline markers; plain
     * text keeps no markup at all.
     */
    private function clean(string $text, string $source): string
    {
        if (str_contains($source, InlineMarkup::ATTRIBUTE)) {
            return InlineMarkup::sanitizeManual($text);
        }

        return trim(strip_tags($text));
    }

    private function forget(\CloudCatch\StatamicTranslator\Dto\Translation $row): void
    {
        $this->invalidator->invalidateTranslation($row->locale, $row->source_hash);
    }

    /**
     * @return array<string, mixed>
     */
    private function presentById(int $id): array
    {
        $row = \Illuminate\Support\Facades\DB::table(\CloudCatch\StatamicTranslator\Database\Tables::translations() . ' as t')
            ->join(\CloudCatch\StatamicTranslator\Database\Tables::segments() . ' as s', 's.id', '=', 't.segment_id')
            ->where('t.id', $id)
            ->first(['t.*', 's.source_text', 's.source_hash as s_hash', 's.context as s_context', 's.source_locale']);

        return $row === null ? [] : $this->present($row);
    }

    /**
     * @return array<string, mixed>
     */
    private function present(object $row): array
    {
        $manual = $row->manual_translation !== null && $row->manual_translation !== '';

        return [
            'id'         => (int) $row->id,
            'locale'     => (string) $row->locale,
            'source'     => (string) $row->source_text,
            'automatic'  => $row->automatic_translation,
            'manual'     => $row->manual_translation,
            'effective'  => $manual ? $row->manual_translation : $row->automatic_translation,
            'status'     => (string) $row->status,
            'provider'   => (string) $row->provider,
            'model'      => (string) $row->model,
            'locked'     => (bool) $row->is_locked,
            'hasMarkup'  => str_contains((string) $row->source_text, InlineMarkup::ATTRIBUTE),
            'updatedAt'  => (string) $row->updated_at,
        ];
    }

    /**
     * @return array<int, array{code:string, name:string, native:string}>
     */
    private function localeOptions(): array
    {
        return array_map(fn (string $code): array => [
            'code'   => $code,
            'name'   => Locales::label($code),
            'native' => Locales::native($code),
        ], $this->config->enabled());
    }
}
