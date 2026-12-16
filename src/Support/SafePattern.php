<?php

declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Support;

/**
 * Runs an administrator-written regular expression within a budget.
 *
 * An exclusion rule can carry a pattern, and that pattern is tested against the
 * path of every front-end request. Checking that it compiles is not enough:
 * `/^(a+)+$/` compiles perfectly and then backtracks exponentially, so a rule
 * that looks harmless in the settings screen becomes site-wide CPU exhaustion
 * that is hard to attribute to the plugin at all.
 *
 * PCRE's own `pcre.backtrack_limit` does stop it running forever -- the match
 * fails once the limit is reached -- but the default is a million backtracks,
 * which is a lot of work to do on every page view before giving up. So two
 * things happen here. A pattern is held to a much smaller budget while it runs,
 * and it is offered adversarial input once, when it is saved, so that the
 * expensive ones are refused at the point somebody can still fix them rather
 * than silently failing on every request afterwards.
 */
final class SafePattern
{
    /**
     * Longest pattern accepted.
     *
     * Generous for matching URL paths, and far below the length where the
     * pattern itself is the expensive part.
     */
    public const MAX_LENGTH = 512;

    /**
     * Backtracks one match may cost.
     *
     * A well-written path pattern needs a few hundred at most. Anything that
     * wants tens of thousands is either pathological or matching something this
     * is not for.
     */
    private const BACKTRACK_BUDGET = 10000;

    /**
     * Subjects a pattern is tried against before it is allowed to be stored.
     *
     * Catastrophic backtracking needs a subject that nearly matches and then
     * fails at the very end, which is what the trailing character is for. Both
     * shapes are here because a pattern written for path segments may only blow
     * up once there are separators to divide.
     *
     * @return string[]
     */
    private static function probes(): array
    {
        return [
            str_repeat('a', 256).'!',
            '/'.str_repeat('a/', 128).'!',
            str_repeat('a b ', 64).'!',
        ];
    }

    /**
     * Whether a pattern is safe to keep and cheap enough to run.
     *
     * @param  string  $pattern  Delimited regular expression.
     */
    public static function isUsable(string $pattern): bool
    {
        if ($pattern === '' || strlen($pattern) > self::MAX_LENGTH) {
            return false;
        }

        // Does not compile: it would warn on every request it was tested
        // against, so it never reaches the option.
        if (@preg_match($pattern, '') === false) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
            return false;
        }

        foreach (self::probes() as $probe) {
            self::run($pattern, $probe);

            if (preg_last_error() === PREG_BACKTRACK_LIMIT_ERROR) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether a pattern matches a subject, within the budget.
     *
     * A pattern that runs out of budget is reported as not matching. Failing
     * open would be worse than it sounds: these rules decide which pages are
     * excluded from translation, so treating an exhausted match as a match
     * would let one bad rule quietly exclude the whole site.
     *
     * @param  string  $pattern  Delimited regular expression.
     * @param  string  $subject  What to test.
     */
    public static function matches(string $pattern, string $subject): bool
    {
        if ($pattern === '' || strlen($pattern) > self::MAX_LENGTH) {
            return false;
        }

        return self::run($pattern, $subject) === 1;
    }

    /**
     * One match, with the backtrack limit lowered around it.
     *
     * The limit is a global setting, so it is restored immediately whatever
     * happens -- leaving it lowered would quietly change the behaviour of every
     * other regular expression in the request, most of which are not ours.
     *
     * @param  string  $pattern  Delimited regular expression.
     * @param  string  $subject  What to test.
     * @return int|false What preg_match() returned.
     */
    private static function run(string $pattern, string $subject)
    {
        $previous = ini_get('pcre.backtrack_limit');
        ini_set('pcre.backtrack_limit', (string) self::BACKTRACK_BUDGET); // phpcs:ignore WordPress.PHP.IniSet.Risky

        try {
            // Silenced because the pattern comes from a human: a compile warning
            // is an answer here, not something to print on a front-end page.
            return @preg_match($pattern, $subject); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
        } finally {
            if (is_string($previous)) {
                ini_set('pcre.backtrack_limit', $previous); // phpcs:ignore WordPress.PHP.IniSet.Risky
            }
        }
    }
}
