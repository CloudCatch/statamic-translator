<?php
declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Database;

use Illuminate\Support\Facades\DB;
use CloudCatch\StatamicTranslator\Dto\Translation;
use CloudCatch\StatamicTranslator\Dto\TranslationStatus;

/**
 * Stored translations, automatic and manual.
 *
 * A person's work always wins: regenerating machine output never replaces a
 * manual or locked translation.
 */
final class TranslationRepository
{
    /** Keep what is already there that a person wrote; fill only the gaps. */
    public const FILL = 'fill';

    /** Replace everything the file has a value for, including human work. */
    public const OVERWRITE = 'overwrite';

    /** Columns a listing may be ordered by. A request names a key, never an expression. */
    private const SORTABLE = [
        'updated_at'  => 't.updated_at',
        'source_text' => 's.source_text',
        'locale'      => 't.locale',
        'status'      => 't.status',
    ];

    private const CHUNK = 200;

    /**
     * Load translations for a locale, keyed by the source hash they translate.
     *
     * @param string[] $hashes
     * @return array<string, Translation>
     */
    public function getEffectiveMap(string $locale, array $hashes): array
    {
        $hashes = array_values(array_unique(array_filter($hashes)));

        if ($hashes === []) {
            return [];
        }

        $map = [];

        foreach (array_chunk($hashes, 500) as $chunk) {
            $rows = DB::table(Tables::translations() . ' as t')
                ->join(Tables::segments() . ' as s', 's.id', '=', 't.segment_id')
                ->where('t.locale', $locale)
                ->whereIn('s.source_hash', $chunk)
                ->get(['t.*', 's.source_hash as s_hash']);

            foreach ($rows as $row) {
                $map[(string) $row->s_hash] = $this->hydrate($row, (string) $row->s_hash);
            }
        }

        return $map;
    }

    public function find(int $segmentId, string $locale): ?Translation
    {
        $row = DB::table(Tables::translations() . ' as t')
            ->join(Tables::segments() . ' as s', 's.id', '=', 't.segment_id')
            ->where('t.segment_id', $segmentId)
            ->where('t.locale', $locale)
            ->first(['t.*', 's.source_hash as s_hash']);

        return $row === null ? null : $this->hydrate($row, (string) $row->s_hash);
    }

    public function get(int $id): ?Translation
    {
        $row = DB::table(Tables::translations() . ' as t')
            ->join(Tables::segments() . ' as s', 's.id', '=', 't.segment_id')
            ->where('t.id', $id)
            ->first(['t.*', 's.source_hash as s_hash']);

        return $row === null ? null : $this->hydrate($row, (string) $row->s_hash);
    }

    /**
     * Store machine translations without touching human work.
     *
     * @param array<int, array{text:string, provider:string, model:string, source_hash:string}> $rows Keyed by segment id.
     */
    public function saveAutomaticMany(string $locale, array $rows): void
    {
        if ($rows === []) {
            return;
        }

        $now = now();

        DB::transaction(function () use ($locale, $rows, $now): void {
            foreach (array_chunk($rows, self::CHUNK, true) as $chunk) {
                $existing = DB::table(Tables::translations())
                    ->where('locale', $locale)
                    ->whereIn('segment_id', array_keys($chunk))
                    ->get(['id', 'segment_id', 'is_locked', 'manual_translation'])
                    ->keyBy('segment_id');

                $insert = [];

                foreach ($chunk as $segmentId => $row) {
                    $current = $existing->get($segmentId);

                    if ($current === null) {
                        $insert[] = [
                            'segment_id'                 => $segmentId,
                            'locale'                     => $locale,
                            'automatic_translation'      => $row['text'],
                            'status'                     => TranslationStatus::Translated->value,
                            'provider'                   => $row['provider'],
                            'model'                      => $row['model'],
                            'source_hash_at_translation' => $row['source_hash'],
                            'is_locked'                  => false,
                            'created_at'                 => $now,
                            'updated_at'                 => $now,
                        ];

                        continue;
                    }

                    if ($this->isProtected($current)) {
                        // A person's work is never replaced by machine output.
                        continue;
                    }

                    DB::table(Tables::translations())->where('id', $current->id)->update([
                        'automatic_translation'      => $row['text'],
                        'status'                     => TranslationStatus::Translated->value,
                        'provider'                   => $row['provider'],
                        'model'                      => $row['model'],
                        'source_hash_at_translation' => $row['source_hash'],
                        'updated_at'                 => $now,
                    ]);
                }

                if ($insert !== []) {
                    DB::table(Tables::translations())->insertOrIgnore($insert);
                }
            }
        });
    }

