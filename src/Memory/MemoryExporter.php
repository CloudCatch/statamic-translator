<?php

declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Memory;

use CloudCatch\StatamicTranslator\Contracts\MemoryFormat;
use CloudCatch\StatamicTranslator\Database\TranslationRepository;
use CloudCatch\StatamicTranslator\Dto\MemoryRecord;
use CloudCatch\StatamicTranslator\Language\LanguageConfigRepository;

/**
 * Reads the stored memory out as a file.
 *
 * Walks the table in id order and hands each page to the format as it goes, so
 * the size of a memory never has to live in PHP all at once. Formats that need
 * the whole document (XLIFF) buffer themselves; formats that do not write a line
 * and forget it.
 */
final class MemoryExporter
{
    /**
     * How many rows to read between writes.
     */
    private const BATCH = 200;

    /**
     * Collects the stored translations and the site's source language.
     *
     * @param  TranslationRepository  $translations  Stored translations.
     * @param  LanguageConfigRepository  $config  Plugin configuration.
     */
    public function __construct(
        private readonly TranslationRepository $translations,
        private readonly LanguageConfigRepository $config
    ) {}

    /**
     * The whole file as a string.
     *
     * @param  array<string, mixed>  $filters  Filters {@see TranslationRepository::export_batch()} accepts.
     * @param  MemoryFormat  $format  File format.
     */
    public function export(array $filters, MemoryFormat $format): string
    {
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- php://temp is a stream, not a disk path.
        $handle = fopen('php://temp', 'r+');

        if ($handle === false) {
            return '';
        }

        $this->writeTo($filters, $format, $handle);
        rewind($handle);
        $contents = stream_get_contents($handle);
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Pair of the php://temp handle above.
        fclose($handle);

        return is_string($contents) ? $contents : '';
    }

    /**
     * Write the file to an open stream.
     *
     * @param  array<string, mixed>  $filters  Filters {@see TranslationRepository::export_batch()} accepts.
     * @param  MemoryFormat  $format  File format.
     * @param  resource  $handle  Destination.
     * @return int How many records were written.
     */
    public function writeTo(array $filters, MemoryFormat $format, $handle): int
    {
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite, WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_fwrite -- Caller owns the stream; WP_Filesystem cannot write to php://output.
        fwrite($handle, $format->open($this->header($filters)));

        $count = 0;
        $after_id = 0;

        while (true) {
            $rows = $this->translations->exportBatch($filters, $after_id, self::BATCH);

            if ($rows === []) {
                break;
            }

            $records = array_map(
                static fn (object $row): MemoryRecord => MemoryRecord::fromRow($row),
                $rows
            );

            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite, WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_fwrite -- Caller owns the stream; WP_Filesystem cannot write to php://output.
            fwrite($handle, $format->write($records));
            $count += count($records);
            $after_id = (int) $rows[count($rows) - 1]->id;
        }

        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite, WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_fwrite -- Caller owns the stream; WP_Filesystem cannot write to php://output.
        fwrite($handle, $format->close());

        return $count;
    }

    /**
     * What the file says about itself.
     *
     * @param  array<string, mixed>  $filters  Filters applied to this export.
     * @return array<string, mixed>
     */
    private function header(array $filters): array
    {
        return [
            'generated_at' => gmdate('c'),
            'site' => url('/'),
            'source_locale' => $this->config->source(),
            'plugin' => '',
            'counts' => [
                'total' => $this->translations->count($filters),
            ],
            'filters' => array_filter(
                $filters,
                static fn ($value): bool => $value !== '' && $value !== false && $value !== null
            ),
        ];
    }
}
