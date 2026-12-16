<?php

declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Memory;

use CloudCatch\StatamicTranslator\Contracts\StreamingMemoryFormat;
use CloudCatch\StatamicTranslator\Dto\MemoryRecord;
use CloudCatch\StatamicTranslator\Support\Text;
use Generator;
use RuntimeException;

/**
 * A spreadsheet of translations, for a reviewer who does not have a CAT tool.
 *
 * The first bytes are a UTF-8 BOM so Excel opens the file as unicode rather than
 * guessing a code page and mangling anything that is not English. Columns it does
 * not recognise are ignored on the way back in, and an empty translation cell
 * means the reviewer had nothing to say about that column — never that the
 * stored value should be erased.
 */
final class CsvFormat implements StreamingMemoryFormat
{
    /**
     * UTF-8 byte-order mark.
     */
    private const BOM = "\xEF\xBB\xBF";

    /**
     * Column names written, in order.
     *
     * `source` rather than `source_text` because a spreadsheet header is read by
     * a person, and "source" is what they will call the column anyway.
     */
    private const COLUMNS = [
        'source_hash',
        'source_locale',
        'source',
        'locale',
        'automatic',
        'manual',
        'status',
        'is_locked',
        'provider',
        'updated_at',
    ];

    /**
     * Names a file may use for a column we already have.
     *
     * The `language_from` / `word_from` family is what Weglot's CSV export
     * calls its columns. Its `word_to` holds the one translation Weglot has,
     * and a separate `quality` column says whether a machine or a person
     * wrote it; {@see self::row()} files it under automatic or manual from that.
     */
    private const ALIASES = [
        'source_text' => 'source',
        'locked' => 'is_locked',
        'language_from' => 'source_locale',
        'language_to' => 'locale',
        'word_from' => 'source',
        'word_to' => 'translation',
        'target' => 'translation',
    ];

    /**
     * Columns read on the way in that are not written on the way out.
     */
    private const READ_ONLY = [
        'source_text',
        'context',
        'model',
        'translation',
        'quality',
    ];

    /**
     * Cell separators a spreadsheet may have saved the file with.
     *
     * Excel writes whichever its locale uses -- a semicolon wherever the comma
     * is the decimal mark -- and Weglot exports semicolons outright.
     */
    private const DELIMITERS = [',', ';', "\t"];

    /**
     * Short name used in requests, commands and filenames.
     */
    public function id(): string
    {
        return 'csv';
    }

    /**
     * Filename extension, without the dot.
     */
    public function extension(): string
    {
        return 'csv';
    }

    /**
     * Content type to serve a download as.
     */
    public function contentType(): string
    {
        return 'text/csv';
    }

    /**
     * BOM and header row.
     *
     * @param  array<string, mixed>  $header  Unused: a spreadsheet has no place for it.
     */
    public function open(array $header): string
    {
        unset($header);

        return self::BOM.$this->line(self::COLUMNS);
    }

