<?php

declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Tests\Unit;

use CloudCatch\StatamicTranslator\Providers\MicrosoftDynamicDictionary;
use PHPUnit\Framework\TestCase;

/**
 * Glossary rules written into a request as Microsoft's inline dictionary.
 *
 * @covers \CloudCatch\StatamicTranslator\Providers\MicrosoftDynamicDictionary
 */
final class MicrosoftDynamicDictionaryTest extends TestCase
{
    private const CART = ['cart' => 'Warenkorb'];

    public function test_a_whole_word_is_wrapped_with_its_translation(): void
    {
        $this->assertSame(
            'View your <mstrans:dictionary translation="Warenkorb">cart</mstrans:dictionary> now',
            MicrosoftDynamicDictionary::apply('View your cart now', self::CART, false)
        );
    }

    public function test_matching_ignores_case_but_wraps_the_text_as_written(): void
    {
        $this->assertSame(
            '<mstrans:dictionary translation="Warenkorb">Cart</mstrans:dictionary> empty',
            MicrosoftDynamicDictionary::apply('Cart empty', self::CART, false)
        );
    }

    public function test_part_of_a_longer_word_is_not_a_term(): void
    {
        $this->assertSame('The cartel grew', MicrosoftDynamicDictionary::apply('The cartel grew', self::CART, false));
    }

    public function test_a_longer_term_wins_over_one_it_contains(): void
    {
        $out = MicrosoftDynamicDictionary::apply(
            'Acme Cloud by Acme',
            [
                'Acme' => 'ACME GmbH',
                'Acme Cloud' => 'ACME Wolke',
            ],
            false
        );

        $this->assertSame(
            '<mstrans:dictionary translation="ACME Wolke">Acme Cloud</mstrans:dictionary> by <mstrans:dictionary translation="ACME GmbH">Acme</mstrans:dictionary>',
            $out
        );
    }

    public function test_a_translation_with_quotes_is_a_safe_attribute(): void
    {
        $this->assertSame(
            '<mstrans:dictionary translation="&quot;Korb&quot; &amp; Co">cart</mstrans:dictionary>',
            MicrosoftDynamicDictionary::apply('cart', ['cart' => '"Korb" & Co'], false)
        );
    }

    public function test_a_term_that_keeps_itself_is_left_to_the_mask(): void
    {
        $this->assertSame('Acme rocks', MicrosoftDynamicDictionary::apply('Acme rocks', ['Acme' => 'Acme'], false));
    }

    public function test_in_html_mode_tags_and_attributes_are_not_written_into(): void
    {
        $out = MicrosoftDynamicDictionary::apply(
            'Your <a data-lt="0" title="cart">cart</a> is empty',
            self::CART,
            true
        );

        $this->assertSame(
            'Your <a data-lt="0" title="cart"><mstrans:dictionary translation="Warenkorb">cart</mstrans:dictionary></a> is empty',
            $out
        );
    }

    public function test_in_html_mode_an_entity_encoded_term_is_still_found(): void
    {
        $out = MicrosoftDynamicDictionary::apply(
            'Try Fish &amp; Chips today',
            ['Fish & Chips' => 'Fisch und Pommes'],
            true
        );

        $this->assertSame(
            'Try <mstrans:dictionary translation="Fisch und Pommes">Fish &amp; Chips</mstrans:dictionary> today',
            $out
        );
    }

    public function test_a_term_whose_edge_is_punctuation_needs_no_word_boundary(): void
    {
        $this->assertSame(
            'Use <mstrans:dictionary translation="Nr. 1">#1</mstrans:dictionary> today',
            MicrosoftDynamicDictionary::apply('Use #1 today', ['#1' => 'Nr. 1'], false)
        );
    }

    public function test_nothing_to_say_changes_nothing(): void
    {
        $this->assertSame('Hello', MicrosoftDynamicDictionary::apply('Hello', [], false));
        $this->assertSame('Hello', MicrosoftDynamicDictionary::apply('Hello', self::CART, false));
    }

    public function test_markup_an_engine_echoed_back_is_removed(): void
    {
        $this->assertSame(
            'Dein Warenkorb',
            MicrosoftDynamicDictionary::strip('Dein <mstrans:dictionary translation="Warenkorb">Warenkorb</mstrans:dictionary>')
        );
        $this->assertSame('Dein Warenkorb', MicrosoftDynamicDictionary::strip('Dein Warenkorb'));
    }
}
