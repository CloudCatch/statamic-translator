# LocalePro for Statamic

Automatic multilingual translation for Statamic. LocalePro translates the final rendered HTML once, stores every translation in your own database, and serves it locally from then on. Nothing calls a translation service on the hot path.

This is the Statamic edition of LocalePro (localepro.com), ported from the WordPress plugin.

## Status

Phases 1 and 2 of the port are done: the core translation pipeline works end to end.

A request for `/es/about` is rewritten to `/about` before Statamic routes it. Statamic renders the page as it always does, and the finished HTML is translated on the way out. Every string is looked up in a request dictionary, then the application cache, then the database. Only what none of them hold goes to a provider, in as few requests as possible, and the result is stored so nobody pays for it twice.

Working now:

- **Translation pipeline:** byte-preserving HTML segmenter, sentence grouping across inline markup, deduplication, one provider round trip per page, and storage in your own database.
- **Providers:** DeepL, Google Cloud Translation and Microsoft Translator, with automatic fallback, a per-provider circuit breaker, retry on throttling, and answer checks.
- **Protection:** protected terms, currency amounts and glossary entries survive translation untouched.
- **Cost control:** a monthly character ceiling, and providers are never called outside production unless allowed.
- **Human work wins:** manual and locked translations are never overwritten by machine output.
- **Safety:** query-string pages and signed-in users only use translations already stored. Live preview and tokenised previews are never translated. A response that fell back to source text is marked uncacheable.
- **Settings:** defaults in `config/localepro.php`, overridable from the control panel.

Still to come:

- Phase 3: link rewriting, `hreflang`, canonical URLs, `html lang`, the language switcher, translated slugs, accept-language redirect and exclusion rules.
- Phase 4: control panel UI for translations, settings, usage and import and export.
- Phase 5: queue warm-up, forms and mail, Bard and Replicator specifics, GraphQL and API responses, SEO Pro sitemaps.
- Phase 6: benchmarks, docs and Marketplace packaging.

Known limitation until Phase 5: Statamic static caching keys on the rewritten URL, so turn it off for translated sites for now.

## Configuration

```env
LOCALEPRO_SOURCE_LOCALE=en
LOCALEPRO_LOCALES=es,fr,de
LOCALEPRO_DEEPL_API_KEY=...
# Providers are only called in production. Opt in elsewhere:
LOCALEPRO_ALLOW_PROVIDER=true
# Optional ceiling on characters sent to providers each month:
LOCALEPRO_MONTHLY_CHARACTER_LIMIT=500000
```

Publish the config with `php artisan vendor:publish --tag=localepro-config` and run `php artisan migrate`.

## Development

The addon is linked into the `statamic` DDEV playground project through a Composer path repository.

```bash
cd ../statamic
ddev exec 'cd /var/www/localepro-statamic && composer install && vendor/bin/phpunit'
```

Requirements: Statamic 6, PHP 8.3 or higher, and a database.
