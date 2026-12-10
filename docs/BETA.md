# Private beta checklist

Aim: find what breaks on sites we have not seen, before anyone pays for it. Five to ten real Statamic 6 sites, each run for at least two weeks.

## Pick the testers

Cover as many of these as you can across the group. One site rarely covers more than two.

- [ ] A small brochure site (under 20 pages), single site, flat-file.
- [ ] A site with a large collection (500+ entries) and a collection index.
- [ ] A site that uses Bard and Replicator heavily.
- [ ] A site that uses Statamic Pro multisite, with prefix URLs (`/es`).
- [ ] A site that uses multisite with a domain per language.
- [ ] A site on the Eloquent driver, or any non-flat-file database.
- [ ] A site with static caching (file strategy and application strategy).
- [ ] A site on Octane or another long-running server.
- [ ] A site with forms and email notifications.
- [ ] A site with a headless front end that reads the REST API or GraphQL.
- [ ] A site with a right-to-left language (Arabic, Hebrew).
- [ ] A site on a shared host with no queue worker.

## Give every tester

- [ ] Install instructions: `composer require`, `php artisan vendor:publish --tag=translator-config`, `php artisan migrate`, where to put the provider key.
- [ ] A provider key they own (DeepL free tier is enough). Make sure the beta covers **DeepL, Google and Microsoft** across the group: only Google has been run against a real account so far.
- [ ] A hard monthly character ceiling to set (`STATAMIC_TRANSLATOR_MONTHLY_CHARACTER_LIMIT`), so a runaway page cannot cost them money.
- [ ] A way to reach you, and the version they are running.
- [ ] A one-page "what to try" list (below).

## What every tester tries

Install and first translation
- [ ] Install, migrate and enable one language. Visit a page in that language. Is it translated, and how long did the first visit take?
- [ ] Visit the same page again. Is it instant? (Open the control panel's Tools page to see the stored sentences and spend.)
- [ ] Add a second and third language.

Switcher, URLs and SEO
- [ ] Add the switcher (Antlers tag, Blade component, floating). Does it match their design, and does it behave on mobile?
- [ ] View source: `lang`, `dir`, hreflang alternates and `x-default` are right.
- [ ] Translated slugs: set one, follow the link, follow the old address (it should redirect).
- [ ] Exclusion rules: a path, a collection, a taxonomy. Try "redirect", "not translated" and "404".
- [ ] Language redirect: with `auto_redirect` on, open the site in a private window with a different browser language. Pick English by hand and confirm it is remembered.

Control panel
- [ ] Translations page: search, filter by language, status and author, edit a sentence by hand, lock it, then change the source text and confirm the hand-written one survives.
- [ ] Settings: protected terms (brand names), glossary, switcher preview, provider choice.
- [ ] Tools: test the provider, export and re-import as JSONL, CSV and XLIFF.
- [ ] Permissions: a non-super user with only some of the addon's permissions sees only those pages.

Hand-written pages (Pro multisite only)
- [ ] Edit an entry. Is the Translation panel clear without reading docs?
- [ ] "Start a Spanish version", "Translate", edit, "Use this version". Visit the page.
- [ ] Switch languages in the "Working In" list. Does the panel follow?
- [ ] Do they understand why template text stays in English on a hand-written page? (This is the number-one thing to watch for.)

Beyond the page
- [ ] Static caching: each language is cached under its own address, and editing an entry clears its translated copies.
- [ ] `php please translator:warm`, and the `warmup` setting with a queue worker.
- [ ] Sitemap: hreflang alternates, and a page hidden in a language is absent.
- [ ] API/GraphQL (`dynamic` on): `X-Translator-Locale` header, and the `Referer` fallback.
- [ ] A form confirmation email in the visitor's language (`translate_email` on).

## What to ask them to record

For every problem: the page URL, the language, what they expected, what they saw, and the contents of `storage/logs` for that minute. The addon logs provider and pipeline errors with the prefix "Statamic Translator:".

Also ask, at the end:
- What did you expect it to do that it did not?
- What did you not understand without asking?
- Would you pay $99 plus $39 a year for it? What would you compare it to?
- How much did the provider cost you over the two weeks? (This tells us if the spend guard is set sensibly.)

## Watch for (known weak spots)

- Anything a provider mangles: product names, code, numbers, currency. Add to protected terms and note it.
- Pages with inline scripts or JSON in the page. Are they left alone?
- Very large pages: time to first translation, memory.
- Sites with the same sentence in many forms (plurals, placeholders). We have not ported the WordPress plugin's interpolation recipes.
- Domain-per-language sites: links leave the domain on an automatically translated page.
- Pages whose template text is the bulk of the page (see hybrid pages in the README roadmap).

## Exit criteria

Release 1.0 when, across the group:
- [ ] No data-loss or wrong-language-served bugs remain open.
- [ ] DeepL, Google and Microsoft have each run on at least two sites.
- [ ] At least three testers say they would pay.
- [ ] The docs answer every question testers had to ask.
