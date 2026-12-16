<?php

declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Providers;

use CloudCatch\StatamicTranslator\Language\LanguageConfigRepository;
use CloudCatch\StatamicTranslator\Support\Environment;
use CloudCatch\StatamicTranslator\Support\Hooks;
use CloudCatch\StatamicTranslator\Support\UsageTracker;

/**
 * The two reasons a provider must not be called that have nothing to do with
 * the request in hand.
 *
 * Everything else that withholds a provider is about the text: a search term,
 * a draft, a visitor's own input. These two are about the site. A database
 * copied to staging or a laptop carries the production keys in `wp_options`
 * with `immediate` on, and the first page load bills the production account
 * for strings nobody will ever read there. And a site with no ceiling is a
 * site whose translation bill is set by whoever links to a page nobody has
 * translated yet.
 *
 * So: outside production, nothing is sent unless the site says so. And with
 * a monthly character limit set, nothing is sent once it is reached, with a
 * warning from four fifths of the way there. Both fall back to the source
 * language exactly the way an open circuit does, and both are read once per
 * request from state that every request already loads.
 */
final class SpendGuard
{
    public const REASON_ENVIRONMENT = 'non_production';

    public const REASON_BUDGET = 'budget_reached';

    /**
     * The share of the limit at which the site is told it is getting close.
     */
    public const WARNING_PERCENT = 80;

    /**
     * Constant a deployment sets to allow provider calls wherever it runs.
     *
     * For a staging site that is meant to spend, or a local checkout debugging
     * a provider. Read the same way the license and connector keys are, so a
     * value the environment sets outranks whatever is in the database.
     */
    public const ALLOW_CONSTANT = 'STATAMIC_TRANSLATOR_ALLOW_PROVIDER';

    /**
     * Collects the setting store and the usage tally.
     *
     * @param  LanguageConfigRepository  $config  Site configuration.
     * @param  UsageTracker  $usage  What the providers have been sent this month.
     */
    public function __construct(
        private readonly LanguageConfigRepository $config,
        private readonly UsageTracker $usage
    ) {}

    /**
     * Why a provider may not be called right now, or null when it may.
     */
    public function reason(): ?string
    {
        if (! $this->environmentAllowed()) {
            return self::REASON_ENVIRONMENT;
        }

        if ($this->isExhausted()) {
            return self::REASON_BUDGET;
        }

        return null;
    }

    /**
     * The environment this site believes it is running in.
     *
     * `wp_get_environment_type()` reads `WP_ENVIRONMENT_TYPE` and answers
     * `production` when nothing is set, so a host that never says is treated
     * as live. Filterable for a host that knows better.
     */
    public function environment(): string
    {
        $type = (string) app()->environment();

        /**
         * Filter the environment type the spend guard reads.
         *
         * @param  string  $type  One of production, staging, development, local.
         */
        return (string) Hooks::filter('translator_environment_type', $type);
    }

    /**
     * Whether this environment is allowed to spend on a provider at all.
     *
     * Production always is. Anywhere else needs the constant, the setting, or
     * the filter to say so.
     */
    public function environmentAllowed(): bool
    {
        $environment = $this->environment();
        $allowed = in_array($environment, ['production', 'prod'], true)
            || $this->constantAllows()
            || (bool) ($this->config->all()['allow_provider_outside_production'] ?? false);

        /**
         * Filter whether a provider may be called in this environment.
         *
         * @param  bool  $allowed  Whether provider calls are allowed.
         * @param  string  $environment  The environment type as read.
         */
        return (bool) Hooks::filter('translator_allow_provider', $allowed, $environment);
    }

    /**
     * Whether the deployment constant allows provider calls.
     */
    private function constantAllows(): bool
    {
        if (! defined(self::ALLOW_CONSTANT)) {
            return false;
        }

        $value = constant(self::ALLOW_CONSTANT);

        return is_bool($value) ? $value : Environment::constant(self::ALLOW_CONSTANT) !== '' && strtolower(Environment::constant(self::ALLOW_CONSTANT)) !== 'false';
    }

    /**
     * Characters the site may send to providers in a month, or 0 for no limit.
     */
    public function limit(): int
    {
        $limit = max(0, (int) ($this->config->all()['monthly_character_limit'] ?? 0));

        /**
         * Filter the monthly character limit.
         *
         * @param  int  $limit  Characters per calendar month, 0 for no limit.
         */
        return max(0, (int) Hooks::filter('translator_monthly_character_limit', $limit));
    }

    /**
     * Characters sent to every provider so far this month.
     */
    public function used(): int
    {
        return $this->usage->characters();
    }

    /**
     * How far through the limit the month is, as a whole percentage.
     *
     * Zero when there is no limit, and allowed past a hundred: a limit reached
     * mid-request is crossed by the size of that request.
     */
    public function percent(): int
    {
        $limit = $this->limit();

        if ($limit === 0) {
            return 0;
        }

        return (int) floor($this->used() * 100 / $limit);
    }

    /**
     * Whether the month's usage is close enough to the limit to say so.
     */
    public function isWarning(): bool
    {
        return $this->limit() > 0 && $this->percent() >= self::WARNING_PERCENT && ! $this->isExhausted();
    }

    /**
     * Whether the month's usage has reached the limit.
     */
    public function isExhausted(): bool
    {
        $limit = $this->limit();

        return $limit > 0 && $this->used() >= $limit;
    }

    /**
     * Everything the settings screen shows about spend, in one shape.
     *
     * @return array{environment:string, environmentAllowed:bool, limit:int, used:int, percent:int, warning:bool, exhausted:bool, reason:?string}
     */
    public function summary(): array
    {
        return [
            'environment' => $this->environment(),
            'environmentAllowed' => $this->environmentAllowed(),
            'limit' => $this->limit(),
            'used' => $this->used(),
            'percent' => $this->percent(),
            'warning' => $this->isWarning(),
            'exhausted' => $this->isExhausted(),
            'reason' => $this->reason(),
        ];
    }
}
