<?php

declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Translation;

use CloudCatch\StatamicTranslator\Cache\TranslationCache;
use CloudCatch\StatamicTranslator\Contracts\Logger;
use CloudCatch\StatamicTranslator\Contracts\Segmenter;
use CloudCatch\StatamicTranslator\Database\SegmentRepository;
use CloudCatch\StatamicTranslator\Database\TranslationRepository;
use CloudCatch\StatamicTranslator\Dto\Segment;
use CloudCatch\StatamicTranslator\Dto\Translation;
use CloudCatch\StatamicTranslator\Dto\TranslationBatchResult;
use CloudCatch\StatamicTranslator\Dto\TranslationRequest;
use CloudCatch\StatamicTranslator\HTML\InlineMarkup;
use CloudCatch\StatamicTranslator\Language\Glossary;
use CloudCatch\StatamicTranslator\Language\LanguageConfigRepository;
use CloudCatch\StatamicTranslator\Providers\MachineTranslationProviderResolver;
use CloudCatch\StatamicTranslator\Providers\SpendGuard;
use CloudCatch\StatamicTranslator\Support\CurrencyProtector;
use CloudCatch\StatamicTranslator\Support\Hooks;
use CloudCatch\StatamicTranslator\Support\MetricsCollector;
use CloudCatch\StatamicTranslator\Support\PageHint;
use CloudCatch\StatamicTranslator\Support\SegmentDeduplicator;
use CloudCatch\StatamicTranslator\Support\TermProtector;
use CloudCatch\StatamicTranslator\Support\UsageTracker;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Translates rendered HTML, and the plain strings a caller already holds.
 *
 * Every string is looked up in the request dictionary, then the application
 * cache, then the database. Only what none of them hold is sent to a provider,
 * in as few requests as possible, and what comes back is stored so no visitor
 * pays for it again.
 */
final class TranslationService
{
    /** Hash => true for translations in flight on this request. */
    private bool $readOnly = false;

    /** Only use what memory already holds; never call a provider. */
    private bool $memoryOnly = false;

    private bool $forceImmediate = false;

    /** Strings left untranslated because of memory-only mode. */
    private int $deferred = 0;

    /** What the page being translated is about, for a provider to read. */
    private string $hint = '';

    /** Set when this response must not be stored by a page cache. */
    private bool $uncacheable = false;

    public function __construct(
        private readonly Segmenter $segmenter,
        private readonly SegmentDeduplicator $dedup,
        private readonly TranslationCache $cache,
        private readonly SegmentRepository $segments,
        private readonly TranslationRepository $translations,
        private readonly MachineTranslationProviderResolver $providers,
        private readonly LanguageConfigRepository $config,
        private readonly Logger $logger,
        private readonly MetricsCollector $metrics,
        private readonly ?SpendGuard $guard = null,
        private readonly ?UsageTracker $usage = null
    ) {}

    /**
     * Only read translation memory for the rest of this request.
     */
    public function enterReadOnly(): void
    {
        $this->readOnly = true;
    }

    public function isReadOnly(): bool
    {
        return $this->readOnly;
    }

    /**
     * Run work that may only use translations already held.
     *
     * Pages built from visitor-supplied input use this, so an unbounded set of
     * strings can never be charged to a provider.
     *
     * @template T
     *
     * @param  callable(): T  $work
     * @return T
     */
    public function fromMemory(callable $work)
    {
        $previousMode = $this->memoryOnly;
        $previousDeferred = $this->deferred;

        $this->memoryOnly = true;
        $this->deferred = 0;

        try {
            return $work();
        } finally {
            $this->memoryOnly = $previousMode;
            $this->deferred = $previousDeferred + $this->deferred;
        }
    }

    /**
     * Run work that may only use translations already stored.
     *
     * Nothing is sent to a provider, nothing is saved as a source segment and nothing is queued
     * for later, so text that is unique to one visitor or one message stays where it is.
     *
     * @template T
     *
     * @param  callable(): T  $work
     * @return T
     */
    public function fromStored(callable $work)
    {
        $previous = $this->readOnly;
        $this->readOnly = true;

        try {
            return $work();
        } finally {
            $this->readOnly = $previous;
        }
    }

