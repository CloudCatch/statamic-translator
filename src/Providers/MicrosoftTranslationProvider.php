<?php

declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Providers;

use CloudCatch\StatamicTranslator\Connectors\ConnectorCredentials;
use CloudCatch\StatamicTranslator\Connectors\ConnectorRegistrar;
use CloudCatch\StatamicTranslator\Contracts\HttpTransport;
use CloudCatch\StatamicTranslator\Contracts\Logger;
use CloudCatch\StatamicTranslator\Language\Glossary;
use CloudCatch\StatamicTranslator\Language\LanguageConfigRepository;
use CloudCatch\StatamicTranslator\Providers\Locale\MicrosoftLocaleMapper;
use CloudCatch\StatamicTranslator\Support\Environment;
use CloudCatch\StatamicTranslator\Support\Hooks;

/**
 * Microsoft Translator (Azure AI Translator, Text API v3) machine translation.
 *
 * The third engine, and the one with the widest reach: well over a hundred
 * languages where DeepL has a third of that. In automatic mode it sits last in
 * the chain, so it mostly answers for the pairs the others cannot.
 *
 * The site's glossary travels inline as Microsoft's dynamic dictionary, see
 * {@see MicrosoftDynamicDictionary}; there is no glossary resource to keep.
 *
 * Authentication is a plain subscription key in a header. A Translator
 * resource created as "global" needs nothing else; one created in a region,
 * or as a multi-service Azure AI resource, must also name that region, which
 * is a setting of ours rather than part of the key.
 */
final class MicrosoftTranslationProvider extends HttpTranslationProvider
{
    public const ID = 'microsoft-translator';

    /**
     * Constant and environment variable that fix the region outside the database.
     */
    public const REGION_CONSTANT = 'STATAMIC_TRANSLATOR_MICROSOFT_TRANSLATION_REGION';

    /**
     * Constant and environment variable that name the Azure cloud: `public` or `government`.
     */
    public const CLOUD_CONSTANT = 'STATAMIC_TRANSLATOR_MICROSOFT_TRANSLATION_CLOUD';

    public const CLOUD_PUBLIC = 'public';

    public const CLOUD_GOVERNMENT = 'government';

    private const ENDPOINT = 'https://api.cognitive.microsofttranslator.com/translate';

    /**
     * Azure Government's text translation endpoint. It answers only for
     * resources created in the Azure Government portal, and always needs the
     * region header (usgovvirginia or usgovarizona).
     */
    private const GOVERNMENT_ENDPOINT = 'https://api.cognitive.microsofttranslator.us/translate';

    /**
     * Microsoft accepts up to 1000 strings per request; a page never needs that.
     */
    private const MAX_SEGMENTS = 100;

    /**
     * Microsoft caps a request at 50,000 characters; stay well under in bytes.
     */
    private const MAX_BYTES = 30000;

