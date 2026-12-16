<?php

declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Memory;

use CloudCatch\StatamicTranslator\Cache\Invalidator;
use CloudCatch\StatamicTranslator\Contracts\Hasher;
use CloudCatch\StatamicTranslator\Contracts\MemoryFormat;
use CloudCatch\StatamicTranslator\Contracts\StreamingMemoryFormat;
use CloudCatch\StatamicTranslator\Database\SegmentRepository;
use CloudCatch\StatamicTranslator\Database\TranslationRepository;
use CloudCatch\StatamicTranslator\Dto\MemoryRecord;
use CloudCatch\StatamicTranslator\HTML\InlineMarkup;
use CloudCatch\StatamicTranslator\Import\ImportRunner;
use CloudCatch\StatamicTranslator\Language\LanguageConfigRepository;
use CloudCatch\StatamicTranslator\Support\Locales;
use CloudCatch\StatamicTranslator\Support\Text;
use CloudCatch\StatamicTranslator\Support\TextNormalizer;

/**
 * Writes a file of translations back into the stored memory.
 *
 * Identity is recomputed from the source text rather than trusted from the file:
 * a database that has been search-replaced has hashes that no longer match what
 * a render will ask for, and those are exactly the rows a migration is trying
 * to keep. The recomputed hash wins, and the report says how many were repaired.
 */
final class MemoryImporter
{
    /**
     * How many rows to write in one statement.
     */
    private const CHUNK = 100;

    /**
     * Collects the stores an import writes through and the hasher that rebuilds identity.
     *
     * @param  SegmentRepository  $segments  Segment identities.
     * @param  TranslationRepository  $translations  Stored translations.
     * @param  LanguageConfigRepository  $config  Plugin configuration.
     * @param  TextNormalizer  $normalizer  Source-text normalizer.
     * @param  Hasher  $hasher  Identity hasher.
     * @param  Invalidator  $invalidator  Clears caches for written rows.
     */
    public function __construct(
        private readonly SegmentRepository $segments,
        private readonly TranslationRepository $translations,
        private readonly LanguageConfigRepository $config,
        private readonly TextNormalizer $normalizer,
        private readonly Hasher $hasher,
        private readonly Invalidator $invalidator
    ) {}

    /**
     * Import a parsed file.
     *
     * @param  MemoryFormat  $format  Format that produced the file.
     * @param  string  $contents  File contents.
     * @param  string  $strategy  One of {@see TranslationRepository::FILL} or {@see TranslationRepository::OVERWRITE}.
     * @param  bool  $dry_run  Count what would happen without writing.
     * @return array{created:int, updated:int, skipped_protected:int, rehashed:int, invalid:int, messages:string[]}
     */
    public function import(MemoryFormat $format, string $contents, string $strategy = TranslationRepository::FILL, bool $dry_run = false): array
    {
        $parsed = $format->parse($contents);
        $report = self::emptyReport();

        $report['invalid'] = (int) $parsed['invalid'];
        $report['messages'] = $parsed['messages'];

        $this->importRecords($parsed['records'], $format->id(), $strategy, $dry_run, $report);

        return $report;
    }

    /**
     * Import a file from disk in one pass, a batch at a time.
     *
     * For a caller with no request deadline -- an Artisan command -- that still must not
     * hold a large file in memory. The REST import spreads the same work over
     * several requests through {@see ImportRunner}.
     *
     * @param  StreamingMemoryFormat  $format  Format of the file.
     * @param  string  $path  Readable local path.
     * @param  string  $strategy  Import strategy.
     * @param  bool  $dry_run  Count what would happen without writing.
     * @param  callable|null  $progress  Called with the number of records consumed after each batch.
     * @return array{created:int, updated:int, skipped_protected:int, rehashed:int, invalid:int, messages:string[]}
     *
     * @throws \RuntimeException When the file cannot be read.
     */
    public function importStream(StreamingMemoryFormat $format, string $path, string $strategy = TranslationRepository::FILL, bool $dry_run = false, ?callable $progress = null): array
    {
        $report = self::emptyReport();
        $batch = [];
        $consumed = 0;

        foreach ($format->stream($path) as $item) {
            $consumed++;

            if (is_string($item)) {
                $report['invalid']++;
                $report['messages'][] = $item;
            } else {
                $batch[] = $item;
            }

            if (count($batch) >= self::CHUNK) {
                $this->importRecords($batch, $format->id(), $strategy, $dry_run, $report);
                $batch = [];

                if ($progress !== null) {
                    $progress($consumed);
                }
            }
        }

        $this->importRecords($batch, $format->id(), $strategy, $dry_run, $report);

        if ($progress !== null) {
            $progress($consumed);
        }

        return $report;
    }

