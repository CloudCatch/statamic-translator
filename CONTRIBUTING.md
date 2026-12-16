# Contributing

Thanks for helping. The addon is proprietary (see `LICENSE`); contributions are accepted under the same terms.

1. Open an issue first for anything bigger than a small fix, so we can agree on the approach.
2. Fork, branch from `main`, and open a pull request. `main` is protected: changes land by reviewed PR only.
3. Before pushing:

```bash
composer install
composer test
vendor/bin/pint
vendor/bin/phpstan analyse
```

4. If you change `resources/js` or `resources/css`, run `npm ci && npm run build` and commit `resources/dist`.
   CI fails when compiled assets drift from source.
5. Add tests for behaviour changes and a line to `CHANGELOG.md` for anything users will notice.

PHPStan has a baseline (`phpstan-baseline.neon`) for existing findings. New code must not add to it.

Security problems: see `SECURITY.md`.
