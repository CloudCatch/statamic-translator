<?php

declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Providers;

use CloudCatch\StatamicTranslator\Connectors\ConnectorCredentials;
use CloudCatch\StatamicTranslator\Contracts\HttpTransport;
use CloudCatch\StatamicTranslator\Contracts\Logger;
use CloudCatch\StatamicTranslator\Contracts\MachineTranslationProvider;
use CloudCatch\StatamicTranslator\Dto\TranslationBatchResult;
use CloudCatch\StatamicTranslator\Dto\TranslationRequest;
use CloudCatch\StatamicTranslator\Dto\TranslationResult;
use CloudCatch\StatamicTranslator\HTML\InlineMarkup;
use CloudCatch\StatamicTranslator\Http\Response;
use CloudCatch\StatamicTranslator\Http\TransportError;
use CloudCatch\StatamicTranslator\Support\Hooks;

/**
 * Shared plumbing for machine-translation services reached over HTTP.
 *
 * Subclasses describe *what* to send and how to read the answer; this class owns
 * batching, timeouts, error normalization, instrumentation, and the guarantee
 * that a provider never throws and never leaks a credential.
 */
abstract class HttpTranslationProvider implements MachineTranslationProvider
{
    /**
     * Request timeout in seconds for a visitor-facing translation.
     *
     * Frontend translation can be synchronous, so a provider must never be able
     * to hang a page for long.
     */
    private const DEFAULT_TIMEOUT = 3.0;

    /**
     * Request timeout in seconds when nobody is waiting on the page.
     *
     * Warmup and cron have no visitor to disappoint, so giving up early there
     * only means the work has to be redone in front of one later.
     */
    private const BACKGROUND_TIMEOUT = 15.0;

    /**
     * Status code meaning "you are going too fast".
     */
    private const STATUS_THROTTLED = 429;

    /**
     * Longest we will honour a provider's Retry-After, in seconds.
     *
     * Providers can ask for minutes. A page being rendered cannot wait that long, so
     * a longer request is declined and those segments fall to the next provider.
     */
    private const MAX_RETRY_WAIT = 1.0;

    /**
     * Collaborators every HTTP-backed provider needs.
     *
     * @param  ConnectorCredentials  $credentials  Credential store the subclass reads its API key from.
     * @param  TranslationBatcher  $batcher  Packs segments into requests within the provider's limits.
     * @param  HttpTransport  $transport  Sends the requests a page needs.
     * @param  Logger  $logger  Logger.
     * @param  ProviderCircuit  $circuit  Per-provider pause after quota or outage.
     * @param  TranslationQa  $qa  Decides whether an answer is a translation at all.
     */
    public function __construct(
        protected readonly ConnectorCredentials $credentials,
        protected readonly TranslationBatcher $batcher,
        protected readonly HttpTransport $transport,
        protected readonly Logger $logger,
        protected readonly ProviderCircuit $circuit = new ProviderCircuit,
        protected readonly TranslationQa $qa = new TranslationQa
    ) {}

    /**
     * The connector supplying this provider's credential.
     */
    abstract protected function connectorId(): string;

    /**
     * Maximum number of segments per request.
     */
    abstract protected function maxSegments(): int;

    /**
     * Maximum total text bytes per request.
     */
    abstract protected function maxBytes(): int;

    /**
     * Build the request URL and arguments for one chunk.
     *
     * @param  string[]  $texts  Ordered source strings.
     * @param  string  $source_locale  Source locale.
     * @param  string  $target_locale  Target locale.
     * @param  string  $api_key  Resolved credential.
     * @param  bool  $is_html  Whether the texts are HTML whose tags must survive.
     * @param  string  $context  Untranslated text from the page the strings came
     *                           from, for a service that can read it. Empty when
     *                           nothing is known.
     * @return array{url:string, args:array<string, mixed>}
     */
    abstract protected function buildRequest(array $texts, string $source_locale, string $target_locale, string $api_key, bool $is_html = false, string $context = ''): array;

