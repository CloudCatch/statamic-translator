<?php

declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Contracts;

/**
 * Lightweight background job queue abstraction.
 *
 * Implementations decide how a job is run, for example on Laravel's queue.
 */
interface Queue
{
    /**
     * Schedule a single job to run as soon as possible.
     *
     * @param  string  $hook  Action hook to fire.
     * @param  array<int, mixed>  $args  Arguments passed to the hook.
     * @param  int  $delay  Seconds from now the job becomes due, at least 1.
     *                      Jobs sharing a due time can land in the same cron
     *                      run, so a caller dispatching several jobs that
     *                      should not all execute in one PHP process can
     *                      space them out with this.
     */
    public function dispatch(string $hook, array $args = [], int $delay = 1): void;
}
