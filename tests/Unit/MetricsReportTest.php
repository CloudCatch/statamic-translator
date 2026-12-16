<?php

declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Tests\Unit;

use CloudCatch\StatamicTranslator\Support\MetricsCollector;
use CloudCatch\StatamicTranslator\Support\MetricsReport;
use PHPUnit\Framework\TestCase;

/**
 * @covers \CloudCatch\StatamicTranslator\Support\MetricsReport
 */
final class MetricsReportTest extends TestCase
{
    private MetricsCollector $metrics;

    private MetricsReport $report;

    protected function setUp(): void
    {
        $this->metrics = new MetricsCollector;
        $this->report = new MetricsReport($this->metrics);

        $this->metrics->set('request.translated', true);
    }

    /**
     * Record a completed translation pass.
     *
     * @param  array<string, int>  $counters  Counter values.
     */
    private function record(array $counters): void
    {
        foreach ($counters as $key => $value) {
            $this->metrics->add($key, $value);
        }
    }

    public function test_a_provider_call_makes_the_request_cold(): void
    {
        $this->record(
            [
                'provider.requests' => 1,
                'db.lookups' => 1,
            ]
        );

        $this->assertSame(MetricsReport::STATE_COLD, $this->report->state());
    }

    public function test_a_database_lookup_without_provider_calls_is_warm(): void
    {
        $this->record(['db.lookups' => 1]);

        $this->assertSame(MetricsReport::STATE_WARM, $this->report->state());
    }

    public function test_cache_only_resolution_is_hot(): void
    {
        $this->record(['cache.object_hits' => 40]);

        $this->assertSame(MetricsReport::STATE_HOT, $this->report->state());
    }

    public function test_hit_rate_counts_every_local_source(): void
    {
        $this->record(
            [
                'cache.request_hits' => 8,
                'cache.object_hits' => 73,
                'db.hits' => 22,
                'segments.missing' => 0,
            ]
        );

        $this->assertSame(103, $this->report->resolved());
        $this->assertSame(100.0, $this->report->hitRate());
    }

    public function test_hit_rate_drops_when_segments_are_missing(): void
    {
        $this->record(
            [
                'cache.object_hits' => 75,
                'segments.missing' => 25,
            ]
        );

        $this->assertSame(75.0, $this->report->hitRate());
    }

    public function test_a_sentence_filled_from_a_held_skeleton_is_a_hit(): void
    {
        $this->record(
            [
                'db.hits' => 96,
                'segments.missing' => 4,
                'segments.skeleton_hits' => 4,
                'segments.skeleton_local' => 4,
            ]
        );

        $this->assertSame(4, $this->report->missing(), 'The four still had no row of their own.');
        $this->assertSame(0, $this->report->unanswered());
        $this->assertSame(100.0, $this->report->hitRate());
        $this->assertStringNotContainsString('hit rate', implode("\n", $this->report->warnings()));
    }

    public function test_a_skeleton_the_provider_had_to_supply_is_still_a_miss(): void
    {
        $this->record(
            [
                'db.hits' => 75,
                'segments.missing' => 25,
                'segments.skeleton_hits' => 25,
                'segments.skeleton_sent' => 1,
            ]
        );

        $this->assertSame(25, $this->report->unanswered());
        $this->assertSame(75.0, $this->report->hitRate());
    }

    public function test_hit_rate_is_unknown_when_nothing_was_looked_up(): void
    {
        $this->assertNull($this->report->hitRate());
    }

    public function test_duplicates_are_the_difference_between_discovered_and_unique(): void
    {
        $this->record(
            [
                'segments.discovered' => 147,
                'segments.unique' => 103,
            ]
        );

        $this->assertSame(44, $this->report->duplicates());
    }

    public function test_a_clean_warm_request_is_healthy_and_warning_free(): void
    {
        $this->record(
            [
                'cache.object_hits' => 100,
                'db.lookups' => 1,
            ]
        );
        $this->metrics->start('total');
        $this->metrics->stop('total');

        $this->assertSame([], $this->report->warnings());
        $this->assertTrue($this->report->healthy());
    }