    /**
     * Which model answered each segment, for services that say.
     *
     * Stored beside the translation so a later pass can tell a fast answer
     * from a careful one. Most services say nothing, which is the default.
     *
     * @param  array<mixed>  $body  Decoded response body.
     * @param  string[]  $ordered_ids  Segment ids in request order.
     * @return array<string, string> Segment id => model identifier.
     */
    protected function parseModels(array $body, array $ordered_ids): array
    {
        unset($body, $ordered_ids);

        return [];
    }

    /**
     * Map a decoded provider response back onto the requested segment ids.
     *
     * Implementations must be free of WordPress and HTTP concerns so response
     * handling can be unit tested directly.
     *
     * @param  array<mixed>  $body  Decoded response body.
     * @param  string[]  $ordered_ids  Segment ids in request order.
     * @param  bool  $is_html  Whether the request was sent as HTML.
     * @return array<string, string> Segment id => translated text.
     */
    abstract public function parsePayload(array $body, array $ordered_ids, bool $is_html = false): array;

    /**
     * Extract a safe error description from a decoded error response.
     *
     * @param  array<mixed>  $body  Decoded response body.
     */
    abstract protected function errorFromBody(array $body): string;

    /**
     * Why this provider should not be called, or an empty string when it should.
     *
     * Checked before any request is built, so a misconfiguration is reported
     * to the settings test instead of being sent out to fail.
     */
    protected function configurationError(): string
    {
        return '';
    }

    /**
     * {@inheritDoc}
     */
    public function isAvailable(): bool
    {
        return $this->credentials->isConnected($this->connectorId());
    }

    /**
     * {@inheritDoc}
     */
    public function getLabel(): string
    {
        return $this->credentials->label($this->connectorId());
    }

