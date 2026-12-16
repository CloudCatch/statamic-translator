<?php

declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Memory;

use CloudCatch\StatamicTranslator\Contracts\Hasher;
use CloudCatch\StatamicTranslator\Database\SegmentRepository;
use CloudCatch\StatamicTranslator\Database\TranslationRepository;
use CloudCatch\StatamicTranslator\Dto\TranslationStatus;
use CloudCatch\StatamicTranslator\Language\LanguageConfigRepository;
use CloudCatch\StatamicTranslator\Support\Text;
use CloudCatch\StatamicTranslator\Support\TextNormalizer;

/**
 * Finds the ways a copied database stops matching its own memory.
 *
 * The identity of a string is written once and never recomputed, so a
 * search-replace that rewrites stored text leaves hashes nothing can find. Two
 * segment rows for the same string is what that looks like after the next render
 * inserts a fresh one beside the orphan. This is how they are put back together.
 */
final class MemoryDoctor
{
    /**
     * How many segments to inspect between writes.
     */
    private const BATCH = 200;

    /**
     * Collects the stores a repair reads and writes.
     *
     * @param  SegmentRepository  $segments  Segment identities.
     * @param  TranslationRepository  $translations  Stored translations.
     * @param  LanguageConfigRepository  $config  Plugin configuration.
     * @param  TextNormalizer  $normalizer  Source-text normalizer.
     * @param  Hasher  $hasher  Identity hasher.
     */
    public function __construct(
        private readonly SegmentRepository $segments,
        private readonly TranslationRepository $translations,
        private readonly LanguageConfigRepository $config,
        private readonly TextNormalizer $normalizer,
        private readonly Hasher $hasher
    ) {}

    /**
     * Inspect the memory, and repair it when asked.
     *
     * @param  bool  $fix  Whether to write the repairs.
     * @return array{drifted:int, rehashed:int, duplicates:int, merged:int, failed:int, pending:int, source_locales:array<string,int>, configured_source:string, messages:string[]}
     */
    public function inspect(bool $fix = false): array
    {
        $report = [
            'drifted' => 0,
            'rehashed' => 0,
            'duplicates' => 0,
            'merged' => 0,
            'failed' => 0,
            'pending' => 0,
            'source_locales' => [],
            'configured_source' => $this->config->source(),
            'messages' => [],
        ];

        $after_id = 0;

        while (true) {
            $rows = $this->segments->eachBatch($after_id, self::BATCH);

            if ($rows === []) {
                break;
            }

            foreach ($rows as $row) {
                $this->inspectSegment($row, $fix, $report);
            }

            $after_id = (int) $rows[count($rows) - 1]->id;
        }

        $by_status = $this->translations->countByStatus();
        $report['failed'] = $by_status[TranslationStatus::Failed->value] ?? 0;
        $report['pending'] = $by_status[TranslationStatus::Pending->value] ?? 0;
        $report['source_locales'] = $this->segments->countBySourceLocale();

        if ($report['failed'] > 0) {
            $report['messages'][] = sprintf(
                /* translators: %d: number of failed rows. */
                _n(
                    '%d failed row will be sent to a provider again on the next render.',
                    '%d failed rows will be sent to a provider again on the next render.',
                    $report['failed'],
                    'translator'
                ),
                $report['failed']
            );
        }

        if ($report['pending'] > 0) {
            $report['messages'][] = sprintf(
                /* translators: %d: number of pending rows. */
                _n(
                    '%d pending row has no translation yet.',
                    '%d pending rows have no translation yet.',
                    $report['pending'],
                    'translator'
                ),
                $report['pending']
            );
        }

        foreach ($report['source_locales'] as $locale => $count) {
            if ($locale === $report['configured_source']) {
                continue;
            }

            $report['messages'][] = sprintf(
                /* translators: 1: stored source locale, 2: number of segments, 3: configured source locale. */
                Text::t('%2$d strings are stored as %1$s, but the site is now written in %3$s. Those rows will never be found.'),
                $locale,
                $count,
                $report['configured_source']
            );
        }

        return $report;
    }

    /**
     * Inspect one segment identity.
     *
     * @param  object  $row  Segment row.
     * @param  bool  $fix  Whether to write.
     * @param  array  $report  Report being built.
     */
    private function inspectSegment(object $row, bool $fix, array &$report): void
    {
        $normalized = $this->normalizer->normalize((string) $row->source_text);
        $hash = $this->hasher->hash((string) $row->source_locale, $normalized, (string) $row->context);

        if ($hash === (string) $row->source_hash && $normalized === (string) $row->normalized_text) {
            return;
        }

        $report['drifted']++;

        if (! $fix) {
            return;
        }

        $existing = $this->segments->findId((string) $row->source_locale, $hash, (string) $row->context);

        if ($existing > 0 && $existing !== (int) $row->id) {
            $moved = $this->translations->moveTranslations((int) $row->id, $existing);
            $this->segments->delete((int) $row->id);
            $report['duplicates']++;
            $report['merged'] += $moved['moved'];

            return;
        }

        if ($this->segments->updateIdentity((int) $row->id, $normalized, $hash)) {
            $this->translations->retagSourceHash((int) $row->id, $hash);
            $report['rehashed']++;
        }
    }
}