    /**
     * Adds Microsoft's language mapping and region header on top of the shared plumbing.
     *
     * @param  ConnectorCredentials  $credentials  Credential store for the Microsoft connector.
     * @param  TranslationBatcher  $batcher  Packs segments into requests.
     * @param  HttpTransport  $transport  Sends the requests a page needs.
     * @param  Logger  $logger  Logger.
     * @param  MicrosoftLocaleMapper  $locales  Maps WordPress locales onto Microsoft codes.
     * @param  ProviderCircuit|null  $circuit  Per-provider pause after quota or outage.
     * @param  LanguageConfigRepository|null  $config  Where the resource's region and the glossary are kept.
     */
    public function __construct(
        ConnectorCredentials $credentials,
        TranslationBatcher $batcher,
        HttpTransport $transport,
        Logger $logger,
        private readonly MicrosoftLocaleMapper $locales = new MicrosoftLocaleMapper,
        ?ProviderCircuit $circuit = null,
        private readonly ?LanguageConfigRepository $config = null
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
     * Whether Microsoft publishes both languages of the pair.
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
        return ConnectorRegistrar::MICROSOFT;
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
     * The Azure region the resource was created in, or '' for a global one.
     *
     * Same precedence as a key: environment, then constant, then the setting.
     */
    public function region(): string
    {
        $region = Environment::get(self::REGION_CONSTANT);

        if ($region === '') {
            $region = Environment::constant(self::REGION_CONSTANT);
        }

        if ($region === '' && $this->config !== null) {
            $region = (string) ($this->config->all()['microsoft_region'] ?? '');
        }

        return strtolower(trim($region));
    }

    /**
     * Which Azure cloud the resource lives in.
     *
     * The constant or environment variable wins, then the setting, then the
     * region. Azure Government's regions are the only ones whose names start
     * with `usgov`, so a site that has only entered `usgovvirginia` is already
     * on that cloud. An explicit "Azure public" still wins over that guess.
     */
    public function cloud(): string
    {
        $fixed = self::fixedCloud();

        if ($fixed !== '') {
            return $fixed;
        }

        if ($this->config !== null) {
            $saved = strtolower(trim((string) ($this->config->all()['microsoft_cloud'] ?? '')));

            if (in_array($saved, [self::CLOUD_PUBLIC, self::CLOUD_GOVERNMENT], true)) {
                return $saved;
            }
        }

        return str_starts_with($this->region(), 'usgov') ? self::CLOUD_GOVERNMENT : self::CLOUD_PUBLIC;
    }

    /**
     * Whether the cloud is fixed outside the database.
     */
    public static function cloudIsFixed(): bool
    {
        return self::fixedCloud() !== '';
    }

    /**
     * Whether the region is fixed outside the database.
     */
    public static function regionIsFixed(): bool
    {
        return Environment::get(self::REGION_CONSTANT) !== '' || Environment::constant(self::REGION_CONSTANT) !== '';
    }

    /**
     * A cloud named by the environment or a constant, or '' when neither did.
     */
    private static function fixedCloud(): string
    {
        $cloud = Environment::get(self::CLOUD_CONSTANT);

        if ($cloud === '') {
            $cloud = Environment::constant(self::CLOUD_CONSTANT);
        }

        $cloud = strtolower(trim($cloud));

        return in_array($cloud, [self::CLOUD_PUBLIC, self::CLOUD_GOVERNMENT], true) ? $cloud : '';
    }

    /**
     * {@inheritDoc}
     *
     * Azure Government always needs a government region. Refusing here is what
     * the settings test shows, instead of a 401 that reads like a bad key.
     */
    protected function configurationError(): string
    {
        if ($this->cloud() !== self::CLOUD_GOVERNMENT) {
            return '';
        }

        $region = $this->region();

        if ($region === '') {
            return 'Azure Government needs a region. Set it to usgovvirginia or usgovarizona under Settings → Translation.';
        }

        if (! str_starts_with($region, 'usgov')) {
            return sprintf(
                'Azure Government only accepts usgovvirginia or usgovarizona. "%s" is a public Azure region, so the request was not sent.',
                $region
            );
        }

        return '';
    }

    /**
     * Build one v3 translate call: languages in the query, strings in the body.
     *
     * @param  string[]  $texts  Ordered source strings.
     * @param  string  $source_locale  Source locale.
     * @param  string  $target_locale  Target locale.
     * @param  string  $api_key  Resolved credential.
     * @param  bool  $is_html  Whether the texts are HTML whose tags must survive.
     * @param  string  $context  Page hint. The API has nowhere to put it, so it is ignored.
     * @return array{url:string, args:array<string, mixed>}
     */
    protected function buildRequest(array $texts, string $source_locale, string $target_locale, string $api_key, bool $is_html = false, string $context = ''): array
    {
        unset($context);

        $query = [
            'api-version' => '3.0',
            'to' => $this->locales->code($target_locale),
            'textType' => $is_html ? 'html' : 'plain',
        ];

        // Named rather than detected: detection costs nothing extra but a short
        // string in a language that looks like another is translated from the
        // wrong one, and the site already knows what it is written in.
        $source = $this->locales->code($source_locale);
        if ($source !== null) {
            $query['from'] = $source;
        }

        /**
         * Filter the Microsoft Translator endpoint.
         *
         * A resource behind a virtual network is reached at its own domain
         * rather than the global one. The credential is never passed here.
         * Azure Government is handled before this filter runs.
         *
         * @param  string  $endpoint  Endpoint URL, without query string.
         */
        $endpoint = (string) Hooks::filter(
            'translator_microsoft_translation_endpoint',
            $this->cloud() === self::CLOUD_GOVERNMENT ? self::GOVERNMENT_ENDPOINT : self::ENDPOINT
        );

        $headers = [
            'Ocp-Apim-Subscription-Key' => $api_key,
            'Content-Type' => 'application/json; charset=UTF-8',
        ];

        $region = $this->region();
        if ($region !== '') {
            $headers['Ocp-Apim-Subscription-Region'] = $region;
        }

        $entries = $this->dictionary($source, (string) $query['to'], $target_locale);

        $body = [];
        foreach (array_values($texts) as $text) {
            $body[] = ['Text' => MicrosoftDynamicDictionary::apply($text, $entries, $is_html)];
        }

        return [
            'url' => $endpoint.'?'.http_build_query($query, '', '&', PHP_QUERY_RFC3986),
            'args' => [
                'headers' => $headers,
                'body' => (string) json_encode($body),
            ],
        ];
    }

    /**
     * Read one translation per input, in input order.
     *
     * The body is a list with one entry per string sent, each carrying a
     * `translations` list that has one element since one `to` was asked for.
     *
     * @param  array<mixed>  $body  Decoded response body.
     * @param  string[]  $ordered_ids  Segment ids in request order.
     * @param  bool  $is_html  Whether the request was sent as HTML.
     * @return array<string, string> Segment id => translated text.
     */
    public function parsePayload(array $body, array $ordered_ids, bool $is_html = false): array
    {
        unset($is_html);

        $out = [];

        foreach (array_values($body) as $index => $entry) {
            if (! isset($ordered_ids[$index])) {
                break;
            }

            $translations = is_array($entry) ? ($entry['translations'] ?? null) : null;
            $first = is_array($translations) ? reset($translations) : null;
            $text = is_array($first) ? ($first['text'] ?? null) : null;

            if (! is_string($text)) {
                continue;
            }

            $out[(string) $ordered_ids[$index]] = MicrosoftDynamicDictionary::strip($text);
        }

        return $out;
    }

    /**
     * The glossary rules Microsoft can be handed for this pair, as term => translation.
     *
     * Microsoft only reads the dictionary when English is one side of the pair;
     * elsewhere the markup is ignored, so it is not sent. Kept-as-written rules
     * are masks by now and are left to the mask.
     *
     * @param  string|null  $source  Microsoft code of the source, or null when unknown.
     * @param  string  $target  Microsoft code of the target.
     * @param  string  $target_locale  Target locale the rules are kept under.
     * @return array<string, string>
     */
    private function dictionary(?string $source, string $target, string $target_locale): array
    {
        if ($this->config === null || $source === null) {
            return [];
        }

        if ($source !== 'en' && $target !== 'en') {
            return [];
        }

        $entries = [];

        foreach (Glossary::entriesFor($this->config->glossary(), $target_locale) as $term => $translation) {
            if ($term !== $translation) {
                $entries[$term] = $translation;
            }
        }

        return $entries;
    }

    /**
     * Read the "error.message" field Microsoft returns on a failed request.
     *
     * A 401 against a regional or multi-service resource that was given no
     * region reads exactly like a bad key, so the one thing the site owner can
     * fix from here is named for them.
     *
     * @param  array<mixed>  $body  Decoded response body.
     */
    protected function errorFromBody(array $body): string
    {
        $error = is_array($body['error'] ?? null) ? $body['error'] : [];
        $message = $error['message'] ?? '';
        $message = is_string($message) ? $message : '';
        $code = (int) ($error['code'] ?? 0);

        if ($code >= 401000 && $code < 402000 && $this->cloud() === self::CLOUD_GOVERNMENT) {
            // Kept inside the 200 characters the log keeps, or the region names are cut off.
            $message .= ' Azure Government rejected this key or region. Set the region to usgovvirginia or usgovarizona, and use a key from that cloud.';
        } elseif ($code >= 401000 && $code < 402000 && str_starts_with($this->region(), 'usgov')) {
            $message .= ' This region is Azure Government. Choose it in Settings, or set STATAMIC_TRANSLATOR_MICROSOFT_TRANSLATION_CLOUD to government.';
        } elseif ($code >= 401000 && $code < 402000 && $this->region() === '') {
            $message .= ' A regional or multi-service Azure resource also needs its region set under Settings → Translation.';
        }

        return trim($message);
    }
}
