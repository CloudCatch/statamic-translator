<?php
declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Database;

use Illuminate\Support\Facades\DB;

/**
 * Canonical identities of source strings.
 */
final class SegmentRepository
{
    /** Rows per statement; keeps every insert well under a database's parameter limit. */
    private const CHUNK = 200;

    /**
     * Make sure every identity has a row and return their ids.
     *
     * @param array<string, array{source:string, normalized:string, context:string}> $rows Identities keyed by source hash.
     * @return array<string, int> Source hash => segment id.
     */
    public function upsertMany(string $sourceLocale, array $rows): array
    {
        if ($rows === []) {
            return [];
        }

        $existing = $this->findIds($sourceLocale, array_keys($rows));
        $missing  = array_diff_key($rows, $existing);

        if ($missing === []) {
            return $existing;
        }

        $now = now();

        foreach (array_chunk($missing, self::CHUNK, true) as $chunk) {
            $insert = [];

            foreach ($chunk as $hash => $row) {
                $insert[] = [
                    'source_locale'   => $sourceLocale,
                    'source_text'     => $row['source'],
                    'normalized_text' => $row['normalized'],
                    'source_hash'     => (string) $hash,
                    'context'         => $row['context'],
                    'created_at'      => $now,
                    'updated_at'      => $now,
                ];
            }

            // A concurrent request may have inserted the same identity; the unique key makes that harmless.
            DB::table(Tables::segments())->insertOrIgnore($insert);
        }

        return $existing + $this->findIds($sourceLocale, array_keys($missing));
    }

    /**
     * @param string[] $hashes
     * @return array<string, int> Source hash => segment id.
     */
    public function findIds(string $sourceLocale, array $hashes): array
    {
        $found = [];

        foreach (array_chunk(array_values(array_unique($hashes)), 500) as $chunk) {
            $rows = DB::table(Tables::segments())
                ->where('source_locale', $sourceLocale)
                ->whereIn('source_hash', $chunk)
                ->get(['id', 'source_hash']);

            foreach ($rows as $row) {
                $found[(string) $row->source_hash] = (int) $row->id;
            }
        }

        return $found;
    }

    public function findId(string $sourceLocale, string $sourceHash, string $context): int
    {
        return (int) DB::table(Tables::segments())
            ->where('source_locale', $sourceLocale)
            ->where('source_hash', $sourceHash)
            ->where('context', $context)
            ->value('id');
    }

    /**
     * The ids of segments with a given context, per locale, keyed by hash.
     *
     * @return array<int, object>
     */
    public function eachBatch(int $afterId, int $limit): array
    {
        return DB::table(Tables::segments())->where('id', '>', $afterId)->orderBy('id')->limit($limit)->get()->all();
    }

    /**
     * Correct a segment's identity after its source text was rewritten.
     *
     * @return bool False when another segment already holds that identity.
     */
    public function updateIdentity(int $id, string $normalized, string $sourceHash): bool
    {
        try {
            return DB::table(Tables::segments())->where('id', $id)->update([
                'normalized_text' => $normalized,
                'source_hash'     => $sourceHash,
                'updated_at'      => now(),
            ]) > 0;
        } catch (\Illuminate\Database\QueryException) {
            return false;
        }
    }

    public function find(int $id): ?object
    {
        return DB::table(Tables::segments())->where('id', $id)->first();
    }

    public function delete(int $id): bool
    {
        // Explicit rather than relying on the foreign key's cascade: SQLite only enforces it when asked to.
        return DB::transaction(function () use ($id): bool {
            DB::table(Tables::translations())->where('segment_id', $id)->delete();

            return DB::table(Tables::segments())->where('id', $id)->delete() > 0;
        });
    }

    /**
     * @return array<string, int> Source locale => number of segments.
     */
    public function countBySourceLocale(): array
    {
        return DB::table(Tables::segments())
            ->select('source_locale', DB::raw('COUNT(*) as total'))
            ->groupBy('source_locale')
            ->pluck('total', 'source_locale')
            ->map(fn ($total): int => (int) $total)
            ->all();
    }
}
