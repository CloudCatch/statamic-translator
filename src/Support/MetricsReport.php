<?php

declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Support;

/**
 * Reads a request's metrics and answers the questions a developer actually asks.
 *
 * Was this request cold, warm or hot? Did every string come from local memory?
 * Did anything look wrong? All of it is derived from numbers the pipeline already
 * recorded, so building a report costs nothing but arithmetic.
 */
final class MetricsReport
{
    public const STATE_COLD = 'COLD';

    public const STATE_WARM = 'WARM';

    public const STATE_HOT = 'HOT';

    /**
     * Reads from the request's metrics store.
     *
     * @param  MetricsCollector  $metrics  Collected metrics.
     */
    public function __construct(private readonly MetricsCollector $metrics) {}

    /**
     * The metrics this report describes.
     */
    public function metrics(): MetricsCollector
    {
        return $this->metrics;
    }

    /**
     * Whether a translation pass actually ran on this request.
     */
    public function translated(): bool
    {
        return (bool) $this->metrics->value('request.translated', false);
    }

    /**
     * How this request was served.
     *
     * COLD means an external provider was called, WARM means everything came from
     * local storage but the database was consulted, HOT means the caches answered
     * everything without touching the database.
     */
    public function state(): string
    {
        if ($this->metrics->count('provider.requests') > 0) {
            return self::STATE_COLD;
        }

        return $this->metrics->count('db.lookups') > 0 ? self::STATE_WARM : self::STATE_HOT;
    }

    /**
     * Segments resolved from local translation memory (request, object cache, database).
     */
    public function resolved(): int
    {
        return $this->metrics->count('cache.request_hits')
            + $this->metrics->count('cache.object_hits')
            + $this->metrics->count('db.hits');
    }

    /**
     * Segments that had no local translation when the page was rendered.
     */
    public function missing(): int
    {
        return $this->metrics->count('segments.missing');
    }

    /**
     * Repeated strings the deduplicator collapsed before any lookup happened.
     */
    public function duplicates(): int
    {
        return max(0, $this->metrics->count('segments.discovered') - $this->metrics->count('segments.unique'));
    }

    /**
     * Segments that had no row of their own but were filled from a skeleton
     * memory already held: `"Shoes" has been added to your cart.` composed from
     * `"%1$s" has been added to your cart.` and a known `Shoes`.
     *
     * They are counted in {@see missing()}, since that is what they were when
     * the lookup ran, yet nothing about them left the machine.
     */
    public function filledLocally(): int
    {
        return $this->metrics->count('segments.skeleton_local');
    }

    /**
     * Segments that local memory, skeletons included, could not answer.
     */
    public function unanswered(): int
    {
        return max(0, $this->missing() - $this->filledLocally());
    }

    /**
     * Percentage of looked-up segments that local translation memory could answer.
     *
     * Null when nothing was looked up, which is not the same as a 0% hit rate.
     */
    public function hitRate(): ?float
    {
        $total = $this->resolved() + $this->missing();

        if ($total === 0) {
            return null;
        }

        return (($total - $this->unanswered()) / $total) * 100;
    }

    /**
     * Providers that returned translations on this request, in the order they ran.
     *
     * More than one means the fallback chain kicked in.
     *
     * @return string[]
     */
    public function providersUsed(): array
    {
        $used = $this->metrics->value('provider.used', []);

        return is_array($used) ? array_values(array_map('strval', $used)) : [];
    }

    /**
     * Whether this was a textbook warm request: local memory only, and quick.
     *
     * The object-cache advisory is about the site's infrastructure rather than this
     * request, so it does not by itself make a request unhealthy.
     */
    public function healthy(): bool
    {
        if (! $this->translated()) {
            return false;
        }

        return array_diff_key($this->warningList(), ['object_cache' => true]) === [];
    }

    /**
     * The thresholds the warnings are judged against.
     *
     * @return array{warm_ms: float, db_lookups: int, provider_requests: int, hit_rate: float}
     */
    public function thresholds(): array
    {
        $defaults = [
            'warm_ms' => 25.0,
            'db_lookups' => 1,
            'provider_requests' => 1,
            'hit_rate' => 100.0,
        ];

        /**
         * Filter the thresholds that trigger Statamic Translator performance warnings.
         *
         * @param  array{warm_ms: float, db_lookups: int, provider_requests: int, hit_rate: float}  $thresholds  Thresholds.
         */
        $thresholds = (array) Hooks::filter('translator_metrics_thresholds', $defaults);

        return [
            'warm_ms' => (float) ($thresholds['warm_ms'] ?? $defaults['warm_ms']),
            'db_lookups' => (int) ($thresholds['db_lookups'] ?? $defaults['db_lookups']),
            'provider_requests' => (int) ($thresholds['provider_requests'] ?? $defaults['provider_requests']),
            'hit_rate' => (float) ($thresholds['hit_rate'] ?? $defaults['hit_rate']),
        ];
    }

