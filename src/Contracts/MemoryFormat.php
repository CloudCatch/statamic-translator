<?php

declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Contracts;

use CloudCatch\StatamicTranslator\Dto\MemoryRecord;

/**
 * A file format a translation memory can travel as.
 *
 * Writing is a three-step conversation rather than one call, so an export of a
 * large memory never has to exist in memory all at once: the exporter opens the
 * file, hands over batches as it reads them, and closes it.
 */
interface MemoryFormat
{
    /**
     * Short name used in requests, commands and filenames.
     */
    public function id(): string;

    /**
     * Filename extension, without the dot.
     */
    public function extension(): string;

    /**
     * Content type to serve a download as.
     */
    public function contentType(): string;

    /**
     * Whatever comes before the first record.
     *
     * @param  array<string, mixed>  $header  What the exporting site knows about this file.
     */
    public function open(array $header): string;

    /**
     * Serialize a batch of records.
     *
     * @param  MemoryRecord[]  $records  Records.
     */
    public function write(array $records): string;

    /**
     * Whatever comes after the last record.
     */
    public function close(): string;

    /**
     * Read a whole file back into records.
     *
     * A file is never rejected wholesale for a bad row: the rows that can be read
     * are returned, and the rest come back as messages the importer reports.
     *
     * @param  string  $contents  File contents.
     * @return array{records: MemoryRecord[], header: array<string, mixed>, messages: string[], invalid: int}
     */
    public function parse(string $contents): array;
}
