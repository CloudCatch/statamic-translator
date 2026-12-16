<?php

declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Support;

/**
 * Request-scoped counters, values and timers for one translated page.
 *
 * This is Statamic Translator's own metrics store, not a Query Monitor feature: the
 * pipeline records what it already knows as it goes, and anything that wants to
 * read those numbers (the debug log, the Query Monitor panel) does so afterwards.
 * Nothing here queries, parses or persists anything, so the instrumentation is
 * cheap enough to leave switched on.
 *
 * Timers use hrtime() so they stay accurate at the sub-millisecond scale a warm
 * request is measured in. A handful of major phases are also announced to Query
 * Monitor's timing collector, which is a no-op when Query Monitor is not active.
 */
final class MetricsCollector
{
    /**
     * Timers that are also reported as Query Monitor timing markers.
     *
     * Deliberately short: these are the phases worth seeing on QM's timeline, not
     * every timer the pipeline records.
     *
     * @var array<string, string>
     */
    private const QM_TIMERS = [
        'total' => 'Statamic Translator: Total',
        'html_parse' => 'Statamic Translator: HTML parsing',
        'lookup' => 'Statamic Translator: Translation lookup',
        'provider' => 'Statamic Translator: Machine translation',
        'replace' => 'Statamic Translator: HTML replacement',
        'links' => 'Statamic Translator: Link rewriting',
    ];

    /**
     * Accumulating integer counters, keyed by metric name.
     *
     * @var array<string, int>
     */
    private array $counters = [];

    /**
     * Single-valued metadata, keyed by metric name.
     *
     * @var array<string, mixed>
     */
    private array $values = [];

    /**
     * Start markers of currently running timers, in nanoseconds.
     *
     * @var array<string, int>
     */
    private array $running = [];

    /**
     * Completed timings in milliseconds, keyed by timer name.
     *
     * @var array<string, float>
     */
    private array $elapsed = [];

    /**
     * Add one to a counter.
     *
     * @param  string  $key  Metric name.
     */
    public function increment(string $key): void
    {
        $this->add($key, 1);
    }

    /**
     * Add an amount to a counter.
     *
     * @param  string  $key  Metric name.
     * @param  int  $amount  Amount to add.
     */
    public function add(string $key, int $amount): void
    {
        $this->counters[$key] = ($this->counters[$key] ?? 0) + $amount;
    }

    /**
     * Record a single value.
     *
     * @param  string  $key  Metric name.
     * @param  mixed  $value  Value.
     */
    public function set(string $key, $value): void
    {
        $this->values[$key] = $value;
    }

    /**
     * Read a counter.
     *
     * @param  string  $key  Metric name.
     */
    public function count(string $key): int
    {
        return $this->counters[$key] ?? 0;
    }

    /**
     * Read a value.
     *
     * @param  string  $key  Metric name.
     * @param  mixed  $default_value  Returned when the value was never recorded.
     * @return mixed
     */
    public function value(string $key, $default_value = null)
    {
        return $this->values[$key] ?? $default_value;
    }

    /**
     * Start a timer.
     *
     * @param  string  $key  Timer name.
     */
    public function start(string $key): void
    {
        $this->running[$key] = hrtime(true);

        if (isset(self::QM_TIMERS[$key])) {
        }
    }

    /**
     * Stop a timer, accumulating onto any previous run of the same timer.
     *
     * @param  string  $key  Timer name.
     */
    public function stop(string $key): void
    {
        if (! isset($this->running[$key])) {
            return;
        }

        $nanoseconds = hrtime(true) - $this->running[$key];
        unset($this->running[$key]);

        $this->elapsed[$key] = ($this->elapsed[$key] ?? 0.0) + ($nanoseconds / 1e6);

        if (isset(self::QM_TIMERS[$key])) {
        }
    }

    /**
     * Milliseconds recorded for a timer, or null when the phase never ran.
     *
     * @param  string  $key  Timer name.
     */
    public function duration(string $key): ?float
    {
        return $this->elapsed[$key] ?? null;
    }

    /**
     * Every completed timing, in milliseconds.
     *
     * @return array<string, float>
     */
    public function durations(): array
    {
        return $this->elapsed;
    }

    /**
     * Every counter.
     *
     * @return array<string, int>
     */
    public function counters(): array
    {
        return $this->counters;
    }

    /**
     * Every recorded value.
     *
     * @return array<string, mixed>
     */
    public function values(): array
    {
        return $this->values;
    }

    /**
     * Discard everything recorded so far (used by long-running processes and tests).
     */
    public function reset(): void
    {
        $this->counters = [];
        $this->values = [];
        $this->running = [];
        $this->elapsed = [];
    }
}
