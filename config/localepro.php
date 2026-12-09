<?php

/*
|--------------------------------------------------------------------------
| LocalePro
|--------------------------------------------------------------------------
|
| Defaults for the addon. Anything saved from the control panel overrides
| these. Provider credentials are read from the environment so a key never
| lands in version control.
|
*/

return [

    // Language the site is written in.
    'source' => env('LOCALEPRO_SOURCE_LOCALE', 'en'),

    // Languages to translate into. Plain codes: ['es', 'fr', 'de', 'pt-br'].
    'enabled' => array_values(array_filter(array_map('trim', explode(',', (string) env('LOCALEPRO_LOCALES', ''))))),

    // Translate missing strings while a visitor waits for the page.
    'immediate' => (bool) env('LOCALEPRO_IMMEDIATE', true),

    // 'auto' tries every connected provider in turn. Or 'deepl', 'google-translate', 'microsoft-translator'.
    'mt_provider' => env('LOCALEPRO_PROVIDER', 'auto'),

    // Characters the site may send to providers each month. 0 means no ceiling.
    'monthly_character_limit' => (int) env('LOCALEPRO_MONTHLY_CHARACTER_LIMIT', 0),

    // Providers are never called outside production unless this is true. Keeps local and staging copies from spending.
    'allow_provider_outside_production' => (bool) env('LOCALEPRO_ALLOW_PROVIDER', false),

    // Brand names that must stay spelled as written.
    'protected_terms' => [],

    // Locale => 'more' | 'less', for providers that support a formal register.
    'formality' => [],

    'providers' => [
        'deepl'                => ['api_key' => env('LOCALEPRO_DEEPL_API_KEY')],
        'google-translate'     => ['api_key' => env('LOCALEPRO_GOOGLE_TRANSLATION_API_KEY')],
        'microsoft-translator' => [
            'api_key' => env('LOCALEPRO_MICROSOFT_TRANSLATION_API_KEY'),
            'region'  => env('LOCALEPRO_MICROSOFT_TRANSLATION_REGION'),
        ],
    ],

    // Table prefix for the addon's own tables.
    'table_prefix' => 'localepro_',

    // Cache store for translation memory lookups. null uses the application default.
    'cache_store' => env('LOCALEPRO_CACHE_STORE'),

    // Paths the addon never translates, matched against the request path.
    'ignore_paths' => ['cp', 'cp/*', '!/*', 'api/*', 'graphql', 'img/*', 'glide/*'],
];
