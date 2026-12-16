<?php

declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Contracts;

use CloudCatch\StatamicTranslator\Dto\MemoryRecord;
use Generator;

/**
 * A memory format that can be read a record at a time from a file on disk.
 *
 * {@see MemoryFormat::parse()} wants the whole file as one string, which is
 * the right shape for a test fixture and the wrong one for a migration: an
 * export from another translation service is routinely tens of megabytes, and
 * a parser that materialises all of it cannot finish inside one request.
 * Reading from a path lets the importer walk the file in pieces, stop when it
 * runs out of time, and pick up where it left off on the next run.
 */
interface StreamingMemoryFormat extends MemoryFormat
{
    /**
     * Walk a file's records in order.
     *
     * Yields a {@see MemoryRecord} for each row that could be read and a
     * message string for each one that could not, so that a caller counting
     * what it has consumed sees the same sequence every time and can skip
     * exactly what it saw before. A file that cannot be read at all -- not
     * found, not well-formed -- is a RuntimeException.
     *
     * @param  string  $path  Readable local path.
     * @param  int  $skip  Records (good and bad) already consumed.
     * @return Generator<int, MemoryRecord|string>
     *
     * @throws \RuntimeException When the file cannot be read.
     */
    public function stream(string $path, int $skip = 0): Generator;

    /**
     * Roughly how many records a block of the file holds.
     *
     * Called with consecutive blocks while the file is being staged, so a
     * progress bar has a total to draw against before the parse begins.
     * `$carry` holds the tail of the previous block, so a record boundary
     * split across two blocks is counted once and not zero or two times.
     *
     * @param  string  $block  Next block of bytes.
     * @param  string  $carry  Tail carried from the previous call; updated in place.
     */
    public function countHint(string $block, string &$carry): int;
}
