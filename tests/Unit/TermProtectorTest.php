<?php

declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Tests\Unit;

use CloudCatch\StatamicTranslator\Support\TermProtector;
use PHPUnit\Framework\TestCase;

/**
 * @covers \CloudCatch\StatamicTranslator\Support\TermProtector
 */
final class TermProtectorTest extends TestCase
{
    public function test_it_does_nothing_without_terms(): void
    {
        $protector = new TermProtector;

        $this->assertFalse($protector->isActive());
        $this->assertSame('Buy Acme Cloud', $protector->protect('Buy Acme Cloud'));
    }

    public function test_a_term_survives_a_round_trip(): void
    {
        $protector = new TermProtector(['Acme Cloud']);

        $protected = $protector->protect('Buy Acme Cloud today');

        $this->assertStringNotContainsString('Acme Cloud', $protected);
        $this->assertStringContainsString('__LT0__', $protected);

        // The provider translates around the token.
        $this->assertSame('Compra Acme Cloud hoy', $protector->restore(str_replace(['Buy', 'today'], ['Compra', 'hoy'], $protected)));
    }

    public function test_the_configured_spelling_wins_over_the_one_in_the_page(): void
    {
        $protector = new TermProtector(['Acme']);

        $this->assertSame('Acme', $protector->restore($protector->protect('ACME')));
        $this->assertSame('Acme', $protector->restore($protector->protect('acme')));
    }

    public function test_the_longest_matching_term_wins(): void
    {
        $protector = new TermProtector(['Acme', 'Acme Cloud']);

        $this->assertSame('Acme Cloud', $protector->restore($protector->protect('Acme Cloud')));
    }

    public function test_it_matches_whole_words_only(): void
    {
        $protector = new TermProtector(['Acme']);

        $this->assertSame('Acmetal is different', $protector->protect('Acmetal is different'));
    }

    public function test_terms_that_are_not_words_are_still_matched(): void
    {
        $protector = new TermProtector(['#acme', 'C++']);

        $round_trip = $protector->restore($protector->protect('Follow #acme and learn C++'));

        $this->assertSame('Follow #acme and learn C++', $round_trip);
    }

    public function test_a_provider_that_recases_the_token_is_tolerated(): void
    {
        $protector = new TermProtector(['Acme']);

        $this->assertSame('Compra Acme', $protector->restore('Compra __lt0__'));
    }

    public function test_several_occurrences_are_all_protected(): void
    {
        $protector = new TermProtector(['Acme']);

        $this->assertSame('Acme and Acme', $protector->restore($protector->protect('Acme and Acme')));
    }

    public function test_blank_and_duplicate_terms_are_ignored(): void
    {
        $protector = new TermProtector(['  ', '', 'Acme', 'Acme']);

        $this->assertTrue($protector->isActive());
        $this->assertSame('Acme', $protector->restore($protector->protect('Acme')));
    }
}
