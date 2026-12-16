<?php

declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Dto;

/**
 * The outcome of one batched translation attempt.
 *
 * Providers never throw; they return this object so callers (in particular the
 * fallback chain) can merge partial successes, retry the remaining ids with the
 * next provider, and record instrumentation. The error message is always safe to
 * log: implementations must strip credentials before populating it.
 */
final class TranslationBatchResult
{
    /**
     * Everything one provider attempt produced, successes and failures alike.
     *
     * @param  array<string, TranslationResult>  $results  Successful translations keyed by segment id.
     * @param  string[]  $failed  Segment ids that were not translated.
     * @param  string  $provider_id  Provider that produced this result.
     * @param  int  $request_count  Number of external HTTP requests performed.
     * @param  int  $duration_ms  Total time spent talking to the provider.
     * @param  string|null  $error  Safe, credential-free error description.
     */
    public function __construct(
        public readonly array $results = [],
        public readonly array $failed = [],
        public readonly string $provider_id = '',
        public readonly int $request_count = 0,
        public readonly int $duration_ms = 0,
        public readonly ?string $error = null
    ) {}

    /**
     * Build a result where every requested id failed.
     *
     * @param  string  $provider_id  Provider id.
     * @param  string[]  $ids  Requested segment ids.
     * @param  string  $error  Safe error description.
     * @param  int  $request_count  Requests attempted.
     * @param  int  $duration_ms  Time spent.
     */
    public static function failure(string $provider_id, array $ids, string $error, int $request_count = 0, int $duration_ms = 0): self
    {
        return new self([], array_values($ids), $provider_id, $request_count, $duration_ms, $error);
    }

    /**
     * A single translated segment, if present.
     *
     * @param  string  $id  Segment id.
     */
    public function get(string $id): ?TranslationResult
    {
        return $this->results[$id] ?? null;
    }

    /**
     * Whether the batch produced at least one translation.
     */
    public function hasResults(): bool
    {
        return $this->results !== [];
    }

    /**
     * Combine this result with a later attempt.
     *
     * Earlier results win, so a fallback provider only fills the gaps. Ids that
     * were resolved by either attempt are removed from the failed list.
     *
     * @param  self  $other  Result from the next provider in the chain.
     */
    public function merge(self $other): self
    {
        $results = $this->results + $other->results;
        $failed = array_values(
            array_diff(
                array_unique(array_merge($this->failed, $other->failed)),
                array_keys($results)
            )
        );

        return new self(
            $results,
            $failed,
            $this->provider_id !== '' ? $this->provider_id : $other->provider_id,
            $this->request_count + $other->request_count,
            $this->duration_ms + $other->duration_ms,
            $this->error ?? $other->error
        );
    }
}
