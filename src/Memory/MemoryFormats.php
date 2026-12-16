<?php

declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Memory;

use CloudCatch\StatamicTranslator\Contracts\MemoryFormat;

/**
 * The file formats a memory can travel as.
 *
 * Built fresh each time rather than reused: XLIFF has to hold the tree until the
 * last record arrives, so a second export on the same instance would write the
 * first one again.
 */
final class MemoryFormats
{
    /**
     * Short names a request, a command or a filename may use.
     */
    public const IDS = ['jsonl', 'csv', 'xliff'];

    /**
     * Build the format named by a request.
     *
     * @param  string  $id  One of {@see self::IDS}.
     */
    public function make(string $id): ?MemoryFormat
    {
        return match ($id) {
            'jsonl' => new JsonlFormat,
            'csv' => new CsvFormat,
            'xliff' => new XliffDocument,
            default => null,
        };
    }

    /**
     * Guess the format from a filename or the start of the file.
     *
     * The filename wins when it is one we know: a spreadsheet saved as `.csv` is
     * still a spreadsheet even if its first cell happens to look like JSON.
     *
     * @param  string  $contents  File contents.
     * @param  string  $filename  Original name, when known.
     */
    public function detect(string $contents, string $filename = ''): ?MemoryFormat
    {
        $extension = strtolower(pathinfo($filename, PATHINFO_EXTENSION));

        if (in_array($extension, ['jsonl', 'ndjson'], true)) {
            return $this->make('jsonl');
        }

        if ($extension === 'csv') {
            return $this->make('csv');
        }

        if (in_array($extension, ['xlf', 'xliff'], true)) {
            return $this->make('xliff');
        }

        $start = ltrim($contents);

        if (str_starts_with($start, '{') && str_contains(substr($start, 0, 240), JsonlFormat::HEADER_KEY)) {
            return $this->make('jsonl');
        }

        if (str_starts_with($start, '<') || str_starts_with($start, '<?xml')) {
            return $this->make('xliff');
        }

        return $this->make('csv');
    }
}