    public function test_external_translation_is_reported(): void
    {
        $this->record(['provider.requests' => 1]);

        $this->assertStringContainsString('External translation', implode("\n", $this->report->warnings()));
        $this->assertFalse($this->report->healthy());
    }

    public function test_unbatched_provider_requests_are_reported(): void
    {
        $this->record(['provider.requests' => 12]);

        $this->assertStringContainsString('12 translation API requests', implode("\n", $this->report->warnings()));
    }

    public function test_repeated_database_lookups_are_reported_on_warm_requests(): void
    {
        $this->record(
            [
                'db.lookups' => 3,
                'db.hits' => 10,
            ]
        );

        $this->assertStringContainsString('3 translation database lookups', implode("\n", $this->report->warnings()));
    }

    public function test_the_second_lookup_of_a_cold_request_is_not_reported(): void
    {
        $this->record(
            [
                'provider.requests' => 1,
                'db.lookups' => 2,
            ]
        );

        $this->assertStringNotContainsString('database lookups', implode("\n", $this->report->warnings()));
    }

    public function test_a_slow_warm_request_is_reported(): void
    {
        $this->record(
            [
                'cache.object_hits' => 10,
                'db.lookups' => 1,
            ]
        );
        $this->metrics->start('total');
        usleep(30000);
        $this->metrics->stop('total');

        $this->assertStringContainsString('Statamic Translator processing took', implode("\n", $this->report->warnings()));
    }

    public function test_a_missing_persistent_object_cache_is_reported(): void
    {
        $this->metrics->set('cache.persistent', false);

        $this->assertStringContainsString('persistent object cache', implode("\n", $this->report->warnings()));
    }

    public function test_the_object_cache_advisory_alone_still_counts_as_healthy(): void
    {
        $this->record(
            [
                'cache.object_hits' => 10,
                'db.lookups' => 1,
            ]
        );
        $this->metrics->set('cache.persistent', false);

        $this->assertCount(1, $this->report->warnings());
        $this->assertTrue($this->report->healthy(), 'Site infrastructure is not this request\'s fault.');
    }

    public function test_repeated_lookups_are_not_held_against_a_site_with_no_object_cache(): void
    {
        $this->record(
            [
                'db.hits' => 10,
                'db.lookups' => 3,
            ]
        );
        $this->metrics->set('cache.persistent', false);

        $joined = implode("\n", $this->report->warnings());

        $this->assertStringNotContainsString('database lookups were required', $joined);
        $this->assertStringContainsString('persistent object cache', $joined);
    }

    public function test_repeated_output_buffer_callbacks_are_reported(): void
    {
        $this->record(['html.callbacks' => 2]);

        $this->assertStringContainsString('output buffer callback ran 2 times', implode("\n", $this->report->warnings()));
    }

    public function test_untranslated_requests_produce_no_warnings(): void
    {
        $metrics = new MetricsCollector;
        $metrics->add('html.callbacks', 5);

        $report = new MetricsReport($metrics);

        $this->assertFalse($report->translated());
        $this->assertSame([], $report->warnings());
    }

    public function test_provider_ids_describe_a_fallback(): void
    {
        $this->metrics->set('provider.used', ['deepl', 'google']);
        $this->record(['provider.requests' => 2]);

        $this->assertSame(['deepl', 'google'], $this->report->providersUsed());
        $this->assertSame(2, $this->report->metrics()->count('provider.requests'));
    }

    public function test_log_context_reports_state_and_unrun_phases(): void
    {
        $this->record(
            [
                'segments.discovered' => 12,
                'segments.unique' => 10,
                'cache.object_hits' => 10,
            ]
        );

        $context = $this->report->toContext();

        $this->assertSame(MetricsReport::STATE_HOT, $context['state']);
        $this->assertSame(12, $context['segments']);
        $this->assertSame(0, $context['skeleton_hits']);
        $this->assertSame(0, $context['skeleton_sent']);
        $this->assertSame(0, $context['deferred']);
        $this->assertSame(100.0, $context['hit_rate']);
        $this->assertNull($context['provider_ms']);
        $this->assertSame('', $context['provider']);
    }
}
