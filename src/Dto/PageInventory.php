<?php

declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Dto;

/**
 * One page's inventory in one language, as stored.
 *
 * `current_build` and `pending_build` are separate on purpose: a build in
 * progress, or one that failed, never takes the last good inventory away.
 */
final class PageInventory
{
    public const STATUS_IDLE = 'idle';

    public const STATUS_BUILDING = 'building';

    public const TYPE_POST = 'post';

    /**
     * Holds one stored row.
     *
     * @param  int  $id  Row id.
     * @param  string  $object_type  One of the TYPE_* constants.
     * @param  int  $object_id  Object id.
     * @param  string  $locale  Language the page was read in.
     * @param  string  $url  Translated URL that was rendered.
     * @param  string  $status  One of the STATUS_* constants.
     * @param  string  $current_build  Build readers use, or empty when there is none yet.
     * @param  string  $pending_build  Build in progress, or empty.
     * @param  string|null  $build_started_at  When the pending build was claimed, GMT.
     * @param  string|null  $generated_at  When the current build was made current, GMT.
     * @param  string|null  $last_viewed_at  When anyone last read it, GMT.
     * @param  bool  $is_stale  Whether the page has changed since the current build.
     * @param  string  $failure_code  Why the last build failed, or empty.
     * @param  string  $failure_detail  What the failure reported, or empty.
     * @param  int  $item_count  Strings in the current build.
     * @param  bool  $truncated  Whether the current build hit the string limit.
     */
    public function __construct(
        public readonly int $id,
        public readonly string $object_type,
        public readonly int $object_id,
        public readonly string $locale,
        public readonly string $url,
        public readonly string $status,
        public readonly string $current_build,
        public readonly string $pending_build,
        public readonly ?string $build_started_at,
        public readonly ?string $generated_at,
        public readonly ?string $last_viewed_at,
        public readonly bool $is_stale,
        public readonly string $failure_code,
        public readonly string $failure_detail,
        public readonly int $item_count,
        public readonly bool $truncated
    ) {}

    /**
     * Build from a database row.
     *
     * @param  object  $row  Row from the inventories table.
     */
    public static function fromRow(object $row): self
    {
        return new self(
            (int) $row->id,
            (string) $row->object_type,
            (int) $row->object_id,
            (string) $row->locale,
            (string) $row->url,
            (string) $row->status,
            (string) $row->current_build,
            (string) $row->pending_build,
            $row->build_started_at === null ? null : (string) $row->build_started_at,
            $row->generated_at === null ? null : (string) $row->generated_at,
            $row->last_viewed_at === null ? null : (string) $row->last_viewed_at,
            (bool) (int) $row->is_stale,
            (string) $row->failure_code,
            (string) $row->failure_detail,
            (int) $row->item_count,
            (bool) (int) $row->truncated
        );
    }

    /**
     * Whether there is a finished inventory to read.
     */
    public function hasInventory(): bool
    {
        return $this->current_build !== '';
    }

    /**
     * Whether a build is in progress.
     */
    public function isBuilding(): bool
    {
        return $this->status === self::STATUS_BUILDING;
    }
}
