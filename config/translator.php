<?php

/*
|--------------------------------------------------------------------------
| Statamic Translator
|--------------------------------------------------------------------------
|
| Defaults for the addon. Anything saved from the control panel overrides
| these. Provider credentials are read from the environment so a key never
| lands in version control.
|
*/

return [

    // Language the site is written in.
    'source' => env('STATAMIC_TRANSLATOR_SOURCE_LOCALE', 'en'),

    // Languages to translate into. Plain codes: ['es', 'fr', 'de', 'pt-br'].
    'enabled' => array_values(array_filter(array_map('trim', explode(',', (string) env('STATAMIC_TRANSLATOR_LOCALES', ''))))),

    // Translate missing strings while a visitor waits for the page.
    'immediate' => (bool) env('STATAMIC_TRANSLATOR_IMMEDIATE', true),

    // 'auto' tries every connected provider in turn. Or 'deepl', 'google-translate', 'microsoft-translator'.
    'mt_provider' => env('STATAMIC_TRANSLATOR_PROVIDER', 'auto'),

    // Characters the site may send to providers each month. 0 means no ceiling.
    'monthly_character_limit' => (int) env('STATAMIC_TRANSLATOR_MONTHLY_CHARACTER_LIMIT', 0),

    // Providers are never called outside production unless this is true. Keeps local and staging copies from spending.
    'allow_provider_outside_production' => (bool) env('STATAMIC_TRANSLATOR_ALLOW_PROVIDER', false),

    // Brand names that must stay spelled as written.
    'protected_terms' => [],

    // Locale => 'more' | 'less', for providers that support a formal register.
    'formality' => [],

    // Send a first-time visitor to the language their browser asks for. Crawlers are never redirected.
    'auto_redirect' => (bool) env('STATAMIC_TRANSLATOR_AUTO_REDIRECT', false),

    // Choose the URL segment for a language when its code will not do: ['es' => 'espanol'].
    'slugs' => [],

    // Translate a leading base segment, such as a collection route: ['es' => ['blog' => 'diario']].
    'archive_slugs' => [],

    // Ordered rules for pages that are not translated. The first match wins.
    //
    //   ['kind' => 'path', 'operator' => 'START_WITH', 'value' => '/legal', 'languages' => [], 'behavior' => 'not_translated', 'hide_switcher' => false]
    //
    // kind: path, collection or taxonomy. behavior: redirect (to the source page), not_translated
    // (serve source text under the prefix) or not_found. languages: empty means every language.
    'excluded_paths' => [],

    // The language switcher, wherever it is placed unless its own tag says otherwise.
    'switcher_layout'  => 'list',    // list, dropdown or select
    'switcher_labels'  => 'native',  // native, english, both or code
    'switcher_flags'   => 'off',     // on or off
    'switcher_flag_shape' => 'rectangle',

    // A switcher in the corner of every page, for sites that do not place one in a template.
    'switcher_floating'          => (bool) env('STATAMIC_TRANSLATOR_FLOATING_SWITCHER', false),
    'switcher_floating_position' => 'bottom_right',

    'providers' => [
        'deepl'                => ['api_key' => env('STATAMIC_TRANSLATOR_DEEPL_API_KEY')],
        'google-translate'     => ['api_key' => env('STATAMIC_TRANSLATOR_GOOGLE_TRANSLATION_API_KEY')],
        'microsoft-translator' => [
            'api_key' => env('STATAMIC_TRANSLATOR_MICROSOFT_TRANSLATION_API_KEY'),
            'region'  => env('STATAMIC_TRANSLATOR_MICROSOFT_TRANSLATION_REGION'),
        ],
    ],

    // Table prefix for the addon's own tables.
    'table_prefix' => 'translator_',

    // Cache store for translation memory lookups. null uses the application default.
    'cache_store' => env('STATAMIC_TRANSLATOR_CACHE_STORE'),

    // Paths the addon never translates, matched against the request path.
    'ignore_paths' => ['cp', 'cp/*', '!/*', 'api/*', 'graphql', 'img/*', 'glide/*'],
];