    /**
     * Run work that has to wait for the provider, whatever the site's first-visit setting says.
     *
     * An editor who asks for a page to be translated is waiting for the answer on purpose.
     *
     * @template T
     *
     * @param  callable(): T  $work
     * @return T
     */
    public function immediately(callable $work)
    {
        $previous = $this->forceImmediate;

        $this->forceImmediate = true;

        try {
            return $work();
        } finally {
            $this->forceImmediate = $previous;
        }
    }

    public function deferred(): int
    {
        return $this->deferred;
    }

    /**
     * Whether something went wrong that a page cache should not remember.
     */
    public function isUncacheable(): bool
    {
        return $this->uncacheable;
    }

    public function metrics(): MetricsCollector
    {
        return $this->metrics;
    }

    /**
     * Translate a full HTML document.
     *
     * @return string Translated HTML, or the original on any failure.
     */
    public function translateHtml(string $html, string $targetLocale): string
    {
        $source = $this->config->source();

        if ($targetLocale === $source || trim($html) === '') {
            return $html;
        }

        $previousHint = $this->hint;
        $this->hint = PageHint::fromHtml($html);

        try {
            return $this->doTranslateHtml($html, $source, $targetLocale);
        } catch (Throwable $e) {
            $this->metrics->stop('total');
            $this->logger->error('translateHtml failed; serving source', ['error' => $e->getMessage()]);

            return $html;
        } finally {
            $this->hint = $previousHint;
        }
    }

    /**
     * Translate plain strings, for callers holding values rather than a document.
     *
     * Strings with no translation are absent from the result, so a caller can
     * tell "unchanged" from "not translated".
     *
     * @param  string[]  $strings
     * @return array<string, string> Source string => translation.
     */
    public function translateStrings(array $strings, string $targetLocale, bool $isHtml = false): array
    {
        $source = $this->config->source();

        if ($targetLocale === $source || $strings === []) {
            return [];
        }

        $segments = [];

        foreach ($strings as $string) {
            if (trim($string) !== '') {
                $segments[] = new Segment($string, '', Segment::TYPE_TEXT, $isHtml);
            }
        }

        if ($segments === []) {
            return [];
        }

        try {
            $unique = $this->dedup->unique($segments, $source);

            if ($unique === []) {
                return [];
            }

            $this->metrics->add('segments.discovered', count($segments));
            $this->metrics->add('segments.unique', count($unique));

            return $this->replacements($unique, $this->resolve($unique, $source, $targetLocale), $targetLocale);
        } catch (Throwable $e) {
            $this->logger->error('translateStrings failed; serving source', ['error' => $e->getMessage()]);

            return [];
        }
    }

    private function doTranslateHtml(string $html, string $source, string $target): string
    {
        $metrics = $this->metrics;
        $metrics->set('request.translated', true);
        $metrics->start('total');

        $metrics->start('html_parse');
        $segments = $this->segmenter->extract($html);
        $metrics->stop('html_parse');

        if ($segments === []) {
            $metrics->stop('total');

            return $html;
        }

        $metrics->add('segments.discovered', count($segments));

        $unique = $this->dedup->unique($segments, $source);

        if ($unique === []) {
            $metrics->stop('total');

            return $html;
        }

        $metrics->add('segments.unique', count($unique));

        $effective = $this->resolve($unique, $source, $target);
        $replace = $this->replacements($unique, $effective, $target);

        if ($replace === []) {
            $metrics->stop('total');

            return $html;
        }

        $metrics->start('replace');
        $translated = $this->segmenter->replace($html, $replace);
        $metrics->stop('replace');

        $metrics->add('segments.replaced', count($replace));
        $metrics->stop('total');

        return $translated;
    }

