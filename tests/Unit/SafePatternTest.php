<?php

declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Tests\Unit;

use CloudCatch\StatamicTranslator\Support\SafePattern;
use PHPUnit\Framework\TestCase;

/**
 * An exclusion rule's pattern is tested against the path of every front-end
 * request, so the cost of running it is the site's cost, on every page view.
 * These assert that an ordinary pattern still works and that an expensive one
 * is refused at the point it is written rather than paid for forever.
 *
 * @covers \CloudCatch\StatamicTranslator\Support\SafePattern
 */
final class SafePatternTest extends TestCase
{
    /**
     * The classic catastrophic pattern: compiles fine, backtracks exponentially
     * against a subject that nearly matches and fails at the last character.
     */
    private const CATASTROPHIC = '#^(a+)+$#';

    public function test_an_ordinary_pattern_is_allowed(): void
    {
        $this->assertTrue(SafePattern::isUsable('#^/shop/#'));
    }

    public function test_an_ordinary_pattern_still_matches_what_it_should(): void
    {
        $this->assertTrue(SafePattern::matches('#^/shop/#', '/shop/hats'));
        $this->assertFalse(SafePattern::matches('#^/shop/#', '/blog/hats'));
    }

    public function test_a_pattern_that_does_not_compile_is_refused(): void
    {
        $this->assertFalse(SafePattern::isUsable('#^(unclosed#'));
    }

    public function test_a_pattern_that_backtracks_catastrophically_is_refused(): void
    {
        $this->assertFalse(SafePattern::isUsable(self::CATASTROPHIC));
    }

    public function test_a_pattern_too_long_to_be_about_a_path_is_refused(): void
    {
        $this->assertFalse(SafePattern::isUsable('#'.str_repeat('a', SafePattern::MAX_LENGTH).'#'));
    }

    public function test_an_empty_pattern_is_refused(): void
    {
        $this->assertFalse(SafePattern::isUsable(''));
        $this->assertFalse(SafePattern::matches('', '/shop/'));
    }

    /**
     * The point of the budget. Were this unbounded it would be the default
     * million backtracks, and the assertion below would not hold.
     */
    public function test_running_an_expensive_pattern_gives_up_quickly(): void
    {
        $subject = str_repeat('a', 64).'!';

        $started = microtime(true);
        $matched = SafePattern::matches(self::CATASTROPHIC, $subject);
        $elapsed = microtime(true) - $started;

        $this->assertFalse($matched);
        $this->assertLessThan(1.0, $elapsed, 'A pattern that exhausts its budget must give up promptly.');
    }

    /**
     * Failing open would let one bad rule exclude the whole site from
     * translation, which is worse than the rule simply not working.
     */
    public function test_a_pattern_that_runs_out_of_budget_does_not_count_as_a_match(): void
    {
        $this->assertFalse(SafePattern::matches(self::CATASTROPHIC, str_repeat('a', 64).'!'));
    }

    /**
     * The backtrack limit is global, so leaving it lowered would quietly change
     * every other regular expression in the request, almost none of which are
     * ours.
     */
    public function test_the_backtrack_limit_is_left_as_it_was_found(): void
    {
        $before = ini_get('pcre.backtrack_limit');

        SafePattern::matches(self::CATASTROPHIC, str_repeat('a', 64).'!');

        $this->assertSame($before, ini_get('pcre.backtrack_limit'));
    }

    public function test_the_limit_is_restored_even_for_a_pattern_that_matches(): void
    {
        $before = ini_get('pcre.backtrack_limit');

        SafePattern::matches('#^/shop/#', '/shop/hats');

        $this->assertSame($before, ini_get('pcre.backtrack_limit'));
    }

    /**
     * A pattern a real site would write, against a path long enough to be
     * awkward: allowed, because the budget is about backtracking rather than
     * about length.
     */
    public function test_a_long_but_honest_path_is_still_matched(): void
    {
        $path = '/shop/'.str_repeat('category/', 30).'hats';

        $this->assertTrue(SafePattern::matches('#^/shop/#', $path));
    }
}