    /**
     * Translate every segment in as few requests as the provider's limits allow.
     *
     * Errors are captured on the returned result rather than thrown, and segments
     * the service left untranslated are reported as failed so a fallback provider
     * can retry only those.
     *
     * @param  TranslationRequest[]  $segments  Requests keyed by segment id (hash).
     * @param  string  $source_locale  Source locale.
     * @param  string  $target_locale  Target locale.
     */
    public function translateBatch(array $segments, string $source_locale, string $target_locale): TranslationBatchResult
    {
        if ($segments === []) {
            return new TranslationBatchResult([], [], $this->getId());
        }

        $ids = array_map('strval', array_keys($segments));

        $api_key = $this->credentials->apiKey($this->connectorId());
        if ($api_key === '') {
            return TranslationBatchResult::failure($this->getId(), $ids, 'not_configured');
        }

        if (! $this->supports($source_locale, $target_locale)) {
            return TranslationBatchResult::failure($this->getId(), $ids, 'unsupported_language_pair');
        }

        if ($this->circuit->isOpen($this->getId())) {
            return TranslationBatchResult::failure(
                $this->getId(),
                $ids,
                'circuit_open: '.$this->circuit->reason($this->getId())
            );
        }

        $misconfigured = $this->configurationError();
        if ($misconfigured !== '') {
            $this->logger->error(
                'machine translation batch failed',
                [
                    'provider' => $this->getId(),
                    'error' => $misconfigured,
                ]
            );

            return TranslationBatchResult::failure($this->getId(), $ids, $misconfigured);
        }

        $results = [];
        $failed = [];
        $rejected = [];
        $error = null;
        $start = microtime(true);

        // Whether a request is read as HTML is a property of the request, not of the
        // strings in it, so one marked-up sentence puts the whole batch in HTML mode
        // rather than costing a second round trip. Plain strings are encoded on the
        // way out and decoded on the way back, so what is stored never changes.
        $is_html = $this->carriesMarkup($segments);

        // One page, one hint: every segment in a batch came from the same render,
        // so the first that carries one speaks for the rest.
        $hint = $this->hintOf($segments);

        $chunks = $this->batcher->chunk($segments, $this->maxSegments(), $this->maxBytes());
        $timeout = $this->timeout();
        $outgoing = [];

        foreach ($chunks as $index => $chunk) {
            $texts = [];
            foreach ($chunk as $request) {
                $texts[] = $is_html && ! $request->is_html
                    ? InlineMarkup::encode($request->source)
                    : $request->source;
            }

            $prepared = $this->buildRequest($texts, $source_locale, $target_locale, $api_key, $is_html, $hint);
            $prepared['args']['timeout'] = $timeout;
            $outgoing[$index] = $prepared;
        }

        // The first chunk goes alone so a quota refusal does not also spend the
        // rest of the page. Everything after that still goes out together: page
        // length must not become one round trip per fifty strings.
        $sent = $this->dispatch($outgoing);
        $raw = $sent['raw'];
        $attempts = $sent['attempts'];

        foreach ($chunks as $index => $chunk) {
            $ordered = array_map('strval', array_keys($chunk));
            $response = $this->read($raw[$index] ?? null, $api_key);

            if ($response['error'] !== null) {
                $error = $error ?? $response['error'];
                $failed = array_merge($failed, $ordered);

                continue;
            }

            $translated = $this->parsePayload($response['body'], $ordered, $is_html);
            $models = $this->parseModels($response['body'], $ordered);

            foreach ($ordered as $id) {
                $text = $translated[$id] ?? '';
                if ($text === '') {
                    $failed[] = $id;

                    continue;
                }

                if ($is_html && ! $chunk[$id]->is_html) {
                    $text = InlineMarkup::decode($text);
                }

                // An answer that is plainly not a translation -- the source handed
                // back, or a paragraph that came back as three words -- is reported
                // as a miss so the next provider in the chain gets a turn, rather
                // than stored and served for a day.
                $verdict = $this->qa->verdict($chunk[$id]->source, $text, $source_locale, $target_locale);
                if ($verdict !== null) {
                    $failed[] = $id;
                    $rejected[$verdict] = ($rejected[$verdict] ?? 0) + 1;

                    continue;
                }

                $results[$id] = new TranslationResult($id, $text, $this->getId(), $models[$id] ?? '');
            }
        }

        $duration = (int) round((microtime(true) - $start) * 1000);
        $requests = $attempts;

        $context = [
            'provider' => $this->getId(),
            'pair' => $source_locale.'>'.$target_locale,
            'segments' => count($ids),
            'requests' => $requests,
            'duration_ms' => $duration,
            'translated' => count($results),
        ];

        if ($rejected !== []) {
            $context['rejected'] = $rejected;
        }

        if ($error === null) {
            $this->logger->debug('machine translation batch', $context);
        } else {
            $context['error'] = $error;
            $this->logger->error('machine translation batch failed', $context);
        }

        return new TranslationBatchResult(
            $results,
            array_values(array_unique($failed)),
            $this->getId(),
            $requests,
            $duration,
            $error
        );
    }

    /**
     * Send the first chunk, then the rest together, honouring one 429 retry.
     *
     * @param  array<int, array{url:string, args:array<string, mixed>}>  $outgoing  Requests as prepared.
     * @return array{raw: array<int, Response|TransportError|null>, attempts: int}
     */
    private function dispatch(array $outgoing): array
    {
        $raw = [];
        $attempts = 0;

        if ($outgoing === []) {
            return [
                'raw' => $raw,
                'attempts' => $attempts,
            ];
        }

        $first_key = array_key_first($outgoing);
        $first = [$first_key => $outgoing[$first_key]];
        $sent = $this->sendAndRetry($first);
        $raw = $sent['raw'];
        $attempts = $sent['attempts'];

        $kind = $this->kindOf($raw[$first_key] ?? null);

        // Quota, a 429 that survived its one retry, or an outage: do not spend
        // the rest of the page on a provider that just told us to stop.
        if ($kind !== '') {
            $this->circuit->trip($this->getId(), $kind);

            return [
                'raw' => $raw,
                'attempts' => $attempts,
            ];
        }

        $rest = $outgoing;
        unset($rest[$first_key]);

        if ($rest === []) {
            return [
                'raw' => $raw,
                'attempts' => $attempts,
            ];
        }

        $more = $this->sendAndRetry($rest);
        $raw += $more['raw'];
        $attempts += $more['attempts'];

        foreach ($more['raw'] as $response) {
            $rest_kind = $this->kindOf($response);

            if ($rest_kind !== '') {
                $this->circuit->trip($this->getId(), $rest_kind);
                break;
            }
        }

        return [
            'raw' => $raw,
            'attempts' => $attempts,
        ];
    }

