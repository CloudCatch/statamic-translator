<?php

declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Providers;

use CloudCatch\StatamicTranslator\Connectors\ConnectorCredentials;
use CloudCatch\StatamicTranslator\Connectors\ConnectorRegistrar;
use CloudCatch\StatamicTranslator\Contracts\HttpTransport;
use CloudCatch\StatamicTranslator\Contracts\Logger;
use CloudCatch\StatamicTranslator\Providers\Locale\GoogleLocaleMapper;
use CloudCatch\StatamicTranslator\Support\Hooks;

/**
 * Google Cloud Translation Basic (v2) machine translation.
 *
 * Basic v2 is used because its API-key authentication maps cleanly onto the
 * WordPress Connectors API. The credential travels in the X-Goog-Api-Key header
 * rather than the query string. Advanced (v3) can be added later as a separate
 * provider behind the same contract.
 */
final class GoogleCloudTranslationProvider extends HttpTranslationProvider
{
    private const ENDPOINT = 'https://translation.googleapis.com/language/translate/v2';

    /**
     * Google accepts up to 128 strings per request; stay a little under.
     */
    private const MAX_SEGMENTS = 100;

    /**
     * Conservative payload budget for a single v2 request.
     */
    private const MAX_BYTES = 20480;

    /**
     * Adds Google's language mapping on top of the shared HTTP plumbing.
     *
     * @param  ConnectorCredentials  $credentials  Credential store for the Google connector.
     * @param  TranslationBatcher  $batcher  Packs segments into requests.
     * @param  HttpTransport  $transport  Sends the requests a page needs.
     * @param  Logger  $logger  Logger.
     * @param  GoogleLocaleMapper  $locales  Maps WordPress locales onto Google language codes.
     * @param  ProviderCircuit|null  $circuit  Per-provider pause after quota or outage.
     */
    public function __construct(
        ConnectorCredentials $credentials,
        TranslationBatcher $batcher,
        HttpTransport $transport,
        Logger $logger,
        private readonly GoogleLocaleMapper $locales = new GoogleLocaleMapper,
        ?ProviderCircuit $circuit = null
    ) {
        parent::__construct($credentials, $batcher, $transport, $logger, $circuit ?? new ProviderCircuit);
    }

    /**
     * {@inheritDoc}
     */
    public function getId(): string
    {
        return 'google-translate';
    }

    /**
     * Whether Google Translate publishes both languages of the pair.
     *
     * @param  string  $source_locale  Source locale.
     * @param  string  $target_locale  Target locale.
     */
    public function supports(string $source_locale, string $target_locale): bool
    {
        return $this->locales->supports($source_locale, $target_locale);
    }

    /**
     * {@inheritDoc}
     */
    protected function connectorId(): string
    {
        return ConnectorRegistrar::GOOGLE;
    }

    /**
     * {@inheritDoc}
     */
    protected function maxSegments(): int
    {
        return self::MAX_SEGMENTS;
    }

    /**
     * {@inheritDoc}
     */
    protected function maxBytes(): int
    {
        return self::MAX_BYTES;
    }

    /**
     * Build one v2 translate call, authenticating through the X-Goog-Api-Key header.
     *
     * @param  string[]  $texts  Ordered source strings.
     * @param  string  $source_locale  Source locale.
     * @param  string  $target_locale  Target locale.
     * @param  string  $api_key  Resolved credential.
     * @param  bool  $is_html  Whether the texts are HTML whose tags must survive.
     * @param  string  $context  Page hint. The v2 API has nowhere to put it, so it is ignored.
     * @return array{url:string, args:array<string, mixed>}
     */
    protected function buildRequest(array $texts, string $source_locale, string $target_locale, string $api_key, bool $is_html = false, string $context = ''): array
    {
        unset($context);

        $payload = [
            'q' => array_values($texts),
            'target' => $this->locales->code($target_locale),
            'format' => $is_html ? 'html' : 'text',
        ];

        $source = $this->locales->code($source_locale);
        if ($source !== null) {
            $payload['source'] = $source;
        }

        /**
         * Filter the Google Cloud Translation endpoint.
         *
         * The credential is never passed here.
         *
         * @param  string  $endpoint  Endpoint URL.
         */
        $endpoint = (string) Hooks::filter('translator_google_translation_endpoint', self::ENDPOINT);

        return [
            'url' => $endpoint,
            'args' => [
                'headers' => [
                    'X-Goog-Api-Key' => $api_key,
                    'Content-Type' => 'application/json',
                ],
                'body' => (string) json_encode($payload),
            ],
        ];
    }

    /**
     * Read the "data.translations" list and undo v2's HTML escaping.
     *
     * @param  array<mixed>  $body  Decoded response body.
     * @param  string[]  $ordered_ids  Segment ids in request order.
     * @param  bool  $is_html  Whether the request was sent as HTML.
     * @return array<string, string> Segment id => translated text.
     */
    public function parsePayload(array $body, array $ordered_ids, bool $is_html = false): array
    {
        $translations = $body['data']['translations'] ?? null;
        if (! is_array($translations)) {
            return [];
        }

        $out = [];

        // Google preserves the order of the "q" array, which is how ids are restored.
        foreach (array_values($translations) as $index => $translation) {
            if (! isset($ordered_ids[$index])) {
                break;
            }

            $text = is_array($translation) ? ($translation['translatedText'] ?? null) : null;
            if (! is_string($text)) {
                continue;
            }

            // v2 HTML-escapes its output even for format=text. An HTML request is a
            // different matter: its entities are part of the markup and decoding them
            // here would leave a stray "<" for the marker parser to trip over.
            $out[(string) $ordered_ids[$index]] = $is_html
                ? $text
                : html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }

        return $out;
    }

    /**
     * Read the "error.message" field Google returns on a failed request.
     *
     * @param  array<mixed>  $body  Decoded response body.
     */
    protected function errorFromBody(array $body): string
    {
        $message = $body['error']['message'] ?? '';

        return is_string($message) ? $message : '';
    }
}
