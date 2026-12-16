<?php

declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Dto;

use CloudCatch\StatamicTranslator\Database\TranslationRepository;
use CloudCatch\StatamicTranslator\HTML\InlineMarkup;

/**
 * One translated string as it travels between sites.
 *
 * A stored translation points at a segment by row id, and row ids differ from
 * one database to the next. A record carries the identity itself -- the source
 * language, the source text and the hash of it -- so the receiving site can find
 * or rebuild the segment it belongs to without ever being told an id.
 */
final class MemoryRecord
{
    /**
     * The columns a record travels as, in the order files present them.
     *
     * @var string[]
     */
    public const COLUMNS = [
        'source_locale',
        'source_hash',
        'context',
        'source_text',
        'locale',
        'automatic',
        'manual',
        'status',
        'provider',
        'model',
        'is_locked',
        'updated_at',
    ];

    /**
     * A translation, complete with the identity of the string it translates.
     *
     * @param  string  $source_locale  Language the source text is written in.
     * @param  string  $source_hash  Identity hash as the exporting site had it.
     * @param  string  $context  Context domain, empty for page content.
     * @param  string  $source_text  Exact source text.
     * @param  string  $locale  Target language.
     * @param  string|null  $automatic  Machine translation, if any.
     * @param  string|null  $manual  Human translation, if any.
     * @param  TranslationStatus  $status  Lifecycle status.
     * @param  bool  $is_locked  Whether the row is protected from automatic overwrite.
     * @param  string  $provider  Provider that produced the automatic value.
     * @param  string  $model  Model identifier, if reported.
     * @param  string  $updated_at  UTC timestamp of the last change, for reference only.
     * @param  array  $provided  Columns the file actually named.
     */
    public function __construct(
        public readonly string $source_locale,
        public readonly string $source_hash,
        public readonly string $context,
        public readonly string $source_text,
        public readonly string $locale,
        public readonly ?string $automatic,
        public readonly ?string $manual,
        public readonly TranslationStatus $status,
        public readonly bool $is_locked,
        public readonly string $provider = '',
        public readonly string $model = '',
        public readonly string $updated_at = '',
        public readonly array $provided = [
            'automatic' => true,
            'manual' => true,
        ]
    ) {}

    /**
     * Build a record from an export row.
     *
     * @param  object  $row  Row as {@see TranslationRepository::export_batch()} returns it.
     */
    public static function fromRow(object $row): self
    {
        return new self(
            (string) $row->source_locale,
            (string) $row->s_hash,
            (string) ($row->s_context ?? ''),
            (string) $row->source_text,
            (string) $row->locale,
            $row->automatic_translation === null ? null : (string) $row->automatic_translation,
            $row->manual_translation === null ? null : (string) $row->manual_translation,
            TranslationStatus::tryFrom((string) $row->status) ?? TranslationStatus::Pending,
            (bool) (int) $row->is_locked,
            (string) ($row->provider ?? ''),
            (string) ($row->model ?? ''),
            (string) ($row->updated_at ?? '')
        );
    }

    /**
     * Build a record from a decoded file row.
     *
     * Returns null when the row cannot identify a string to translate. Anything
     * else missing is filled in: a file written by hand, or by a spreadsheet that
     * dropped a column, still imports.
     *
     * @param  array<string, mixed>  $data  Row keyed by column name.
     */
    public static function fromArray(array $data): ?self
    {
        $source_text = isset($data['source_text']) ? (string) $data['source_text'] : '';
        $locale = isset($data['locale']) ? (string) $data['locale'] : '';

        if (trim($source_text) === '' || trim($locale) === '') {
            return null;
        }

        $automatic = self::text($data, 'automatic');
        $manual = self::text($data, 'manual');
        $status = TranslationStatus::tryFrom((string) ($data['status'] ?? ''));

        if ($status === null) {
            // A file that says nothing about status still says which value it carries.
            $status = $manual !== null ? TranslationStatus::Manual : TranslationStatus::Translated;
        }

        return new self(
            (string) ($data['source_locale'] ?? ''),
            (string) ($data['source_hash'] ?? ''),
            (string) ($data['context'] ?? ''),
            $source_text,
            $locale,
            $automatic,
            $manual,
            $status,
            self::flag($data['is_locked'] ?? null, $manual !== null),
            (string) ($data['provider'] ?? ''),
            (string) ($data['model'] ?? ''),
            (string) ($data['updated_at'] ?? ''),
            [
                'automatic' => array_key_exists('automatic', $data),
                'manual' => array_key_exists('manual', $data),
            ]
        );
    }

