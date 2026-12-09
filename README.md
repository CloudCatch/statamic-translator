# LocalePro for Statamic

Automatic multilingual translation for Statamic. LocalePro translates the final rendered HTML once, stores every translation in your own database, and serves it locally from then on. Nothing calls a translation service on the hot path.

This is the Statamic edition of LocalePro (localepro.com), ported from the WordPress plugin.

## Status

Phase 1 of the port: foundation and the framework-agnostic core.

Ported so far:

- Translation providers: DeepL, Google Cloud Translation, Microsoft Translator, with fallback chain, QA checks and error classification.
- Segment protection: protected terms, currency, interpolation peeling, deduplication, text normalisation.
- Inline-markup alignment for sentences that contain links and emphasis.
- Locale catalogue with provider locale mappers.
- Translation memory formats: CSV, JSONL, XLIFF.
- Laravel HTTP transport that runs provider requests concurrently.

Still to come: DOM segmenter and response middleware, routing and SEO, database schema and repositories, control panel UI, queue and warm-up, mail and forms, static caching, and Marketplace packaging.

## Development

The addon is linked into the `statamic` DDEV playground project through a Composer path repository.

```bash
cd ../statamic
ddev exec 'cd /var/www/localepro-statamic && composer install && vendor/bin/phpunit'
```

Requirements: Statamic 6, PHP 8.3 or higher, and a database.
