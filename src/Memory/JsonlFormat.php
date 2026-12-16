<?php

declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Memory;

use CloudCatch\StatamicTranslator\Contracts\StreamingMemoryFormat;
use CloudCatch\StatamicTranslator\Dto\MemoryRecord;
use CloudCatch\StatamicTranslator\Support\Text;
use Generator;
use RuntimeException;

/**
 * One JSON object per line: the format sites talk to each other in.
 *
 * Line-delimited rather than one big JSON document, because a document has to
 * be complete before it can be read at all. A line can be written as it is
 * found and read one at a time, so the size of a memory never decides whether
 * a migration is possible.
 *
 * The first line describes the file. Anything that reads this format can tell
 * from that line alone what it is holding, which is what makes an export from
 * one site safe to hand to a version of the plugin that is not the same.
 */
final class JsonlFormat implements StreamingMemoryFormat
{
    /**
     * Key that marks the header line, and the version of the shape that follows.
     */
    public const HEADER_KEY = 'translator_memory';

    /**
     * Shape version written into the header.
     */
    public const VERSION = 1;

    /**
     * Short name used in requests, commands and filenames.
     */
    public function id(): string
    {
        return 'jsonl';
    }

    /**
     * Filename extension, without the dot.
     */
    public function extension(): string
    {
        return 'jsonl';
    }

    /**
     * Content type to serve a download as.
     */
    public function contentType(): string
    {
        return 'application/x-ndjson';
    }

    /**
     * The header line.
     *
     * @param  array<string, mixed>  $header  What the exporting site knows about this file.
     */
    public function open(array $header): string
    {
        return $this->line([self::HEADER_KEY => self::VERSION] + $header);
    }

    /**
     * One line per record.
     *
     * @param  MemoryRecord[]  $records  Records.
     */
    public function write(array $records): string
    {
        $out = '';
        foreach ($records as $record) {
            $out .= $this->line($record->toArray());
        }

        return $out;
    }

    /**
     * Nothing follows the last record.
     */
    public function close(): string
    {
        return '';
    }

    /**
     * Read a file back into records.
     *
     * @param  string  $contents  File contents.
     * @return array{records: MemoryRecord[], header: array<string, mixed>, messages: string[], invalid: int}
     */
    public function parse(string $contents): array
    {
        $records = [];
        $header = [];
        $messages = [];
        $invalid = 0;
        $number = 0;

        foreach (preg_split('/\r\n|\n|\r/', $contents) as $line) {
            $number++;

            $result = $this->readLine((string) $line, $number, $header);

            if ($result === null) {
                continue;
            }

            if (is_string($result)) {
                $invalid++;
                $messages[] = $result;

                continue;
            }

            $records[] = $result;
        }

        return [
            'records' => $records,
            'header' => $header,
            'messages' => $messages,
            'invalid' => $invalid,
        ];
    }

    /**
     * Walk a file's records in order, one line at a time.
     *
     * @param  string  $path  Readable local path.
     * @param  int  $skip  Records already consumed.
     * @return Generator<int, MemoryRecord|string>
     *
     * @throws RuntimeException When the file cannot be opened.
     */
    public function stream(string $path, int $skip = 0): Generator
    {
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Local temporary file the importer owns.
        $handle = fopen($path, 'rb');

        if ($handle === false) {
            throw new RuntimeException(Text::t('The uploaded file could not be read.'));
        }

        try {
            $header = [];
            $number = 0;
            $ordinal = 0;

            while (false !== ($line = fgets($handle))) {
                $number++;

                $result = $this->readLine($line, $number, $header);

                if ($result === null) {
                    continue;
                }

                $ordinal++;

                if ($ordinal <= $skip) {
                    continue;
                }

                yield $result;
            }
        } finally {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Pair of the fopen above.
            fclose($handle);
        }
    }

    /**
     * Roughly how many records a block holds: one per line, less the header.
     *
     * @param  string  $block  Next block of bytes.
     * @param  string  $carry  Unused: a newline cannot be split across blocks.
     */
    public function countHint(string $block, string &$carry): int
    {
        $carry = '';

        return substr_count($block, "\n");
    }

    /**
     * One line of the file.
     *
     * @param  string  $line  Raw line.
     * @param  int  $number  1-based line number, for messages.
     * @param  array<string, mixed>  $header  Header seen so far; set when this line is it.
     * @return MemoryRecord|string|null A record, a message for a bad line, or null for a line that is nothing.
     */
    private function readLine(string $line, int $number, array &$header)
    {
        $line = trim($line);

        if ($line === '') {
            return null;
        }

        $data = json_decode($line, true);

        if (! is_array($data)) {
            return sprintf(
                /* translators: %d: line number. */
                Text::t('Line %d is not valid JSON and was skipped.'),
                $number
            );
        }

        if (isset($data[self::HEADER_KEY])) {
            $header = $data;

            return null;
        }

        $record = MemoryRecord::fromArray($data);

        if ($record === null) {
            return sprintf(
                /* translators: %d: line number. */
                Text::t('Line %d does not say which string in which language it translates, and was skipped.'),
                $number
            );
        }

        return $record;
    }

    /**
     * Encode one line.
     *
     * Slashes and unicode stay as they are: the file is read by machines, and an
     * escaped copy of the same text is harder to diff for no gain.
     *
     * @param  array<string, mixed>  $data  Row.
     */
    private function line(array $data): string
    {
        $json = json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return $json === false ? '' : $json."\n";
    }
}
