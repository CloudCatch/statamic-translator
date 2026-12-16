<?php

declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Providers;

use CloudCatch\StatamicTranslator\Connectors\ConnectorCredentials;
use CloudCatch\StatamicTranslator\Connectors\ConnectorRegistrar;
use CloudCatch\StatamicTranslator\Contracts\HttpTransport;
use CloudCatch\StatamicTranslator\Contracts\Logger;
use CloudCatch\StatamicTranslator\Language\LanguageConfigRepository;
use CloudCatch\StatamicTranslator\Providers\Locale\DeepLLocaleMapper;
use CloudCatch\StatamicTranslator\Support\Hooks;

/**
 * DeepL machine translation over the v2 REST API.
 *
 * Uses the WordPress HTTP API directly rather than the official SDK to keep the
 * dependency surface at zero. Free keys (suffixed ":fx") are routed to the free
 * endpoint automatically.
 */
final class DeepLTranslationProvider extends HttpTranslationProvider
{
    private const ENDPOINT_PRO = 'https://api.deepl.com/v2/translate';

    private const ENDPOINT_FREE = 'https://api-free.deepl.com/v2/translate';

    /**
     * DeepL accepts up to 50 texts per request.
     */
    private const MAX_SEGMENTS = 50;

    /**
     * Stay comfortably inside DeepL's 128 KiB request limit.
     *
     * The page hint rides along outside this budget; {@see self::MAX_CONTEXT}
     * keeps it well within the headroom left here.
     */
    private const MAX_BYTES = 122880;

    /**
     * Longest page hint sent as DeepL's `context`, in bytes.
     */
    private const MAX_CONTEXT = 2048;

    /**
     * How this provider is named in the fallback chain and on stored rows.
     */
    public const ID = 'deepl';

    /**
     * The model DeepL reaches for when the answer is wanted now.
     */
    public const MODEL_FAST = 'latency_optimized';

    /**
     * The model DeepL reaches for when the answer is wanted right.
     */
    public const MODEL_QUALITY = 'quality_optimized';

    /**
     * Adds DeepL's language mapping on top of the shared HTTP plumbing.
     *
     * @param  ConnectorCredentials  $credentials  Credential store for the DeepL connector.
     * @param  TranslationBatcher  $batcher  Packs segments into requests.
     * @param  HttpTransport  $transport  Sends the requests a page needs.
     * @param  Logger  $logger  Logger.
     * @param  DeepLLocaleMapper  $locales  Maps WordPress locales onto DeepL language codes.
     * @param  ProviderCircuit|null  $circuit  Per-provider pause after quota or outage.
     * @param  LanguageConfigRepository|null  $config  Site settings: the register each language
     *                                                 leans to, and whether a visitor may wait on
     *                                                 the better model. Null means defaults.
     * @param  DeepLGlossarySync|null  $glossary  The site's glossary as DeepL holds it. Null
     *                                            means no glossary is ever named.
     */
    public function __construct(
        ConnectorCredentials $credentials,
        TranslationBatcher $batcher,
        HttpTransport $transport,
        Logger $logger,
        private readonly DeepLLocaleMapper $locales = new DeepLLocaleMapper,
        ?ProviderCircuit $circuit = null,
        private readonly ?LanguageConfigRepository $config = null,
        private readonly ?DeepLGlossarySync $glossary = null
    ) {
        parent::__construct($credentials, $batcher, $transport, $logger, $circuit ?? new ProviderCircuit);
    }

    /**
     * {@inheritDoc}
     */
    public function getId(): string
    {
        return self::ID;
    }

    /**
     * Whether DeepL publishes both languages of the pair.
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
        return ConnectorRegistrar::DEEPL;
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
     * Build one v2 translate call, authenticating through the Authorization header.
     *
     * @param  string[]  $texts  Ordered source strings.
     * @param  string  $source_locale  Source locale.
     * @param  string  $target_locale  Target locale.
     * @param  string  $api_key  Resolved credential.
     * @param  bool  $is_html  Whether the texts are HTML whose tags must survive.
     * @param  string  $context  Untranslated text from the page the strings came from.
     * @return array{url:string, args:array<string, mixed>}
     */
    protected function buildRequest(array $texts, string $source_locale, string $target_locale, string $api_key, bool $is_html = false, string $context = ''): array
    {
        $payload = [
            'text' => array_values($texts),
            'target_lang' => $this->locales->target($target_locale),
            'preserve_formatting' => true,
            'model_type' => $this->modelType($target_locale),
        ];

        if ($is_html) {
            // DeepL moves the tags to wherever the words went, which is the whole
            // point of sending a sentence in one piece.
            $payload['tag_handling'] = 'html';
        }

        $source = $this->locales->source($source_locale);
        if ($source !== null) {
            $payload['source_lang'] = $source;

            // The site's own vocabulary, as a dictionary DeepL applies itself.
            // Needs a stated source language, which is why it sits in here.
            $glossary_id = $this->glossary === null ? '' : $this->glossary->idFor($source_locale, $target_locale);
            if ($glossary_id !== '') {
                $payload['glossary_id'] = $glossary_id;
            }
        }

        $formality = $this->formality($target_locale);
        if ($formality !== '') {
            $payload['formality'] = $formality;
        }

        // What the page is about, so "Home" on a furniture site and "Home" in a
        // navigation bar can be told apart. Not translated and not billed.
        $context = trim($context);
        if ($context !== '') {
            $payload['context'] = mb_strcut($context, 0, self::MAX_CONTEXT);
        }

        return [
            'url' => $this->endpoint($api_key),
            'args' => [
                'headers' => [
                    'Authorization' => 'DeepL-Auth-Key '.$api_key,
                    'Content-Type' => 'application/json',
                ],
                'body' => (string) json_encode($payload),
            ],
        ];
    }