    /**
     * Find the effective translation for every unique segment.
     *
     * Request dictionary, then one bulk cache read, then one bulk database
     * read, then at most one provider request for whatever is still missing.
     *
     * @param  array<string, array{hash:string, source:string, normalized:string, context:string, is_html:bool}>  $unique
     * @return array<string, string> Hash => effective translation.
     */
    private function resolve(array $unique, string $source, string $target): array
    {
        $metrics = $this->metrics;
        $hashes = array_keys($unique);

        $metrics->start('lookup');

        $cached = $this->cache->getMany($target, $hashes);
        $effective = $cached['hits'];
        $needsDb = $cached['unknown'];
        $missing = $cached['misses'];

        $metrics->add('cache.request_hits', $cached['request_hits']);
        $metrics->add('cache.object_hits', $cached['object_hits']);

        if ($needsDb !== []) {
            $metrics->increment('db.lookups');

            $dbMap = $this->translations->getEffectiveMap($target, $needsDb);
            $found = [];

            foreach ($needsDb as $hash) {
                $row = $dbMap[$hash] ?? null;
                $value = $row === null ? null : $this->applyable($row, $unique[$hash]);

                if ($value !== null && $value !== '') {
                    $effective[$hash] = $value;
                    $found[$hash] = $value;
                } else {
                    $missing[] = $hash;
                }
            }

            $metrics->add('db.hits', count($found));
            $this->cache->putMany($target, $found);
        }

        $metrics->stop('lookup');

        $missing = array_values(array_unique($missing));
        $metrics->add('segments.missing', count($missing));

        if ($missing === []) {
            return $effective;
        }

        if ($this->readOnly) {
            $metrics->add('segments.deferred', count($missing));
        } elseif ($this->memoryOnly) {
            $this->deferred += count($missing);
            $metrics->add('segments.deferred', count($missing));
            $this->cache->putMisses($target, $missing);
        } elseif ($this->forceImmediate || $this->config->all()['immediate']) {
            $this->translateMissing($missing, $unique, $source, $target, $effective);
        } else {
            $this->cache->putMisses($target, $missing);
        }

        return $effective;
    }

    /**
     * Pick the stored value that can actually be applied to this source.
     *
     * A marked-up sentence is only usable when the translation kept its
     * markers in a shape the renderer can align.
     *
     * @param  array{source:string}  $info
     */
    private function applyable(Translation $row, array $info): ?string
    {
        $source = $info['source'];

        if (! str_contains($source, InlineMarkup::ATTRIBUTE)) {
            return $row->effective();
        }

        if ($row->isManual() && InlineMarkup::align($source, (string) $row->manual_translation) !== null) {
            return $row->manual_translation;
        }

        if ($row->automatic_translation !== null && InlineMarkup::align($source, $row->automatic_translation) !== null) {
            return $row->automatic_translation;
        }

        // Nothing aligns. Hand back a stored string anyway: the renderer leaves the source in place
        // and counts the mismatch, rather than sending the segment back to the provider on every request.
        return $row->automatic_translation ?? $row->manual_translation;
    }

    /**
     * Map each source string to the translation that should replace it.
     *
     * @param  array<string, array{hash:string, source:string, normalized:string, context:string, is_html:bool}>  $unique
     * @param  array<string, string>  $effective
     * @return array<string, string>
     */
    private function replacements(array $unique, array $effective, string $target): array
    {
        $replace = [];

        foreach ($unique as $hash => $info) {
            if (! isset($effective[$hash])) {
                continue;
            }

            $replace[$info['source']] = (string) Hooks::filter(
                'translator_translation',
                $effective[$hash],
                $info['source'],
                $target
            );
        }

        return $replace;
    }

