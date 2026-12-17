# Statamic Translator for Statamic

Automatic multilingual translation for Statamic. Statamic Translator translates the final rendered HTML once, stores every translation in your own database, and serves it locally from then on. Nothing calls a translation service on the hot path.

Statamic Translator translates your site automatically.

![The Translations screen](https://raw.githubusercontent.com/CloudCatch/statamic-translator/main/docs/screenshots/translations.png)

## Installation

```bash
composer require cloudcatch/statamic-translator
php artisan migrate
```

Then set the languages and a provider key in `.env` (see [Configuration](#configuration)) and open **Translator** in the control panel.

## How it works

A request for `/es/about` is rewritten to `/about` before Statamic routes it. Statamic renders the page as it always does, and the finished HTML is translated on the way out. Every string is looked up in a request dictionary, then the application cache, then the database. Only what none of them hold goes to a provider, in as few requests as possible, and the result is stored so nobody pays for it twice.

**Translation**

- Byte-preserving HTML segmenter, sentence grouping across inline markup, deduplication, one provider round trip per page, and storage in your own database.
- DeepL, Google Cloud Translation and Microsoft Translator, with automatic fallback, a per-provider circuit breaker, retry on throttling, and answer checks.
- Protected terms, currency amounts and glossary entries survive translation untouched.
- A monthly character ceiling. Providers are never called outside production unless allowed.
- Manual and locked translations are never overwritten by machine output.
- Pages built from a query string, or shown to signed-in users, only use stored translations. Live preview and tokenised previews are never translated.

**URLs and SEO**

- Language segments (`/es/`), with a chosen segment per language (`/espanol/`) and a permanent redirect from an old one.
- Translated slugs for entries and terms, hierarchy aware: `/es/empresa/equipo`. The source slug under a prefix redirects to the translated one.
- Translated base segments for collection and taxonomy routes.
- Internal links stay inside the language, including form actions and a page's own redirects.
- `lang` and `dir` on `<html>`, hreflang for every language plus `x-default`, canonical and `og:url` and `og:locale` corrected, and an opt-out of in-browser translation.
- Exclusion rules by path, collection or taxonomy, per language, with three outcomes: redirect to the source page, serve source text, or answer 404. A hidden language is left out of hreflang and the switcher.
- Optional redirect of first-time visitors to the language their browser asks for. Crawlers, signed-in users, forms and AJAX are never redirected, and a visitor's own choice always wins.

**Language switcher**

- Antlers: `{{ translator:switcher }}`, `{{ translator:links }}`, `{{ translator:locale }}`, `{{ translator:url locale="es" }}` and friends.
- Blade: `<x-translator-switcher layout="dropdown" flags="on" />`.
- List, dropdown and select layouts, names in the language itself, English or both, optional flags, and a corner switcher for sites that place none. Accessible by default.

**Control panel**

A Statamic Translator section in the menu, with a permission for each part.

- **Translations:** search, filter and sort every stored sentence. Click one to correct it. A correction locks the row, wins over the machine from then on, and shows on the site at once. Lock, revert, translate again or delete, one at a time or in bulk. Anything a person wrote is never replaced by the machine.
- **URLs:** give each page its own slug per language, with machine-translated suggestions you review before saving. Switch a page off for a language and it answers 404 there and disappears from hreflang, the switcher and the redirect.
- **Settings:** languages, per-language segment, voice and flag, provider choice, protected terms, glossary, translated base segments, exclusion rules with ordering, and the switcher with a live preview.
- **Tools:** this month's spend against the ceiling, usage by month, test a provider, resume a paused one, export the memory as JSONL, CSV or XLIFF, import them back (Weglot exports included) with a dry run, inspect and repair the memory.

Provider keys are never stored in the control panel. They live in the environment.

**Commands**

```bash
php please translator:slug /about es "Sobre nosotros"   # set one slug
php please translator:slugs list
php please translator:slugs suggest --locale=es --dry-run  # machine-translate slug words
php please translator:slugs prune
```

**Pages written by hand**

![The Translation panel on an entry](https://raw.githubusercontent.com/CloudCatch/statamic-translator/main/docs/screenshots/entry-panel.png)

Every entry's edit screen has a Translation panel in the sidebar. On the original, each language can be:

- **Automatic translation** (the default).
- **Not translated**: reachable in that language, showing the original text.
- **Hidden in this language**: answers 404 and leaves hreflang, the switcher and the redirect.
- **Written by hand**: visitors get the entry's own Statamic localization, as written, at its own address and slug. This needs Statamic Pro with multisite: add a site for the language with the language's address prefix (such as `/es`), and keep the entry's collection in that site.

"Copy to Español" makes a draft localization with the original's content. On that localization, "Translate with <provider>" fills every text field (text, textarea, markdown, lists, Bard, Replicator, Grid and Group fields) from the original with the connected provider, and then it is an ordinary entry to edit by hand. "Use this version and publish it" sets the language to written by hand and publishes it. Links to the page, hreflang and the switcher all point at its own address. Until it is published, visitors keep getting the automatic translation. Fields that are shared between sites are left alone.

A language can live under a prefix (`/es`) or on a domain of its own (`es.example.com`): set the site's URL in `sites.yaml` either way. On a domain, the page knows it is Spanish, lists every alternate in hreflang, and the switcher links across domains. A link that leaves the domain carries the visitor's choice (`translator_lang`), which the other domain turns into its own cookie, so the language redirect never sends someone who picked English straight back. Links written inside a page on its own site are left as written.

**Hybrid pages**

A hand-written page is served as written, so text in its template (headings, buttons, menus) stays in the source language. Mark the template text that should still be translated automatically:

```antlers
{{ translator:auto }}
    <h2>Where to go from here</h2>
    <a href="/docs">Read the documentation</a>
{{ /translator:auto }}

{{ content }}   {{# the entry's own, hand-written field: left as written #}}
```

The marked region is machine-translated with the same memory, glossary and protected terms as an automatic page. Keep the region to markup you wrote in the template and put the entry's own fields outside it, or they would be translated again. The tag does nothing on automatic pages, which are translated whole, and on the source language.

**Beyond the rendered page**

- **Cached pages:** with static caching on and `auto_redirect` enabled, each page carries a small script that does what the server redirect cannot do on a cache hit: remember the visitor's language and send a first-time visitor to their browser's language. The cached HTML is the same for everyone.
- **API, GraphQL and other JSON** (`dynamic`, off by default): a caller names its language with an `X-Translator-Locale` header, or by the page it is called from (`Referer`). Only keys that hold prose, markup or a site URL are translated: `title`, `content`, `url` and the like. A person's `name`, slugs, statuses and every key nobody vouched for are left alone. Answered from stored translations only, so a caller can never spend your provider quota; a response with one string memory cannot answer goes out whole in the source language. Extend the key lists with the `translator_json_*_keys` filters.
- **Email** (`translate_email`, off by default): a form confirmation reaches a visitor in the language they were reading. Email translation only substitutes translations your site already holds from its pages, such as a footer or a standard greeting. Nothing in a message is sent to a translation provider, and nothing from a message is stored or shown on the Translations screen, so a visitor's own words and any links in the message stay exactly as written. Password reset, verification, invitation and sign-in mail is never translated. A message can name its own language with an `X-Translator-Locale` header (removed before sending), a Statamic user's profile language wins for that user, and your team's own addresses never inherit a visitor's language. Mail sent from a queue worker has no page behind it, so it needs the header. Bard and Replicator content is covered by the page translation already: it is HTML by the time it is rendered.

**Static caching and sitemaps:** pages are cached under the address the visitor typed, source changes clear their translated copies, and corrections clear the language's pages. Sitemaps gain hreflang alternates and a listing per language. `php please translator:warm` translates the site ahead of visitors; set `warmup` to do it on save.

## Configuration

```env
STATAMIC_TRANSLATOR_SOURCE_LOCALE=en
STATAMIC_TRANSLATOR_LOCALES=es,fr,de
STATAMIC_TRANSLATOR_DEEPL_API_KEY=...
# Providers are only called in production. Opt in elsewhere:
STATAMIC_TRANSLATOR_ALLOW_PROVIDER=true
# Send first-time visitors to their browser's language:
STATAMIC_TRANSLATOR_AUTO_REDIRECT=true
# Optional ceiling on characters sent to providers each month:
STATAMIC_TRANSLATOR_MONTHLY_CHARACTER_LIMIT=500000
```

Publish the config with `php artisan vendor:publish --tag=translator-config` and run `php artisan migrate`.

## Data and costs

Statamic Translator is a bridge to the translation provider you choose (DeepL, Google Cloud Translation or Microsoft Translator). Those are separate paid services with their own accounts, keys, prices and terms.

- **What is sent:** the text of a page that has no stored translation yet, with a short hint about the page for DeepL. A page is translated once, then served from your own database. Nothing is sent for a page that is already stored.
- **What is stored:** the source text and its translation, in your database, visible on the Translations screen and in exports.
- **What is not sent:** pages shown to signed-in users, pages built from a query string, live preview and tokenised previews only use stored translations. Email translation, like JSON responses, uses stored translations only (see above). Providers are not called outside production unless you allow it.
- **Cost control:** a monthly character ceiling (`STATAMIC_TRANSLATOR_MONTHLY_CHARACTER_LIMIT`) and usage tracking on the Tools screen.

## Building the control panel

The compiled assets are committed in `resources/dist`. To change the interface:

```bash
npm install
npm run build
```

## Development

```bash
composer install
composer test
composer lint
composer analyse
```

Requirements: Statamic 6, PHP 8.3 or higher, and a database.

## Performance

Measured on a local site (median of eight requests, home page, translations already stored): the source page 27 ms, the Spanish page 26 ms, the French page 26 ms. Serving a translated page costs one memory lookup, not a provider call. A page that has never been translated pays the provider round trip once; `php please translator:warm` pays it ahead of visitors.
