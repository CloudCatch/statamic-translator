# Changelog

## Unreleased

- Email translation now uses only translations the site already holds. Message text is never sent to a provider or stored, and password reset, verification, invitation and sign-in mail is never translated.
- "Use this version" on an entry's Translation panel publishes only for users who can publish that entry. Editors without the ability can still choose the version, which stays a draft.
- A control panel served from a custom route (`config('statamic.cp.route')`) is never translated, so it gets no hreflang tags or floating switcher.
- README: installation steps start with `composer require`, and a new "Data and costs" section says what is sent to a provider and what is stored.

## 1.0.0

First release.

- Translates the final rendered HTML once, stores it in your own database, and serves it locally.
- DeepL, Google Cloud Translation and Microsoft Translator, with a circuit breaker, a warning on every Translator page when a key is rejected or credit runs out, a monthly spend ceiling and usage tracking.
- Language-prefixed URLs, translated slugs, hreflang and x-default, per-page and rule-based exclusions, language redirect.
- Language switcher: Antlers tag, Blade component and an optional floating corner switcher.
- Control panel: translation editor, URL manager, settings, tools (import and export as JSONL, CSV and XLIFF, Weglot import).
- Static caching that keeps each language apart, with a browser-side redirect for cached pages.
- Sitemaps with hreflang alternates, queue warm-up and `translator:warm`.
- Opt-in translation of API, GraphQL and other JSON, and of outgoing email.
