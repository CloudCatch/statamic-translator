<?php

declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Tests\Unit;

use CloudCatch\StatamicTranslator\Support\CurrencyProtector;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * @covers \CloudCatch\StatamicTranslator\Support\CurrencyProtector
 */
final class CurrencyProtectorTest extends TestCase
{
    public function test_a_dollar_amount_comes_back_exactly_as_it_went_out(): void
    {
        $protector = new CurrencyProtector;

        $masked = $protector->protect('Only $13.50 per course');

        $this->assertSame('Only __LTM0__ per course', $masked);
        $this->assertSame('Seulement $13.50 par cours', $protector->restore('Seulement __LTM0__ par cours'));
    }

    public function test_several_amounts_keep_their_own_identities(): void
    {
        $protector = new CurrencyProtector;

        $masked = $protector->protect('Was $74.95, now $13.50');

        $this->assertSame('Was __LTM0__, now __LTM1__', $masked);
        $this->assertSame('Avant $74.95, maintenant $13.50', $protector->restore('Avant __LTM0__, maintenant __LTM1__'));
    }

    #[DataProvider('amounts')]
    public function test_amounts_written_in_different_ways_are_all_caught(string $text, string $expected): void
    {
        $protector = new CurrencyProtector;

        $this->assertSame($expected, $protector->protect($text));
    }

    /**
     * @return array<string, array{0:string, 1:string}>
     */
    public static function amounts(): array
    {
        return [
            'symbol first' => ['It costs $1,299.00 today', 'It costs __LTM0__ today'],
            'symbol spaced' => ['It costs $ 20 today', 'It costs __LTM0__ today'],
            'euro trailing' => ['It costs 13,50 € today', 'It costs __LTM0__ today'],
            'pound leading' => ['It costs £5 today', 'It costs __LTM0__ today'],
            'yen leading' => ['It costs ¥1,000 today', 'It costs __LTM0__ today'],
            'code trailing' => ['It costs 13.50 USD today', 'It costs __LTM0__ today'],
            'code leading' => ['It costs EUR 10.50 today', 'It costs __LTM0__ today'],
            'us prefix is kept' => ['It costs US$50 today', 'It costs US__LTM0__ today'],
            'billions' => ['$375B in services', '__LTM0__ in services'],
            'millions decimal' => ['Raised $1.2M so far', 'Raised __LTM0__ so far'],
            'thousands lower' => ['Only $500k left', 'Only __LTM0__ left'],
            'bn suffix' => ['Worth €2bn a year', 'Worth __LTM0__ a year'],
            'code and suffix' => ['About USD 500K', 'About __LTM0__'],
            'suffix then code' => ['About 500K USD', 'About __LTM0__'],
            'suffix then euro' => ['About 375B €', 'About __LTM0__'],
            'symbol in marker' => ['<sup data-lt="0">$</sup>375B in services', '__LTM0__ in services'],
            'marker mid-text' => ['Over <sup data-lt="3">$</sup>1.2M raised', 'Over __LTM0__ raised'],
            'marker and space' => ['<span data-lt="0"> $ </span> 20 today', '__LTM0__ today'],
        ];
    }

    public function test_a_letter_that_starts_a_word_is_not_a_magnitude(): void
    {
        $protector = new CurrencyProtector;

        $this->assertSame('Get __LTM0__Beta access and __LTM1__ Tickets', $protector->protect('Get $5Beta access and $5 Tickets'));
    }

    public function test_a_marker_that_does_not_close_around_the_symbol_is_not_part_of_the_amount(): void
    {
        $protector = new CurrencyProtector;

        // The marker wraps more than the symbol, so only the money inside it is masked
        // and both ends of the marker stay where the provider can see them.
        $this->assertSame(
            '<em data-lt="0">__LTM0__ off</em> today',
            $protector->protect('<em data-lt="0">$5 off</em> today')
        );
    }

    public function test_a_symbol_in_a_marker_comes_back_with_its_marker(): void
    {
        $protector = new CurrencyProtector;

        $protector->protect('<sup data-lt="0">$</sup>375B in services comes from reefs');

        $this->assertTrue($protector->survived('__LTM0__ en servicios proviene de los arrecifes'));
        $this->assertSame(
            '<sup data-lt="0">$</sup>375B en servicios proviene de los arrecifes',
            $protector->restore('__LTM0__ en servicios proviene de los arrecifes')
        );
    }

    public function test_a_sentence_full_stop_is_not_swallowed_by_the_amount(): void
    {
        $protector = new CurrencyProtector;

        // The provider needs the sentence to still end, so the period stays outside.
        $this->assertSame('The fee is __LTM0__.', $protector->protect('The fee is $13.50.'));
    }

    public function test_text_without_money_is_left_completely_alone(): void
    {
        $protector = new CurrencyProtector;

        $this->assertSame('Add to cart', $protector->protect('Add to cart'));
        $this->assertFalse($protector->isActive());

        // Bare numbers are not money and providers may legitimately reformat them.
        $this->assertSame('Chapter 3, page 1,200', $protector->protect('Chapter 3, page 1,200'));
        $this->assertFalse($protector->isActive());
    }

    public function test_a_provider_that_loses_a_token_is_detected(): void
    {
        $protector = new CurrencyProtector;
        $protector->protect('Only $13.50');

        $this->assertTrue($protector->survived('Seulement __LTM0__'));
        $this->assertTrue($protector->survived('Seulement __ltm0__'), 'Case changes alone are not a lost token.');
        $this->assertFalse($protector->survived('Seulement 13,50 €'));
    }

    public function test_protecting_a_second_segment_forgets_the_first(): void
    {
        $protector = new CurrencyProtector;

        $protector->protect('Only $13.50');
        $this->assertSame('Only __LTM0__', $protector->protect('Only $74.95'));
        $this->assertSame('Only $74.95', $protector->restore('Only __LTM0__'));
    }

    public function test_a_sprintf_placeholder_is_not_money(): void
    {
        $protector = new CurrencyProtector;

        $this->assertSame('"%1$s" has been added to your cart.', $protector->protect('"%1$s" has been added to your cart.'));
        $this->assertFalse($protector->isActive());
    }

    public function test_a_dollar_sign_in_the_amount_is_not_read_as_a_backreference(): void
    {
        $protector = new CurrencyProtector;
        $protector->protect('Pay $1');

        // preg_replace treats $1 in a replacement as a capture group; it must not here.
        $this->assertSame('Payez $1', $protector->restore('Payez __LTM0__'));
    }
}