    /**
     * The record as a file row.
     *
     * @return array<string, string|null>
     */
    public function toArray(): array
    {
        return [
            'source_locale' => $this->source_locale,
            'source_hash' => $this->source_hash,
            'context' => $this->context,
            'source_text' => $this->source_text,
            'locale' => $this->locale,
            'automatic' => $this->automatic,
            'manual' => $this->manual,
            'status' => $this->status->value,
            'provider' => $this->provider,
            'model' => $this->model,
            'is_locked' => $this->is_locked ? '1' : '0',
            'updated_at' => $this->updated_at,
        ];
    }

    /**
     * The same record under a corrected identity.
     *
     * @param  string  $source_hash  Hash recomputed by the receiving site.
     */
    public function withHash(string $source_hash): self
    {
        return $this->copy(['source_hash' => $source_hash]);
    }

    /**
     * The same record in a language whose name has been normalized.
     *
     * @param  string  $locale  Normalized target locale.
     */
    public function withLocale(string $locale): self
    {
        return $this->copy(['locale' => $locale]);
    }

    /**
     * The same record carrying a different source language.
     *
     * @param  string  $source_locale  Source locale.
     */
    public function withSourceLocale(string $source_locale): self
    {
        return $this->copy(['source_locale' => $source_locale]);
    }

    /**
     * Whether the file named this translation column.
     *
     * A missing column, or an empty spreadsheet cell, is not a value. A JSONL
     * row that writes `"manual":null` is: that is how overwrite clears a
     * human translation the file does not carry.
     *
     * @param  string  $column  `automatic` or `manual`.
     */
    public function provided(string $column): bool
    {
        return (bool) ($this->provided[$column] ?? false);
    }

    /**
     * The same record with one identity field replaced.
     *
     * @param  array<string, string>  $changes  Fields to replace.
     */
    private function copy(array $changes): self
    {
        return new self(
            $changes['source_locale'] ?? $this->source_locale,
            $changes['source_hash'] ?? $this->source_hash,
            $this->context,
            $this->source_text,
            $changes['locale'] ?? $this->locale,
            $this->automatic,
            $this->manual,
            $this->status,
            $this->is_locked,
            $this->provider,
            $this->model,
            $this->updated_at,
            $this->provided
        );
    }

    /**
     * The value a site would render: human translation wins, else machine.
     */
    public function effective(): ?string
    {
        return $this->manual ?? $this->automatic;
    }

    /**
     * Whether the record actually carries a translation.
     *
     * A row with neither value says only that somebody looked at this string, and
     * there is nothing about it worth sending anywhere.
     */
    public function hasTranslation(): bool
    {
        return (string) $this->automatic !== '' || (string) $this->manual !== '';
    }

    /**
     * Whether the source text is a sentence carrying inline markup.
     *
     * Those have to keep their markers through the round trip, so they are the
     * ones worth checking before anything is stored.
     */
    public function hasMarkup(): bool
    {
        return str_contains($this->source_text, InlineMarkup::ATTRIBUTE);
    }

    /**
     * Read an optional text column, telling "absent" apart from "empty".
     *
     * An empty cell in a spreadsheet means the reviewer had nothing to say about
     * that column, never that the translation should be erased.
     *
     * @param  array<string, mixed>  $data  Row.
     * @param  string  $key  Column name.
     */
    private static function text(array $data, string $key): ?string
    {
        if (! isset($data[$key]) || $data[$key] === null) {
            return null;
        }

        $value = (string) $data[$key];

        return $value === '' ? null : $value;
    }

    /**
     * Read a flag written by whatever wrote the file.
     *
     * @param  mixed  $value  Raw value.
     * @param  bool  $fallback  Value to use when the column is absent.
     */
    private static function flag(mixed $value, bool $fallback): bool
    {
        if ($value === null || $value === '') {
            return $fallback;
        }

        if (is_bool($value)) {
            return $value;
        }

        return in_array(strtolower((string) $value), ['1', 'true', 'yes', 'y'], true);
    }
}