    /**
     * Read DeepL's "translations" list, restoring ids from the request order.
     *
     * @param  array<mixed>  $body  Decoded response body.
     * @param  string[]  $ordered_ids  Segment ids in request order.
     * @param  bool  $is_html  Whether the request was sent as HTML. DeepL returns
     *                         what it was given, so this makes no difference here.
     * @return array<string, string> Segment id => translated text.
     */
    public function parsePayload(array $body, array $ordered_ids, bool $is_html = false): array
    {
        unset($is_html);

        $translations = $body['translations'] ?? null;
        if (! is_array($translations)) {
            return [];
        }

        $out = [];

        // DeepL returns translations in request order, which is how ids are restored.
        foreach (array_values($translations) as $index => $translation) {
            if (! isset($ordered_ids[$index])) {
                break;
            }

            $text = is_array($translation) ? ($translation['text'] ?? null) : null;
            if (! is_string($text)) {
                continue;
            }

            $out[(string) $ordered_ids[$index]] = $text;
        }

        return $out;
    }

    /**
     * Read which model DeepL used for each translation.
     *
     * DeepL only reports this when the request named a `model_type`, which every
     * request here does. Stored with the translation so a fast answer given in
     * front of a visitor can later be told from a careful one.
     *
     * @param  array<mixed>  $body  Decoded response body.
     * @param  string[]  $ordered_ids  Segment ids in request order.
     * @return array<string, string> Segment id => model type used.
     */
    protected function parseModels(array $body, array $ordered_ids): array
    {
        $translations = $body['translations'] ?? null;
        if (! is_array($translations)) {
            return [];
        }

        $out = [];

        foreach (array_values($translations) as $index => $translation) {
            if (! isset($ordered_ids[$index])) {
                break;
            }

            $model = is_array($translation) ? ($translation['model_type_used'] ?? null) : null;
            if (is_string($model) && $model !== '') {
                $out[(string) $ordered_ids[$index]] = $model;
            }
        }

        return $out;
    }

    /**
     * The register DeepL is asked to lean towards for a target language.
     *
     * Always the `prefer_` form: a hard `more` or `less` makes DeepL refuse the
     * whole request for a language without a register, and the request carries
     * fifty strings a visitor is waiting on. Preferring costs nothing where the
     * language has no register to prefer.
     *
     * @param  string  $target_locale  Target locale.
     * @return string DeepL formality value, or '' to leave the parameter out.
     */
    private function formality(string $target_locale): string
    {
        $register = $this->config === null ? '' : $this->config->formality($target_locale);

        if (! $this->locales->supportsFormality($target_locale)) {
            $register = '';
        }

        /**
         * Filter the register DeepL leans towards for a language.
         *
         * @param  string  $register  "more", "less", or "" for DeepL's default.
         * @param  string  $target_locale  Target locale.
         */
        $register = (string) Hooks::filter('translator_formality', $register, $target_locale);

        return in_array($register, LanguageConfigRepository::REGISTERS, true) ? 'prefer_'.$register : '';
    }

    /**
     * Which of DeepL's models to ask for.
     *
     * The better model is slower, and a page translated in front of a visitor
     * has three seconds. So it is asked for when nobody is waiting -- warmup,
     * cron, the command line -- and otherwise only if the site has said a
     * slower first view is a price worth paying.
     *
     * @param  string  $target_locale  Target locale.
     */
    private function modelType(string $target_locale): string
    {
        $background = $this->isBackground();
        $quality = $background || ($this->config !== null && $this->config->all()['mt_quality_first_view']);

        /**
         * Filter the DeepL model type requested.
         *
         * @param  string  $model_type  "quality_optimized" or "latency_optimized".
         * @param  bool  $background  Whether nobody is waiting on this request.
         * @param  string  $target_locale  Target locale.
         */
        $model_type = (string) Hooks::filter(
            'translator_deepl_model_type',
            $quality ? self::MODEL_QUALITY : self::MODEL_FAST,
            $background,
            $target_locale
        );

        return in_array($model_type, [self::MODEL_FAST, self::MODEL_QUALITY], true) ? $model_type : self::MODEL_FAST;
    }

    /**
     * Read the "message" field DeepL returns on a failed request.
     *
     * @param  array<mixed>  $body  Decoded response body.
     */
    protected function errorFromBody(array $body): string
    {
        $message = $body['message'] ?? '';

        return is_string($message) ? $message : '';
    }

    /**
     * The endpoint matching the credential type.
     *
     * @param  string  $api_key  Resolved credential.
     */
    private function endpoint(string $api_key): string
    {
        $endpoint = str_ends_with($api_key, ':fx') ? self::ENDPOINT_FREE : self::ENDPOINT_PRO;

        /**
         * Filter the DeepL API endpoint.
         *
         * Useful for self-hosted proxies; the credential is never passed here.
         *
         * @param  string  $endpoint  Endpoint URL.
         */
        return (string) Hooks::filter('translator_deepl_endpoint', $endpoint);
    }
}
