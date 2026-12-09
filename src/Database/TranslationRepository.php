<?php
declare(strict_types=1);

namespace Localepro\Statamic\Database;

use Illuminate\Support\Facades\DB;
use Localepro\Statamic\Dto\Translation;
use Localepro\Statamic\Dto\TranslationStatus;

/**
 * Stored translations, automatic and manual.
 *
 * A person's work always wins: regenerating machine output never replaces a
 * manual or locked translation.
 */
final class TranslationRepository
{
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