    /**
     * Record that a segment could not be translated, without disturbing existing work.
     *
     * @param array<int, string> $rows Segment id => source hash.
     */
    public function markFailedMany(string $locale, array $rows): void
    {
        if ($rows === []) {
            return;
        }

        $now = now();

        foreach (array_chunk($rows, self::CHUNK, true) as $chunk) {
            $existing = DB::table(Tables::translations())
                ->where('locale', $locale)
                ->whereIn('segment_id', array_keys($chunk))
                ->pluck('segment_id')
                ->all();

            $insert = [];

            foreach ($chunk as $segmentId => $hash) {
                if (in_array($segmentId, $existing, true)) {
                    continue;
                }

                $insert[] = [
                    'segment_id'                 => $segmentId,
                    'locale'                     => $locale,
                    'status'                     => TranslationStatus::Failed->value,
                    'source_hash_at_translation' => $hash,
                    'is_locked'                  => false,
                    'created_at'                 => $now,
                    'updated_at'                 => $now,
                ];
            }

            if ($insert !== []) {
                DB::table(Tables::translations())->insertOrIgnore($insert);
            }
        }
    }

    /**
     * Save a hand-written translation and lock it against machine output.
     */
    public function saveManual(int $id, string $text): void
    {
        DB::table(Tables::translations())->where('id', $id)->update([
            'manual_translation' => $text,
            'status'             => TranslationStatus::Manual->value,
            'is_locked'          => true,
            'updated_at'         => now(),
        ]);
    }

    public function unlock(int $id): void
    {
        DB::table(Tables::translations())->where('id', $id)->update(['is_locked' => false, 'updated_at' => now()]);
    }

    /**
     * Drop the hand-written value and fall back to the machine's.
     */
    public function revertToAutomatic(int $id): void
    {
        DB::table(Tables::translations())->where('id', $id)->update([
            'manual_translation' => null,
            'is_locked'          => false,
            'status'             => TranslationStatus::Translated->value,
            'updated_at'         => now(),
        ]);
    }

    public function delete(int $id): bool
    {
        return DB::table(Tables::translations())->where('id', $id)->delete() > 0;
    }

    /**
     * @return array<string, int> Status => number of rows.
     */
    public function countByStatus(): array
    {
        return DB::table(Tables::translations())
            ->select('status', DB::raw('COUNT(*) as total'))
            ->groupBy('status')
            ->pluck('total', 'status')
            ->map(fn ($total): int => (int) $total)
            ->all();
    }

    /**
     * Translations joined with their source text, for a listing.
     *
     * @param array{locale?:string, status?:string, search?:string, manual?:string, human?:bool, orderby?:string, order?:string} $filters
     * @return array<int, object>
     */
    public function browse(array $filters, int $limit, int $offset): array
    {
        $column    = self::SORTABLE[$filters['orderby'] ?? ''] ?? self::SORTABLE['updated_at'];
        $direction = strtoupper((string) ($filters['order'] ?? '')) === 'ASC' ? 'asc' : 'desc';

        return $this->filtered($filters)
            ->orderBy($column, $direction)
            ->orderByDesc('t.id')
            ->limit($limit)
            ->offset($offset)
            ->get(['t.*', 's.source_text', 's.source_hash as s_hash', 's.context as s_context', 's.source_locale'])
            ->all();
    }

    /**
     * How many translations match a set of filters.
     *
     * @param array<string, mixed> $filters
     */
    public function count(array $filters): int
    {
        return $this->filtered($filters)->count();
    }

    /**
     * One page of translations in id order, for an export. Keyset paged so a long walk never
     * makes the database count past every row it has already handed over.
     *
     * @param array<string, mixed> $filters
     * @return array<int, object>
     */
    public function exportBatch(array $filters, int $afterId, int $limit): array
    {
        return $this->filtered($filters)
            ->where('t.id', '>', $afterId)
            ->orderBy('t.id')
            ->limit($limit)
            ->get(['t.*', 's.source_locale', 's.source_text', 's.normalized_text', 's.source_hash as s_hash', 's.context as s_context'])
            ->all();
    }