    /**
     * One dispatch plus a single 429 retry for the chunks that asked for one.
     *
     * Quota-shaped 429s are not retried: the billing period is spent, and a
     * second call will say the same thing.
     *
     * @param  array<int, array{url:string, args:array<string, mixed>}>  $outgoing  Requests to send.
     * @return array{raw: array<int, Response|TransportError|null>, attempts: int}
     */
    private function sendAndRetry(array $outgoing): array
    {
        $raw = $this->transport->postMany($outgoing);
        $attempts = count($outgoing);
        $retry = [];

        foreach ($this->throttled($raw, $outgoing) as $index => $request) {
            if ($this->kindOf($raw[$index] ?? null) === ProviderError::QUOTA) {
                continue;
            }

            $retry[$index] = $request;
        }

        if ($retry !== []) {
            $this->wait($this->retryAfter($raw));

            foreach ($this->transport->postMany($retry) as $index => $response) {
                $raw[$index] = $response;
            }

            $attempts += count($retry);
        }

        return [
            'raw' => $raw,
            'attempts' => $attempts,
        ];
    }

    /**
     * What a transport outcome means for the circuit.
     *
     * @param  Response|TransportError|null  $response  Transport outcome.
     */
    private function kindOf($response): string
    {
        if ($response === null) {
            return ProviderError::UNAVAILABLE;
        }

        if ($response instanceof TransportError) {
            return ProviderError::UNAVAILABLE;
        }

        $code = (int) $response->status;
        $body = (string) $response->body;
        $decoded = json_decode($body, true);
        $detail = is_array($decoded) ? $this->errorFromBody($decoded) : $body;

        if ($code >= 200 && $code < 300) {
            return '';
        }

        return ProviderError::classify($code, $detail);
    }

    /**
     * Whether any segment in the batch is a sentence carrying inline markers.
     *
     * @param  TranslationRequest[]  $segments  Requests keyed by segment id.
     */
    private function carriesMarkup(array $segments): bool
    {
        foreach ($segments as $request) {
            if ($request->is_html) {
                return true;
            }
        }

        return false;
    }

    /**
     * The page hint carried by a batch, if any segment brought one.
     *
     * @param  TranslationRequest[]  $segments  Requests keyed by segment id.
     */
    private function hintOf(array $segments): string
    {
        foreach ($segments as $request) {
            if ($request->hint !== '') {
                return $request->hint;
            }
        }

        return '';
    }

    /**
     * The requests the provider refused for going too fast.
     *
     * @param  array<int, Response|TransportError|null>  $raw  Transport outcomes.
     * @param  array<int, array{url:string, args:array<string, mixed>}>  $outgoing  Requests as sent.
     * @return array<int, array{url:string, args:array<string, mixed>}> Requests worth sending again.
     */
    private function throttled(array $raw, array $outgoing): array
    {
        $retry = [];

        foreach ($outgoing as $index => $request) {
            $response = $raw[$index] ?? null;

            if ($response instanceof Response && (int) $response->status === self::STATUS_THROTTLED) {
                $retry[$index] = $request;
            }
        }

        return $retry;
    }

    /**
     * How long the provider asked us to wait, bounded by what a page can afford.
     *
     * @param  array<int, Response|TransportError|null>  $raw  Transport outcomes.
     */
    private function retryAfter(array $raw): float
    {
        $wait = 0.0;

        foreach ($raw as $response) {
            if (! $response instanceof Response || (int) $response->status !== self::STATUS_THROTTLED) {
                continue;
            }

            $wait = max($wait, $this->retryAfterSeconds((string) $response->header('retry-after')));
        }

        /**
         * Filter the longest a throttled translation request will be waited out.
         *
         * @param  float  $seconds  Maximum wait in seconds.
         * @param  string  $provider_id  Provider identifier.
         */
        $cap = (float) Hooks::filter('translator_max_retry_wait', self::MAX_RETRY_WAIT, $this->getId());

        return min(max(0.0, $wait), max(0.0, $cap));
    }

