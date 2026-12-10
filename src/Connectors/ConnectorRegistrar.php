<?php
declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Connectors;

/**
 * The translation services Statamic Translator can use, and where each one's key lives.
 */
final class ConnectorRegistrar
{
    public const DEEPL     = 'deepl';
    public const GOOGLE    = 'google-translate';
    public const MICROSOFT = 'microsoft-translator';

    /**
     * @return array<string, array{name:string, env:string, config:string, url:string}>
     */
    public static function definitions(): array
    {
        return [
            self::DEEPL => [
                'name'   => 'DeepL',
                'env'    => 'STATAMIC_TRANSLATOR_DEEPL_API_KEY',
                'config' => 'translator.providers.deepl.api_key',
                'url'    => 'https://www.deepl.com/pro-api',
            ],
            self::GOOGLE => [
                'name'   => 'Google Cloud Translation',
                'env'    => 'STATAMIC_TRANSLATOR_GOOGLE_TRANSLATION_API_KEY',
                'config' => 'translator.providers.google-translate.api_key',
                'url'    => 'https://console.cloud.google.com/apis/credentials',
            ],
            self::MICROSOFT => [
                'name'   => 'Microsoft Translator',
                'env'    => 'STATAMIC_TRANSLATOR_MICROSOFT_TRANSLATION_API_KEY',
                'config' => 'translator.providers.microsoft-translator.api_key',
                'url'    => 'https://portal.azure.com/#create/Microsoft.CognitiveServicesTextTranslation',
            ],
        ];
    }
}