    /**
     * @param string[] $hashes
     * @return Translation[]
     */
    public function findMany(string $locale, array $hashes): array
    {
        if ($hashes === []) {
            return [];
        }

        $out = [];

        foreach (array_chunk(array_values($hashes), 500) as $chunk) {
            $rows = DB::table(Tables::translations() . ' as t')
                ->join(Tables::segments() . ' as s', 's.id', '=', 't.segment_id')
                ->where('t.locale', $locale)
                ->whereIn('s.source_hash', $chunk)
                ->get(['t.*', 's.source_hash as s_hash']);

            foreach ($rows as $row) {
                $out[] = $this->hydrate($row, (string) $row->s_hash);
            }
        }

        return $out;
    }

    /**
     * Write imported translations for one language.
     *
     * Which rows get written is decided here rather than in SQL, because an import has to be able
     * to say afterwards what it did: a count of rows it left alone because somebody had translated
     * them by hand is the difference between a report and a shrug.
     *
     * @param array<int, array{automatic:?string, manual:?string, status:string, provider:string, model:string, is_locked:bool, source_hash:string}> $rows Keyed by segment id.
     * @return array{created:int, updated:int, skipped:int}
     */
    public function importMany(string $locale, array $rows, string $strategy = self::FILL): array
    {
        $report = ['created' => 0, 'updated' => 0, 'skipped' => 0];

        if ($rows === []) {
            return $report;
        }

        $protected = $this->protectionMap($locale, array_keys($rows));
        $now       = now();

        DB::transaction(function () use ($rows, $protected, $strategy, $locale, $now, &$report): void {
            foreach ($rows as $segmentId => $row) {
                $segmentId = (int) $segmentId;

                if (isset($protected[$segmentId])) {
                    if ($strategy !== self::OVERWRITE && $protected[$segmentId]) {
                        ++$report['skipped'];
                        continue;
                    }

                    DB::table(Tables::translations())->where('segment_id', $segmentId)->where('locale', $locale)->update([
                        'automatic_translation'      => $row['automatic'],
                        'manual_translation'         => $row['manual'],
                        'status'                     => $row['status'],
                        'provider'                   => $row['provider'],
                        'model'                      => $row['model'],
                        'source_hash_at_translation' => $row['source_hash'],
                        'is_locked'                  => $row['is_locked'],
                        'updated_at'                 => $now,
                    ]);

                    ++$report['updated'];
                    continue;
                }

                DB::table(Tables::translations())->insert([
                    'segment_id'                 => $segmentId,
                    'locale'                     => $locale,
                    'automatic_translation'      => $row['automatic'],
                    'manual_translation'         => $row['manual'],
                    'status'                     => $row['status'],
                    'provider'                   => $row['provider'],
                    'model'                      => $row['model'],
                    'source_hash_at_translation' => $row['source_hash'],
                    'is_locked'                  => $row['is_locked'],
                    'created_at'                 => $now,
                    'updated_at'                 => $now,
                ]);

                ++$report['created'];
            }
        });

        return $report;
    }

    /**
     * Move a segment's translations onto another, discarding collisions.
     *
     * Used when repairing two segment rows that turned out to be the same string. The surviving
     * segment's own translations win: they are the ones the site has been serving.
     *
     * @return array{moved:int, dropped:int}
     */
    public function moveTranslations(int $fromSegmentId, int $toSegmentId): array
    {
        $have  = DB::table(Tables::translations())->where('segment_id', $toSegmentId)->pluck('locale')->all();
        $moved = DB::table(Tables::translations())
            ->where('segment_id', $fromSegmentId)
            ->whereNotIn('locale', $have === [] ? [''] : $have)
            ->update(['segment_id' => $toSegmentId]);

        $dropped = DB::table(Tables::translations())->where('segment_id', $fromSegmentId)->delete();

        return ['moved' => $moved, 'dropped' => $dropped];
    }

