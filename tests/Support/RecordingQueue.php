<?php

declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Tests\Support;

use CloudCatch\StatamicTranslator\Contracts\Queue;

/**
 * A queue that remembers what was handed to it instead of scheduling anything.
 *
 * Cron is a poor thing to assert against: a test would have to reach into the
 * options table and read WordPress's schedule back. What a test actually wants to
 * know is whether the code decided to queue work, and with what.
 */
final class RecordingQueue implements Queue
{
    /**
     * Jobs dispatched, in order.
     *
     * @var array<int, array{hook: string, args: array<int, mixed>}>
     */
    public array $jobs = [];

    /**
     * Record a job.
     *
     * @param  string  $hook  Action hook that would have fired.
     * @param  array<int, mixed>  $args  Arguments it would have carried.
     * @param  int  $delay  Seconds from now it would have become due.
     */
    public function dispatch(string $hook, array $args = [], int $delay = 1): void
    {
        $this->jobs[] = [
            'hook' => $hook,
            'args' => $args,
            'delay' => $delay,
        ];
    }

    /**
     * The arguments of every job queued under one hook.
     *
     * @param  string  $hook  Action hook.
     * @return array<int, array<int, mixed>>
     */
    public function args_for(string $hook): array
    {
        $found = [];

        foreach ($this->jobs as $job) {
            if ($job['hook'] === $hook) {
                $found[] = $job['args'];
            }
        }

        return $found;
    }
}
