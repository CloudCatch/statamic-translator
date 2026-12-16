<?php

declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Tests\Support;

use CloudCatch\StatamicTranslator\Contracts\MachineTranslationProvider;
use CloudCatch\StatamicTranslator\Dto\TranslationBatchResult;
use CloudCatch\StatamicTranslator\Dto\TranslationResult;

/**
 * Deterministic in-memory machine-translation provider for tests.
 *
 * Translations are the source prefixed with "[locale] ", which makes it trivial to
 * assert that content was translated. The class counts batch calls so tests can
 * prove no provider is contacted again once a translation exists.
 */
final class MockProvider implements MachineTranslationProvider
{
    /**
     * Number of translate_batch() invocations.
     */
    public int $batch_calls = 0;

    /**
     * Total number of segments requested across all calls.
     */
    public int $segments_requested = 0;

    /**
     * Source strings exactly as they arrived, in request order.
     *
     * @var string[]
     */
    public array $sources_seen = [];

    /**
     * @param  bool  $available  Whether the provider reports itself available.
     * @param  string  $id  Provider identifier.
     * @param  string[]  $unsupported  Target locales this provider claims not to support.
     * @param  bool  $fails  Whether every batch fails outright.
     * @param  int|null  $limit  Translate at most this many segments per batch (null = all).
     * @param  callable|null  $transform  Builds the translation from the source, for providers
     *                                    that misbehave in a specific way. Defaults to prefixing.
     */
    public function __construct(
        private bool $available = true,
        private string $id = 'mock',
        private array $unsupported = [],
        private bool $fails = false,
        private ?int $limit = null,
        private $transform = null
    ) {}

    /**
     * Reset counters.
     */
    public function reset(): void
    {
        $this->batch_calls = 0;
        $this->segments_requested = 0;
        $this->sources_seen = [];
    }

    /**
     * {@inheritDoc}
     */
    public function translateBatch(array $segments, string $source_locale, string $target_locale): TranslationBatchResult
    {
        $this->batch_calls++;
        $this->segments_requested += count($segments);

        foreach ($segments as $request) {
            $this->sources_seen[] = $request->source;
        }

        $ids = array_map('strval', array_keys($segments));

        if ($this->fails) {
            return TranslationBatchResult::failure($this->id, $ids, 'mock_failure', 1, 0);
        }

        $results = [];
        $failed = [];
        $remaining = $this->limit;

        foreach ($segments as $request) {
            if ($remaining !== null && $remaining <= 0) {
                $failed[] = $request->id;

                continue;
            }

            $text = $this->transform !== null
                ? (string) call_user_func($this->transform, $request->source, $target_locale)
                : sprintf('[%s] %s', $target_locale, $request->source);

            $results[$request->id] = new TranslationResult($request->id, $text, $this->id);

            if ($remaining !== null) {
                $remaining--;
            }
        }

        return new TranslationBatchResult($results, $failed, $this->id, 1, 0);
    }

    /**
     * {@inheritDoc}
     */
    public function supports(string $source_locale, string $target_locale): bool
    {
        return ! in_array($target_locale, $this->unsupported, true);
    }

    /**
     * {@inheritDoc}
     */
    public function isAvailable(): bool
    {
        return $this->available;
    }

    /**
     * {@inheritDoc}
     */
    public function getId(): string
    {
        return $this->id;
    }

    /**
     * {@inheritDoc}
     */
    public function getLabel(): string
    {
        return ucfirst($this->id);
    }
}