    /**
     * One row per record.
     *
     * @param  MemoryRecord[]  $records  Records.
     */
    public function write(array $records): string
    {
        $out = '';

        foreach ($records as $record) {
            $row = $record->toArray();
            $out .= $this->line(
                [
                    $row['source_hash'],
                    $row['source_locale'],
                    $row['source_text'],
                    $row['locale'],
                    $row['automatic'] ?? '',
                    $row['manual'] ?? '',
                    $row['status'],
                    $row['is_locked'],
                    $row['provider'],
                    $row['updated_at'],
                ]
            );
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
     * Read a spreadsheet back into records.
     *
     * @param  string  $contents  File contents.
     * @return array{records: MemoryRecord[], header: array<string, mixed>, messages: string[], invalid: int}
     */
    public function parse(string $contents): array
    {
        $records = [];
        $messages = [];
        $invalid = 0;

        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- php://temp is a stream, not a disk path.
        $handle = fopen('php://temp', 'r+');

        if ($handle === false) {
            return [
                'records' => [],
                'header' => [],
                'messages' => [Text::t('The uploaded file could not be read.')],
                'invalid' => 1,
            ];
        }

        try {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite, WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_fwrite -- php://temp is a stream, not a disk path.
            fwrite($handle, $contents);
            rewind($handle);

            foreach ($this->rows($handle) as $result) {
                if (is_string($result)) {
                    $invalid++;
                    $messages[] = $result;

                    continue;
                }

                $records[] = $result;
            }
        } finally {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Pair of the php://temp handle above.
            fclose($handle);
        }

        return [
            'records' => $records,
            'header' => [],
            'messages' => $messages,
            'invalid' => $invalid,
        ];
    }

    /**
     * Walk a spreadsheet's rows in order without holding the file.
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
            yield from $this->rows($handle, $skip);
        } finally {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Pair of the fopen above.
            fclose($handle);
        }
    }

    /**
     * Read rows from an open handle, header first.
     *
     * `fgetcsv()` rather than a line split, so a quoted cell that spans lines
     * -- which a spreadsheet writes for any translation with a paragraph break
     * -- is one row here, as it is to the spreadsheet.
     *
     * @param  resource  $handle  Handle positioned at the start of the file.
     * @param  int  $skip  Records already consumed.
     * @return Generator<int, MemoryRecord|string>
     */
    private function rows($handle, int $skip = 0): Generator
    {
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- Local stream the importer owns.
        if (fread($handle, strlen(self::BOM)) !== self::BOM) {
            rewind($handle);
        }

        $delimiter = $this->sniffDelimiter($handle);
        $columns = [];
        $number = 0;
        $ordinal = 0;

        while (false !== ($fields = fgetcsv($handle, 0, $delimiter, '"', '\\'))) {
            $number++;

            // A blank line comes back as a single null cell.
            if ([null] === $fields || $fields === []) {
                continue;
            }

            if ($columns === []) {
                $columns = $this->mapColumns($fields);

                continue;
            }

            $ordinal++;

            if ($ordinal <= $skip) {
                continue;
            }

            yield $this->row($fields, $columns, $number);
        }
    }

    /**
     * Which separator the header line uses, leaving the handle where it was.
     *
     * The header holds only column names, so whichever candidate appears most
     * often in it is the separator; a name never contains a semicolon or a tab.
     *
     * @param  resource  $handle  Handle positioned just after any BOM.
     */
    private function sniffDelimiter($handle): string
    {
        $position = ftell($handle);
        $header = fgets($handle);

        if ($position !== false) {
            fseek($handle, $position);
        }

        if (! is_string($header)) {
            return ',';
        }

        $best = ',';
        $count = -1;

        foreach (self::DELIMITERS as $delimiter) {
            $seen = substr_count($header, $delimiter);

            if ($seen > $count) {
                $best = $delimiter;
                $count = $seen;
            }
        }

        return $best;
    }

    /**
     * Roughly how many rows a block holds: one per line break outside quotes.
     *
     * A quoted cell may span lines -- Weglot writes a list of links as one cell
     * with a break after each -- so a bare newline count would run well past
     * the real total and leave the progress bar stuck short of the end. Quote
     * state is tracked instead: every `"` flips it, which a doubled `""` inside
     * a cell flips twice and so leaves alone. The state is carried between
     * blocks. Still an estimate, since the header is one of the lines.
     *
     * @param  string  $block  Next block of bytes.
     * @param  string  $carry  `"` when the previous block ended inside a quoted cell; updated in place.
     */
    public function countHint(string $block, string &$carry): int
    {
        $quoted = $carry === '"';
        $rows = 0;

        // Splitting on the quote character leaves the pieces alternating
        // between outside and inside a cell, starting from the carried state.
        foreach (explode('"', $block) as $piece) {
            if (! $quoted) {
                $rows += substr_count($piece, "\n");
            }

            $quoted = ! $quoted;
        }

        // The loop flips once more than there were quotes; undo that.
        $quoted = ! $quoted;
        $carry = $quoted ? '"' : '';

        return $rows;
    }

    /**
     * One data row into a record.
     *
     * @param  array<int, string|null>  $fields  Cells.
     * @param  array<int, string|null>  $columns  Header map from {@see self::mapColumns()}.
     * @param  int  $number  1-based row number including the header, for messages.
     * @return MemoryRecord|string A record, or a message saying why the row was skipped.
     */
    private function row(array $fields, array $columns, int $number)
    {
        $data = [];
        foreach ($columns as $index => $name) {
            if ($name === null || ! isset($fields[$index])) {
                continue;
            }

            // An empty translation cell is "no change", not a blanking, so
            // the column is omitted and the importer leaves the stored value.
            if (in_array($name, ['automatic', 'manual'], true) && (string) $fields[$index] === '') {
                continue;
            }

            $data[$name] = $this->rearm((string) $fields[$index]);
        }

        if (isset($data['source']) && ! isset($data['source_text'])) {
            $data['source_text'] = $data['source'];
        }

        // A single "translation" column, Weglot-style, is machine output unless
        // the row's quality says a person produced it.
        if (isset($data['translation'])) {
            $quality = strtolower(trim((string) ($data['quality'] ?? '')));
            $column = $quality === '' || $quality === 'automatic' ? 'automatic' : 'manual';

            if ($data['translation'] !== '' && ! isset($data[$column])) {
                $data[$column] = $data['translation'];
            }
        }

        unset($data['translation'], $data['quality']);

        foreach (['source_text', 'automatic', 'manual'] as $column) {
            if (isset($data[$column])) {
                $data[$column] = WeglotMarkup::toMarkers($data[$column]);
            }
        }

        $record = MemoryRecord::fromArray($data);

        if ($record === null) {
            return sprintf(
                /* translators: %d: row number, 1-based including the header. */
                Text::t('Row %d does not say which string in which language it translates, and was skipped.'),
                $number
            );
        }

        return $record;
    }

    /**
     * Map a header row onto the columns we know.
     *
     * Unknown names become null so their cells are dropped, which is how a
     * reviewer adding a "notes" column does not break the import.
     *
     * @param  string[]  $fields  Header cells.
     * @return array<int, string|null>
     */
    private function mapColumns(array $fields): array
    {
        $mapped = [];

        foreach ($fields as $index => $name) {
            $key = strtolower(trim((string) $name));
            $key = self::ALIASES[$key] ?? $key;

            $mapped[$index] = in_array($key, self::COLUMNS, true) || in_array($key, self::READ_ONLY, true)
                ? $key
                : null;
        }

        return $mapped;
    }

    /**
     * Characters a spreadsheet reads as the start of a formula rather than text.
     *
     * Tab and carriage return are here because Excel strips leading whitespace
     * before deciding, so a cell beginning "\t=cmd" is a formula to it and an
     * ordinary string to anything checking only the first character.
     */
    private const FORMULA_LEADERS = ['=', '+', '-', '@', "\t", "\r"];

    /**
     * Encode one CSV row.
     *
     * @param  array<int, string|null>  $fields  Cells.
     */
    private function line(array $fields): string
    {
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- php://temp is a stream, not a disk path.
        $handle = fopen('php://temp', 'r+');

        if ($handle === false) {
            return '';
        }

        // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_fputcsv -- php://temp is a stream, not a disk path.
        fputcsv($handle, array_map([$this, 'defuse'], $fields), ',', '"', '\\');
        rewind($handle);
        $line = stream_get_contents($handle);
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Pair of the php://temp handle above.
        fclose($handle);

        return is_string($line) ? $line : '';
    }

    /**
     * Stop a spreadsheet from treating an exported cell as a formula.
     *
     * Everything in this file is text the site translated, and a good deal of it
     * arrived from outside: a product title, a comment, a form label, anything a
     * visitor can get onto a page. A cell beginning with `=` is a formula to
     * Excel, LibreOffice and Sheets alike, and the interesting ones are not
     * arithmetic -- `=HYPERLINK` and the DDE family reach outside the document
     * entirely. The export is opened by an administrator, on their own machine,
     * from a file the site told them was its translation memory.
     *
     * A leading apostrophe is the cross-spreadsheet way of saying "this is
     * text", and a spreadsheet drops it again when the file is saved. Nothing
     * guarantees the file comes back through a spreadsheet, though, so
     * {@see self::rearm()} undoes this on the way in as well -- otherwise
     * exporting and re-importing without editing anything would slowly grow an
     * apostrophe on every string that starts with a minus sign.
     *
     * @param  string|null  $value  Cell value.
     */
    private function defuse(?string $value): string
    {
        $value = (string) $value;

        if ($value === '') {
            return $value;
        }

        return in_array($value[0], self::FORMULA_LEADERS, true) ? "'".$value : $value;
    }

    /**
     * Undo {@see self::defuse()} for a cell that came back unedited.
     *
     * Narrow on purpose: only an apostrophe standing immediately in front of one
     * of the characters this file escapes is removed. A translation that simply
     * begins with an apostrophe -- which in several languages is ordinary
     * punctuation -- is left exactly as the reviewer wrote it.
     *
     * @param  string  $value  Cell value as read from the file.
     */
    private function rearm(string $value): string
    {
        if (strlen($value) < 2 || $value[0] !== "'") {
            return $value;
        }

        return in_array($value[1], self::FORMULA_LEADERS, true) ? substr($value, 1) : $value;
    }
}