    /**
     * Things worth looking at on this request.
     *
     * @return string[] Human-readable warnings, empty when everything looks right.
     */
    public function warnings(): array
    {
        return array_values($this->warningList());
    }

    /**
     * Warnings keyed by a stable code.
     *
     * @return array<string, string>
     */
    private function warningList(): array
    {
        if (! $this->translated()) {
            return [];
        }

        $limits = $this->thresholds();
        $warnings = [];
        $total = $this->metrics->duration('total');
        $requests = $this->metrics->count('provider.requests');
        $lookups = $this->metrics->count('db.lookups');
        $hit_rate = $this->hitRate();

        if ($this->state() !== self::STATE_COLD && $total !== null && $total > $limits['warm_ms']) {
            $warnings['slow'] = sprintf(
                /* translators: 1: measured milliseconds, 2: threshold in milliseconds. */
                Text::t('Statamic Translator processing took %1$s ms on a request that needed no external translation (threshold: %2$s ms).'),
                number_format($total, 1),
                number_format($limits['warm_ms'], 1)
            );
        }

        if ($requests > 0) {
            $warnings['provider_used'] = Text::t('External translation was required for this page.');
        }

        if ($requests > $limits['provider_requests']) {
            $warnings['provider_requests'] = sprintf(
                /* translators: %d: number of provider requests. */
                Text::t('%d translation API requests were made for this page. Missing translations should normally be batched into as few requests as possible.'),
                $requests
            );
        }

        // Without a persistent object cache every lookup is a database lookup
        // -- the page's, its structured data's, its interpolations' -- and the
        // object-cache advisory below already names the one thing to fix.
        $persistent = $this->metrics->value('cache.persistent', true) !== false;

        if ($requests === 0 && $persistent && $lookups > $limits['db_lookups']) {
            $warnings['db_lookups'] = sprintf(
                /* translators: %d: number of database lookups. */
                Text::t('%d translation database lookups were required; a warm request should need at most one.'),
                $lookups
            );
        }

        if ($hit_rate !== null && $hit_rate < $limits['hit_rate']) {
            $warnings['hit_rate'] = sprintf(
                /* translators: %s: hit rate percentage. */
                Text::t('Translation memory hit rate is %s%%; some strings had to be translated remotely.'),
                number_format($hit_rate, 1)
            );
        }

        if ($this->metrics->value('cache.persistent', true) === false) {
            $warnings['object_cache'] = Text::t('A persistent object cache does not appear to be available, so translations are re-read from the database on every request.');
        }

        $callbacks = $this->metrics->count('html.callbacks');
        if ($callbacks > 1) {
            $warnings['callbacks'] = sprintf(
                /* translators: %d: number of output buffer callbacks. */
                Text::t('The output buffer callback ran %d times for this request; it should normally run once.'),
                $callbacks
            );
        }

        return $warnings;
    }

    /**
     * Flat representation for the debug log.
     *
     * @return array<string, int|float|string|null>
     */
    public function toContext(): array
    {
        $hit_rate = $this->hitRate();

        return [
            'state' => $this->state(),
            'segments' => $this->metrics->count('segments.discovered'),
            'unique' => $this->metrics->count('segments.unique'),
            'excluded' => $this->metrics->count('segments.excluded'),
            'replaced' => $this->metrics->count('segments.replaced'),
            'request_cache_hits' => $this->metrics->count('cache.request_hits'),
            'object_cache_hits' => $this->metrics->count('cache.object_hits'),
            'db_lookups' => $this->metrics->count('db.lookups'),
            'db_hits' => $this->metrics->count('db.hits'),
            'missing' => $this->missing(),
            'skeleton_hits' => $this->metrics->count('segments.skeleton_hits'),
            'skeleton_sent' => $this->metrics->count('segments.skeleton_sent'),
            'gettext_sent' => $this->metrics->count('segments.gettext_sent'),
            'deferred' => $this->metrics->count('segments.deferred'),
            'hit_rate' => $hit_rate === null ? null : round($hit_rate, 1),
            'provider' => implode(',', $this->providersUsed()),
            'provider_requests' => $this->metrics->count('provider.requests'),
            'provider_ms' => $this->rounded('provider'),
            'lookup_ms' => $this->rounded('lookup'),
            'parse_ms' => $this->rounded('html_parse'),
            'replace_ms' => $this->rounded('replace'),
            'persist_ms' => $this->rounded('persist'),
            'total_ms' => $this->rounded('total'),
        ];
    }

    /**
     * A timing rounded for logging, or null when the phase did not run.
     *
     * @param  string  $timer  Timer name.
     */
    private function rounded(string $timer): ?float
    {
        $duration = $this->metrics->duration($timer);

        return $duration === null ? null : round($duration, 2);
    }
}