    /**
     * A report with nothing in it yet.
     *
     * @return array{created:int, updated:int, skipped_protected:int, rehashed:int, invalid:int, messages:string[]}
     */
    public static function emptyReport(): array
    {
        return [
            'created' => 0,
            'updated' => 0,
            'skipped_protected' => 0,
            'rehashed' => 0,
            'invalid' => 0,
            'messages' => [],
        ];
    }

    /**
     * Import one batch of already-parsed records, adding to a report.
     *
     * The unit of work a resumable import calls repeatedly: a batch is
     * prepared, grouped by language pair and written, and the counts land in
     * the report the caller carries between batches. Nothing here remembers a
     * previous batch, which is what lets the caller stop and start.
     *
     * @param  MemoryRecord[]  $records  Records as the file described them.
     * @param  string  $format_id  Format they came from.
     * @param  string  $strategy  One of {@see TranslationRepository::FILL} or {@see TranslationRepository::OVERWRITE}.
     * @param  bool  $dry_run  Count what would happen without writing.
     * @param  array  $report  Report being built; updated in place.
     */
    public function importRecords(array $records, string $format_id, string $strategy, bool $dry_run, array &$report): void
    {
        $accepted = [];

        foreach ($records as $record) {
            $prepared = $this->prepare($record, $report, $format_id);

            if ($prepared === null) {
                continue;
            }

            $accepted[] = $prepared;
        }

        if ($accepted === []) {
            return;
        }

        if ($dry_run) {
            $this->preview($accepted, $strategy, $report);

            return;
        }

        foreach ($this->grouped($accepted) as $group) {
            $written = $this->writeGroup($group['source_locale'], $group['locale'], $group['records'], $strategy);
            $report['created'] += $written['created'];
            $report['updated'] += $written['updated'];
            $report['skipped_protected'] += $written['skipped'];
        }
    }

    /**
     * Normalize, rehash and validate one record, or reject it.
     *
     * @param  MemoryRecord  $record  Record from the file.
     * @param  array  $report  Report being built.
     * @param  string  $format_id  Format being imported.
     */
    private function prepare(MemoryRecord $record, array &$report, string $format_id): ?MemoryRecord
    {
        $source_locale = $record->source_locale !== ''
            ? Locales::normalize($record->source_locale)
            : $this->config->source();
        $locale = Locales::normalize($record->locale);

        if ($source_locale === '' || $locale === '') {
            $report['invalid']++;
            $report['messages'][] = Text::t('A row named a language this site does not recognise, and was skipped.');

            return null;
        }

        $record = $record->withSourceLocale($source_locale)->withLocale($locale);

        $normalized = $this->normalizer->normalize($record->source_text);
        $hash = $this->hasher->hash($source_locale, $normalized, $record->context);

        if ($record->source_hash !== '' && $record->source_hash !== $hash) {
            $report['rehashed']++;
            $record = $record->withHash($hash);
        } else {
            $record = $record->withHash($hash);
        }

        // XLIFF and CSV are the formats a person or another tool edits, so a
        // translation that comes back with its markers broken is refused here
        // rather than stored and refused on every render. A JSONL copy of the
        // stored memory must travel losslessly, even when a provider already
        // left a sentence whose markers would not survive a page render.
        if (in_array($format_id, ['xliff', 'csv'], true) && $record->hasMarkup() && ! $this->markersHold($record)) {
            $report['invalid']++;
            $report['messages'][] = sprintf(
                /* translators: %s: beginning of the source string. */
                Text::t('A translation for “%s” lost its inline markup and was skipped.'),
                mb_substr(strip_tags($record->source_text), 0, 48)
            );

            return null;
        }

        return $record;
    }

    /**
     * Whether every translation on the record keeps the source's markers.
     *
     * @param  MemoryRecord  $record  Record being checked.
     */
    private function markersHold(MemoryRecord $record): bool
    {
        foreach ([$record->automatic, $record->manual] as $text) {
            if ($text === null) {
                continue;
            }

            if (InlineMarkup::align($record->source_text, $text) === null) {
                return false;
            }
        }

        return true;
    }

    /**
     * Count what a dry run would do, without writing.
     *
     * @param  MemoryRecord[]  $records  Prepared records.
     * @param  string  $strategy  Import strategy.
     * @param  array  $report  Report being built.
     */
    private function preview(array $records, string $strategy, array &$report): void
    {
        foreach ($this->grouped($records) as $group) {
            $hashes = [];
            foreach ($group['records'] as $record) {
                $hashes[$record->source_hash] = $record;
            }

            $ids = $this->segments->findIds($group['source_locale'], array_keys($hashes));
            $existing = $this->translations->findMany($group['locale'], array_keys($ids));
            $by_hash = [];
            foreach ($existing as $row) {
                $by_hash[$row->source_hash] = $row;
            }

            foreach ($hashes as $hash => $record) {
                if (! isset($ids[$hash])) {
                    if ($this->shouldWrite($record, null)) {
                        $report['created']++;
                    }

                    continue;
                }

                $current = $by_hash[$hash] ?? null;

                if ($current === null) {
                    $report['created']++;

                    continue;
                }

                if ($strategy !== TranslationRepository::OVERWRITE && ($current->is_locked || $current->isManual())) {
                    $report['skipped_protected']++;

                    continue;
                }

                if ($this->shouldWrite($record, $current)) {
                    $report['updated']++;
                }
            }
        }
    }