    /**
     * Re-stamp the source hash a segment's translations were made against.
     */
    public function retagSourceHash(int $segmentId, string $sourceHash): void
    {
        DB::table(Tables::translations())->where('segment_id', $segmentId)->update(['source_hash_at_translation' => $sourceHash]);
    }

    /**
     * Mark a translation as having a source that has since moved on.
     */
    public function markStale(int $id): void
    {
        DB::table(Tables::translations())->where('id', $id)->update(['status' => TranslationStatus::Stale->value, 'updated_at' => now()]);
    }

    /**
     * Forget the machine value and let the next view translate it again.
     */
    public function resetAutomatic(int $id): void
    {
        DB::table(Tables::translations())
            ->where('id', $id)
            ->where('is_locked', false)
            ->where(fn ($q) => $q->whereNull('manual_translation')->orWhere('manual_translation', ''))
            ->update(['automatic_translation' => null, 'status' => TranslationStatus::Pending->value, 'updated_at' => now()]);
    }

    /**
     * Which of these segments already hold work an import must not overwrite.
     *
     * @param int[] $segmentIds
     * @return array<int, bool> Segment id => whether the row is locked or manual.
     */
    private function protectionMap(string $locale, array $segmentIds): array
    {
        $segmentIds = array_values(array_unique(array_map('intval', $segmentIds)));
        $map        = [];

        foreach (array_chunk($segmentIds, 500) as $chunk) {
            $rows = DB::table(Tables::translations())
                ->where('locale', $locale)
                ->whereIn('segment_id', $chunk)
                ->get(['segment_id', 'is_locked', 'manual_translation']);

            foreach ($rows as $row) {
                $map[(int) $row->segment_id] = (bool) $row->is_locked || (string) ($row->manual_translation ?? '') !== '';
            }
        }

        return $map;
    }

    /**
     * The shared query for browsing, counting and exporting.
     *
     * @param array<string, mixed> $filters
     */
    private function filtered(array $filters): \Illuminate\Database\Query\Builder
    {
        $query = DB::table(Tables::translations() . ' as t')->join(Tables::segments() . ' as s', 's.id', '=', 't.segment_id');

        if (! empty($filters['locale'])) {
            $query->where('t.locale', $filters['locale']);
        }

        if (! empty($filters['status'])) {
            $query->where('t.status', $filters['status']);
        }

        if (isset($filters['manual']) && $filters['manual'] !== '') {
            if ($filters['manual'] === 'manual') {
                $query->whereNotNull('t.manual_translation')->where('t.manual_translation', '<>', '');
            } else {
                $query->where(fn ($q) => $q->whereNull('t.manual_translation')->orWhere('t.manual_translation', ''));
            }
        }

        if (! empty($filters['human'])) {
            // A person has touched the row: they wrote it, locked it, or the source it was written
            // for has moved and they still need to review it.
            $query->where(fn ($q) => $q
                ->whereIn('t.status', ['manual', 'stale'])
                ->orWhere('t.is_locked', true)
                ->orWhere(fn ($m) => $m->whereNotNull('t.manual_translation')->where('t.manual_translation', '<>', '')));
        }

        if (! empty($filters['search'])) {
            // `!` is the escape character: unlike a backslash it means the same thing to every database.
            $like = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], (string) $filters['search']) . '%';

            $query->where(fn ($q) => $q
                ->whereRaw("s.source_text like ? escape '!'", [$like])
                ->orWhereRaw("t.automatic_translation like ? escape '!'", [$like])
                ->orWhereRaw("t.manual_translation like ? escape '!'", [$like]));
        }

        return $query;
    }

    private function isProtected(object $row): bool
    {
        return (bool) $row->is_locked || ($row->manual_translation !== null && $row->manual_translation !== '');
    }

    private function hydrate(object $row, string $sourceHash): Translation
    {
        return new Translation(
            (int) $row->id,
            (int) $row->segment_id,
            $sourceHash,
            (string) $row->locale,
            $row->automatic_translation === null ? null : (string) $row->automatic_translation,
            $row->manual_translation === null ? null : (string) $row->manual_translation,
            TranslationStatus::tryFrom((string) $row->status) ?? TranslationStatus::Pending,
            (bool) $row->is_locked,
            (string) ($row->provider ?? ''),
            (string) ($row->model ?? ''),
            (string) ($row->source_hash_at_translation ?? '')
        );
    }
}