    /**
     * Translate missing segments with the resolved provider and store the results.
     *
     * @param  string[]  $missing
     * @param  array<string, array{hash:string, source:string, normalized:string, context:string, is_html:bool}>  $unique
     * @param  array<string, string>  $effective  Filled in by reference.
     */
    private function translateMissing(array $missing, array $unique, string $source, string $target, array &$effective): void
    {
        if ($this->readOnly) {
            return;
        }

        $protector = $this->termProtector($target);
        $money = [];
        $requests = $this->requestsFor($missing, $unique, $protector, $money);

        if ($requests === []) {
            return;
        }

        // A staging copy or an exhausted month serves source text without marking the
        // page uncacheable: that would switch page caching off for the rest of the month.
        $withheld = $this->guard?->reason();

        if ($withheld !== null) {
            $this->metrics->set('provider.reason', $withheld);

            return;
        }

        $lock = $this->claimTranslation($target, array_keys($requests));

        if ($lock === null) {
            // Another request holds the lock for exactly this set of segments, usually a second
            // visitor on a brand-new page. Waiting would put this page load at the mercy of a
            // stranger's round trip, so serve source text and let the other request fill memory.
            $this->metrics->set('provider.reason', 'translation_in_progress');
            $this->preventCaching();

            return;
        }

        try {
            $metrics = $this->metrics;
            $provider = $this->providers->resolve($source, $target);

            $metrics->set('provider.selected', $this->providers->selected());

            if (! $provider->isAvailable()) {
                $metrics->set('provider.reason', 'no_provider_available');

                return;
            }

            $metrics->add('provider.segments_sent', count($requests));
            $metrics->start('provider');
            $batch = $provider->translateBatch($requests, $source, $target);
            $metrics->stop('provider');

            $metrics->add('provider.requests', $batch->request_count);
            $metrics->set('provider.used', $this->providersIn($batch));

            $this->reportUsage($requests, $batch);

            if ($batch->error !== null) {
                $metrics->set('provider.reason', 'provider_error');

                // A request that never left the machine, every circuit already open, is
                // source-by-policy for the rest of the pause. Marking it uncacheable would
                // disable page caching for the whole site until the pause lifts.
                if ($batch->request_count > 0) {
                    $this->preventCaching();
                }
            }

            $metrics->start('persist');

            $identities = [];

            foreach (array_keys($requests) as $hash) {
                $identities[$hash] = [
                    'source' => $unique[$hash]['source'],
                    'normalized' => $unique[$hash]['normalized'],
                    'context' => $unique[$hash]['context'],
                ];
            }

            $segmentIds = $this->segments->upsertMany($source, $identities);

            if ($segmentIds === []) {
                $metrics->stop('persist');

                return;
            }

            $translated = [];
            $failed = [];

            foreach (array_keys($requests) as $hash) {
                $segmentId = $segmentIds[$hash] ?? 0;

                if ($segmentId === 0) {
                    continue;
                }

                $result = $batch->get($hash);

                // A provider that dropped a price token would publish a page with the price missing,
                // which is worse than leaving that segment untranslated.
                if ($result !== null && ! $money[$hash]->survived($result->text)) {
                    $this->logger->info('Translation dropped a protected amount; keeping the source text.', [
                        'locale' => $target,
                        'segment' => $hash,
                    ]);
                    $result = null;
                }

                if ($result !== null && $result->text !== '') {
                    $translated[$segmentId] = [
                        'text' => $protector->restore($money[$hash]->restore($result->text)),
                        'provider' => $result->provider !== '' ? $result->provider : $batch->provider_id,
                        'model' => $result->model,
                        'source_hash' => $hash,
                    ];
                } else {
                    $failed[$segmentId] = $hash;
                }
            }

            if ($translated !== []) {
                $this->translations->saveAutomaticMany($target, $translated);

                // Re-read so a manual or locked value that appeared meanwhile wins over fresh output.
                $metrics->increment('db.lookups');
                $stored = $this->translations->getEffectiveMap($target, array_column($translated, 'source_hash'));
                $resolved = [];

                foreach ($translated as $row) {
                    $hash = $row['source_hash'];
                    $storedRow = $stored[$hash] ?? null;
                    $value = $storedRow === null
                        ? $row['text']
                        : ($this->applyable($storedRow, $unique[$hash]) ?? $row['text']);

                    $effective[$hash] = $value;
                    $resolved[$hash] = $value;
                }

                $this->cache->putMany($target, $resolved);

                if (function_exists('event')) {
                    event('translator.translations.stored', [$target, array_keys($resolved)]);
                }
            }

            if ($failed !== [] && $batch->request_count > 0) {
                $this->translations->markFailedMany($target, $failed);
                $this->cache->putMisses($target, array_values($failed));
                $this->preventCaching();
            }

            $metrics->stop('persist');
        } finally {
            $this->releaseTranslation($lock);
        }
    }

