<?php

declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Dto;

/**
 * One translation file being written into the memory, as stored.
 *
 * `processed` is the number of records the runner has consumed so far, and is
 * the point the next run resumes from. `total_records` is an estimate taken
 * while the file was staged, good enough to draw a progress bar with.
 */
final class ImportJob
{
    public const STATUS_QUEUED = 'queued';

    public const STATUS_RUNNING = 'running';

    public const STATUS_DONE = 'done';

    public const STATUS_FAILED = 'failed';

    public const STATUS_CANCELLED = 'cancelled';

    /**
     * Statuses under which a job still has work to do.
     */
    public const ACTIVE = [self::STATUS_QUEUED, self::STATUS_RUNNING];

    /**
     * Holds one stored row.
     *
     * @param  int  $id  Row id.
     * @param  string  $status  One of the STATUS_* constants.
     * @param  string  $format  Memory format id.
     * @param  string  $strategy  Import strategy.
     * @param  bool  $dry_run  Whether nothing is written.
     * @param  string  $filename  Name the file was uploaded under.
     * @param  int  $total_bytes  Size of the staged file.
     * @param  int  $total_records  Estimated records in the file.
     * @param  int  $processed  Records consumed so far.
     * @param  array<string, mixed>  $report  Import report so far.
     * @param  string  $error  Why the job failed, or empty.
     * @param  string  $lock_until  GMT datetime a running claim expires at.
     * @param  int  $created_by  User who uploaded the file.
     * @param  string  $created_at  GMT datetime.
     * @param  string  $updated_at  GMT datetime.
     */
    public function __construct(
        public readonly int $id,
        public readonly string $status,
        public readonly string $format,
        public readonly string $strategy,
        public readonly bool $dry_run,
        public readonly string $filename,
        public readonly int $total_bytes,
        public readonly int $total_records,
        public readonly int $processed,
        public readonly array $report,
        public readonly string $error,
        public readonly string $lock_until,
        public readonly int $created_by,
        public readonly string $created_at,
        public readonly string $updated_at
    ) {}

    /**
     * Build from a database row.
     *
     * @param  object  $row  Row from the import jobs table.
     */
    public static function fromRow(object $row): self
    {
        return new self(
            (int) $row->id,
            (string) $row->status,
            (string) $row->format,
            (string) $row->strategy,
            (bool) (int) $row->dry_run,
            (string) $row->filename,
            (int) $row->total_bytes,
            (int) $row->total_records,
            (int) $row->processed,
            self::decode($row->report),
            (string) ($row->error ?? ''),
            (string) $row->lock_until,
            (int) $row->created_by,
            (string) $row->created_at,
            (string) $row->updated_at
        );
    }

    /**
     * Whether the job still has work to do.
     */
    public function isActive(): bool
    {
        return in_array($this->status, self::ACTIVE, true);
    }

    /**
     * The shape the REST API and the admin screen see.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $total = max($this->total_records, $this->processed);
        $percent = $total > 0 ? (int) floor($this->processed / $total * 100) : 0;

        if ($this->status === self::STATUS_DONE) {
            $percent = 100;
        }

        return [
            'id' => $this->id,
            'status' => $this->status,
            'format' => $this->format,
            'strategy' => $this->strategy,
            'dry_run' => $this->dry_run,
            'filename' => $this->filename,
            'total_bytes' => $this->total_bytes,
            'processed' => $this->processed,
            'total_estimate' => $this->total_records,
            'percent' => min(100, max(0, $percent)),
            'report' => $this->report,
            'error' => $this->error,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }

    /**
     * A JSON column back into an array.
     *
     * @param  mixed  $value  Column value.
     * @return array<string, mixed>
     */
    private static function decode($value): array
    {
        if (! is_string($value) || $value === '') {
            return [];
        }

        $decoded = json_decode($value, true);

        return is_array($decoded) ? $decoded : [];
    }
}