    /**
     * A Retry-After header value as seconds from now, whichever form it came in.
     *
     * RFC 7231 permits either delta-seconds ("120") or an HTTP-date ("Wed, 21 Oct
     * 2026 07:28:00 GMT"). Casting the header straight to float, as before,
     * silently reads the date form as 0 -- not a hang, but it burns the batch's
     * one 429 retry with no backoff at all, on the one response that actually
     * asked for one.
     *
     * @param  string  $header  Raw Retry-After header value.
     */
    private function retryAfterSeconds(string $header): float
    {
        $header = trim($header);

        if ($header === '') {
            return 0.0;
        }

        if (is_numeric($header)) {
            return (float) $header;
        }

        $timestamp = strtotime($header);

        return $timestamp !== false ? max(0.0, (float) ($timestamp - time())) : 0.0;
    }

    /**
     * Pause before retrying.
     *
     * @param  float  $seconds  How long to wait.
     */
    private function wait(float $seconds): void
    {
        if ($seconds <= 0.0) {
            return;
        }

        usleep((int) round($seconds * 1000000));
    }

    /**
     * Normalize one transport outcome into a decoded body or a safe error string.
     *
     * @param  Response|TransportError|null  $response  Transport outcome.
     * @param  string  $api_key  Credential to keep out of errors.
     * @return array{body:array<mixed>, error:?string}
     */
    private function read($response, string $api_key): array
    {
        if ($response === null) {
            return [
                'body' => [],
                'error' => 'no_response',
            ];
        }

        if ($response instanceof TransportError) {
            return [
                'body' => [],
                'error' => 'transport: '.$this->safe($response->message, $api_key),
            ];
        }

        $code = (int) $response->status;
        $body = (string) $response->body;

        $decoded = json_decode($body, true);
        $decoded = is_array($decoded) ? $decoded : [];

        if ($code < 200 || $code >= 300) {
            $detail = $decoded !== [] ? $this->errorFromBody($decoded) : $body;

            return [
                'body' => [],
                'error' => sprintf('http_%d: %s', $code, $this->safe($detail, $api_key)),
            ];
        }

        if ($decoded === []) {
            return [
                'body' => [],
                'error' => 'malformed_response',
            ];
        }

        return [
            'body' => $decoded,
            'error' => null,
        ];
    }

    /**
     * The request timeout appropriate to who is waiting for this page.
     */
    private function timeout(): float
    {
        $default = $this->isBackground() ? self::BACKGROUND_TIMEOUT : self::DEFAULT_TIMEOUT;

        /**
         * Filter the HTTP timeout used for translation requests.
         *
         * @param  float  $timeout  Timeout in seconds.
         * @param  string  $provider_id  Provider identifier.
         */
        $timeout = (float) Hooks::filter('translator_provider_timeout', $default, $this->getId());

        return $timeout > 0 ? $timeout : $default;
    }

    /**
     * Whether this render is a warmup rather than a page someone is reading.
     *
     * Shared with subclasses so a service that offers a slower, better model can
     * ask for it only when nobody is waiting on the answer.
     */
    protected function isBackground(): bool
    {
        // Queue workers and artisan commands are background work. A web request never is, and
        // nothing a visitor sends can claim otherwise: nobody is waiting on a worker, so it may
        // wait on the provider, but a visitor's page load may not.
        return app()->runningInConsole() && ! app()->runningUnitTests();
    }

    /**
     * Make provider text safe to log: credential removed and length bounded.
     *
     * @param  string  $text  Raw text.
     * @param  string  $api_key  Credential to strip.
     */
    private function safe(string $text, string $api_key): string
    {
        $text = ConnectorCredentials::redact($text, $api_key);
        $text = trim(preg_replace('/\s+/', ' ', $text) ?? '');

        if (strlen($text) > 200) {
            $text = substr($text, 0, 200).'…';
        }

        return $text;
    }
}