    private function termProtector(string $target): TermProtector
    {
        $config = $this->config->all();

        return new TermProtector((array) Hooks::filter(
            'translator_protected_terms',
            array_merge((array) $config['protected_terms'], Glossary::keptFor((array) $config['glossary'], $target)),
            $target
        ));
    }

    /**
     * Build the provider requests, shielding terms and amounts the provider must not touch.
     *
     * @param  string[]  $hashes
     * @param  array<string, array{hash:string, source:string, normalized:string, context:string, is_html:bool}>  $unique
     * @param  array<string, CurrencyProtector>  $money  Filled in by reference, keyed by hash.
     * @return array<string, TranslationRequest>
     */
    private function requestsFor(array $hashes, array $unique, TermProtector $protector, array &$money): array
    {
        $requests = [];

        foreach ($hashes as $hash) {
            if (! isset($unique[$hash])) {
                continue;
            }

            $info = $unique[$hash];
            $money[$hash] = new CurrencyProtector;
            $requests[$hash] = new TranslationRequest(
                $hash,
                $money[$hash]->protect($protector->protect($info['source'])),
                $info['context'],
                $info['is_html'],
                $this->hint
            );
        }

        return $requests;
    }

    /**
     * Take a short lock on this exact set of segments.
     *
     * @param  string[]  $hashes
     * @return string|null The lock key, or null when another request holds it.
     */
    private function claimTranslation(string $target, array $hashes): ?string
    {
        sort($hashes);

        $key = 'translator:lock:'.md5($target.'|'.implode(',', $hashes));
        $ttl = (int) Hooks::filter('translator_translation_lock_ttl', 30);

        // A dead lock has to expire in seconds, or every waiter stalls behind it.
        return Cache::add($key, 1, $ttl) ? $key : null;
    }

    private function releaseTranslation(string $key): void
    {
        Cache::forget($key);
    }

    private function preventCaching(): void
    {
        if (! Hooks::filter('translator_prevent_caching_on_failure', true)) {
            return;
        }

        $this->metrics->set('request.uncacheable', true);
        $this->uncacheable = true;
    }

    /**
     * @param  array<string, TranslationRequest>  $requests
     */
    private function reportUsage(array $requests, TranslationBatchResult $batch): void
    {
        if ($this->usage === null) {
            return;
        }

        $usage = [];

        foreach ($requests as $hash => $request) {
            $result = $batch->get($hash);

            if ($result === null || $result->text === '') {
                continue;
            }

            $provider = $result->provider !== '' ? $result->provider : $batch->provider_id;

            if ($provider === '') {
                continue;
            }

            $usage[$provider]['segments'] = ($usage[$provider]['segments'] ?? 0) + 1;
            $usage[$provider]['characters'] = ($usage[$provider]['characters'] ?? 0) + mb_strlen($request->source);
        }

        foreach ($usage as $provider => $totals) {
            $this->usage->record([
                'provider' => (string) $provider,
                'segments' => $totals['segments'],
                'characters' => $totals['characters'],
                'requests' => $provider === $batch->provider_id ? $batch->request_count : 1,
            ]);
        }
    }

    /**
     * @return string[]
     */
    private function providersIn(TranslationBatchResult $batch): array
    {
        $used = [];

        foreach ($batch->results as $result) {
            $id = $result->provider !== '' ? $result->provider : $batch->provider_id;

            if ($id !== '' && ! in_array($id, $used, true)) {
                $used[] = $id;
            }
        }

        return $used;
    }
}
