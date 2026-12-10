# Marketplace listing

Draft copy for the Statamic Marketplace. Not shipped with the addon.

## Name and tagline

**Statamic Translator**
Translate your whole Statamic site into other languages automatically, then serve every translation from your own database.

## Short description (listing card)

Machine-translate your site with DeepL, Google or Microsoft, once. Translations are stored in your database and served locally: no provider call on a normal page view, translated URLs, hreflang, and a control panel to correct anything.

## Description

Statamic Translator translates the pages Statamic has already rendered. A request for `/es/about` is rendered as usual and the finished HTML is translated on the way out. Every sentence is stored in your own database the first time it is seen, so each one is paid for once and a normal page view never calls a translation service.

You don't have to rebuild your site, duplicate your entries or touch your templates.

### What you get

- **Automatic translation** with DeepL, Google Cloud Translation and Microsoft Translator. If one provider fails, the next is tried. A paused or exhausted provider is flagged in the control panel.
- **Your database, your control.** Correct any translation and your version wins from then on, even if the machine is asked again. Lock, redo or delete one at a time or in bulk.
- **SEO ready.** Language prefixes or a domain per language, translated slugs, hreflang with x-default, canonical URLs, sitemap alternates, `lang` and `dir`.
- **A language switcher** for Antlers and Blade: list, dropdown or select, with flags, and an optional corner switcher.
- **Pages written by hand.** With Statamic Pro multisite, copy a page to another language, translate it with your provider, then edit the result like any entry. Mix both approaches: hand-written pages with automatic template text.
- **Spend control.** A monthly character ceiling, usage per provider, and providers are never called outside production unless you allow it.
- **Works with static caching.** Source changes clear the translated copies, and `php please translator:warm` translates the site ahead of visitors.
- **Beyond HTML.** Optional translation of API and GraphQL responses and of outgoing email, from stored translations only.
- **Import and export** as JSONL, CSV or XLIFF, with Weglot exports supported.

### Requirements

Statamic 6, PHP 8.3 or later, and a database. Statamic Pro is only needed for pages written by hand (multisite). Provider API keys are yours: DeepL, Google Cloud Translation or Microsoft Translator all have free tiers.

### How billing works

You pay Statamic once for the licence and yearly for updates and support. Translation costs are separate and go straight from your server to the provider you choose.

## Pricing (to set in the seller dashboard)

- $99 per site licence
- $39 per year for updates and support after the first year

## Screenshots, in order

1. `docs/screenshots/translations.png`: every stored translation, searchable and editable.
2. `docs/screenshots/entry-panel.png`: the Translation panel on an entry.
3. `docs/screenshots/site-es.png`: a translated page with the switcher.
4. `docs/screenshots/provider-warning.png`: a provider warning in the control panel.
5. `docs/screenshots/urls.png`: translated slugs.
6. `docs/screenshots/settings.png`: languages, providers and exclusions.

## Before submitting

- Seller account and a connected Stripe account.
- A tagged `1.0.0` release in the repository the listing points at, with the compiled assets in `resources/dist`.
- Beta feedback in (`docs/BETA.md`), at least one successful DeepL run, and a support address on the listing.
- Add a `homepage` or repository URL to `composer.json` once the public repository exists.

## Support and refund wording (draft)

Support by email, answered within two working days. Refunds follow Statamic's marketplace policy.
