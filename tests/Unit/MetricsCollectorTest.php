<?php

declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Tests\Unit;

use CloudCatch\StatamicTranslator\Support\MetricsCollector;
use PHPUnit\Framework\TestCase;

/**
 * @covers \CloudCatch\StatamicTranslator\Support\MetricsCollector
 */
final class MetricsCollectorTest extends TestCase
{
    private MetricsCollector $metrics;

    protected function setUp(): void
    {
        $this->metrics = new MetricsCollector;
    }

    public function test_counters_start_at_zero(): void
    {
        $this->assertSame(0, $this->metrics->count('segments.discovered'));
        $this->assertSame([], $this->metrics->counters());
    }

    public function test_increment_and_add_accumulate(): void
    {
        $this->metrics->increment('segments.discovered');
        $this->metrics->increment('segments.discovered');
        $this->metrics->add('segments.discovered', 5);

        $this->assertSame(7, $this->metrics->count('segments.discovered'));
    }

    public function test_values_are_stored_and_defaulted(): void
    {
        $this->metrics->set('provider.used', ['deepl']);

        $this->assertSame(['deepl'], $this->metrics->value('provider.used'));
        $this->assertSame('fallback', $this->metrics->value('missing.key', 'fallback'));
        $this->assertNull($this->metrics->value('missing.key'));
    }

    public function test_a_timer_that_never_ran_has_no_duration(): void
    {
        $this->assertNull($this->metrics->duration('provider'));
    }

    public function test_timer_records_elapsed_milliseconds(): void
    {
        $this->metrics->start('lookup');
        usleep(2000);
        $this->metrics->stop('lookup');

        $duration = $this->metrics->duration('lookup');

        $this->assertNotNull($duration);
        $this->assertGreaterThanOrEqual(1.0, $duration);
        $this->assertLessThan(1000.0, $duration);
    }

    public function test_restarting_a_timer_accumulates(): void
    {
        $this->metrics->start('provider');
        usleep(1000);
        $this->metrics->stop('provider');
        $first = (float) $this->metrics->duration('provider');

        $this->metrics->start('provider');
        usleep(1000);
        $this->metrics->stop('provider');

        $this->assertGreaterThan($first, (float) $this->metrics->duration('provider'));
        $this->assertCount(1, $this->metrics->durations());
    }

    public function test_stopping_a_timer_that_never_started_is_harmless(): void
    {
        $this->metrics->stop('replace');

        $this->assertNull($this->metrics->duration('replace'));
    }

    public function test_reset_clears_everything(): void
    {
        $this->metrics->increment('segments.unique');
        $this->metrics->set('request.translated', true);
        $this->metrics->start('total');
        $this->metrics->stop('total');

        $this->metrics->reset();

        $this->assertSame([], $this->metrics->counters());
        $this->assertSame([], $this->metrics->values());
        $this->assertSame([], $this->metrics->durations());
    }
}