    /**
     * Group records by the pair of languages they belong to.
     *
     * @param  MemoryRecord[]  $records  Prepared records.
     * @return array<int, array{source_locale:string, locale:string, records:MemoryRecord[]}>
     */
    private function grouped(array $records): array
    {
        $groups = [];

        foreach ($records as $record) {
            $key = $record->source_locale."\0".$record->locale;

            if (! isset($groups[$key])) {
                $groups[$key] = [
                    'source_locale' => $record->source_locale,
                    'locale' => $record->locale,
                    'records' => [],
                ];
            }

            $groups[$key]['records'][] = $record;
        }

        return array_values($groups);
    }

    /**
     * Write one language pair.
     *
     * @param  string  $source_locale  Source language.
     * @param  string  $locale  Target language.
     * @param  MemoryRecord[]  $records  Records for this pair.
     * @param  string  $strategy  Import strategy.
     * @return array{created:int, updated:int, skipped:int}
     */
    private function writeGroup(string $source_locale, string $locale, array $records, string $strategy): array
    {
        $report = [
            'created' => 0,
            'updated' => 0,
            'skipped' => 0,
        ];

        $offset = 0;
        $total = count($records);

        while ($offset < $total) {
            $chunk = array_slice($records, $offset, self::CHUNK);
            $offset += self::CHUNK;

            $segment_rows = [];
            foreach ($chunk as $record) {
                $segment_rows[$record->source_hash] = [
                    'source' => $record->source_text,
                    'normalized' => $this->normalizer->normalize($record->source_text),
                    'context' => $record->context,
                ];
            }

            $ids = $this->segments->upsertMany($source_locale, $segment_rows);
            $existing = $this->translations->findMany($locale, array_keys($ids));
            $by_hash = [];
            foreach ($existing as $row) {
                $by_hash[$row->source_hash] = $row;
            }

            $writable = [];
            foreach ($chunk as $record) {
                $segment_id = $ids[$record->source_hash] ?? 0;

                if ($segment_id <= 0) {
                    continue;
                }

                $current = $by_hash[$record->source_hash] ?? null;

                if (! $this->shouldWrite($record, $current)) {
                    continue;
                }

                $writable[$segment_id] = [
                    'automatic' => $this->column($record, 'automatic', $current),
                    'manual' => $this->column($record, 'manual', $current),
                    'status' => $record->status->value,
                    'provider' => $record->provider,
                    'model' => $record->model,
                    'is_locked' => $record->is_locked,
                    'source_hash' => $record->source_hash,
                ];
            }

            $written = $this->translations->importMany($locale, $writable, $strategy);
            $report['created'] += $written['created'];
            $report['updated'] += $written['updated'];
            $report['skipped'] += $written['skipped'];

            foreach ($writable as $row) {
                $this->invalidator->invalidateTranslation($locale, $row['source_hash']);
            }
        }

        return $report;
    }

    /**
     * One translation column: the file's value when it named the column, else
     * whatever is already stored.
     *
     * @param  MemoryRecord  $record  Incoming record.
     * @param  string  $column  `automatic` or `manual`.
     * @param  object|null  $current  Existing row, if any.
     */
    private function column(MemoryRecord $record, string $column, ?object $current): ?string
    {
        if ($record->provided($column)) {
            if ($column !== 'manual') {
                return $record->automatic;
            }

            // The same sanitiser the REST route applies to a manual translation
            // typed into the admin screen. These are two ways of writing the
            // same column, and a value arriving by the second route was keeping
            // markup the first would have stripped. No way through it has been
            // found -- the HTML API escapes what it writes, so the stored markup
            // never became live markup -- but "the layer after this one happens
            // to be careful" is not the same as the two doors agreeing on what
            // they let in.
            return $record->manual === null ? null : InlineMarkup::sanitizeManual($record->manual);
        }

        if ($current === null) {
            return null;
        }

        return $column === 'manual' ? $current->manual_translation : $current->automatic_translation;
    }

    /**
     * Whether a record has anything worth storing against the row already there.
     *
     * An empty cell means the file had nothing to say about that column, never
     * that the stored value should be erased.
     *
     * @param  MemoryRecord  $record  Incoming record.
     * @param  object|null  $current  Existing row, if any.
     */
    private function shouldWrite(MemoryRecord $record, ?object $current): bool
    {
        unset($current);

        return $record->hasTranslation() || $record->provided('automatic') || $record->provided('manual');
    }
}
