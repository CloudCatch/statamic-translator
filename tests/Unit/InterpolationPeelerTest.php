<?php

declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Tests\Unit;

use CloudCatch\StatamicTranslator\Support\InterpolationPeeler;
use PHPUnit\Framework\TestCase;

/**
 * @covers \CloudCatch\StatamicTranslator\Support\InterpolationPeeler
 */
final class InterpolationPeelerTest extends TestCase
{
    private InterpolationPeeler $peeler;

    protected function setUp(): void
    {
        // `###` is WooCommerce's quantity token, contributed by its integration
        // through `translator_interpolation_tokens`; the peeler itself knows no
        // tokens until it is handed some.
        $this->peeler = new InterpolationPeeler(['###']);
    }

    public function test_straight_quotes_become_a_placeholder(): void
    {
        $peeled = $this->peeler->peel('"Test" has been added to your cart.');

        $this->assertSame('"%1$s" has been added to your cart.', $peeled['skeleton']);
        $this->assertSame(['Test'], $peeled['values']);
    }

    public function test_curly_quotes_become_a_placeholder(): void
    {
        $peeled = $this->peeler->peel('“Test” has been added to your cart.');

        $this->assertSame('“%1$s” has been added to your cart.', $peeled['skeleton']);
        $this->assertSame(['Test'], $peeled['values']);
    }

    public function test_html_entity_quotes_become_a_placeholder(): void
    {
        $peeled = $this->peeler->peel('&ldquo;Test&rdquo; has been added to your cart.');

        $this->assertSame('&ldquo;%1$s&rdquo; has been added to your cart.', $peeled['skeleton']);
        $this->assertSame(['Test'], $peeled['values']);
    }

    public function test_quot_entities_become_a_placeholder(): void
    {
        $peeled = $this->peeler->peel('Coupon &quot;XYZ&quot; does not exist.');

        $this->assertSame('Coupon &quot;%1$s&quot; does not exist.', $peeled['skeleton']);
        $this->assertSame(['XYZ'], $peeled['values']);
    }

    public function test_several_quoted_values_are_numbered(): void
    {
        $peeled = $this->peeler->peel('"Alpha" and "Beta" have been added to your cart.');

        $this->assertSame('"%1$s" and "%2$s" have been added to your cart.', $peeled['skeleton']);
        $this->assertSame(['Alpha', 'Beta'], $peeled['values']);
    }

    public function test_a_known_source_is_peeled_without_quotes(): void
    {
        $peeled = $this->peeler->peel('Widget has been added to your cart.', ['Widget']);

        $this->assertSame('%1$s has been added to your cart.', $peeled['skeleton']);
        $this->assertSame(['Widget'], $peeled['values']);
    }

    public function test_the_longest_known_source_wins(): void
    {
        $peeled = $this->peeler->peel(
            'Acme Cloud has been added to your cart.',
            ['Acme', 'Acme Cloud']
        );

        $this->assertSame('%1$s has been added to your cart.', $peeled['skeleton']);
        $this->assertSame(['Acme Cloud'], $peeled['values']);
    }

    public function test_an_apostrophe_in_dont_is_not_a_quote(): void
    {
        $this->assertNull($this->peeler->peel("I don't know this phrase."));
    }

    public function test_a_string_with_no_interpolation_is_left_alone(): void
    {
        $this->assertNull($this->peeler->peel('Add to cart'));
    }

    public function test_a_bare_quoted_name_is_not_a_template(): void
    {
        $this->assertNull($this->peeler->peel('"Test"'));
    }

    public function test_the_segment_itself_is_not_treated_as_a_known_source(): void
    {
        $text = 'Widget has been added to your cart.';

        $this->assertNull($this->peeler->peel($text, [$text]));
    }

    public function test_an_optional_label_is_not_the_required_label_interpolated(): void
    {
        $this->assertNull($this->peeler->peel('Email address (optional)', ['Email address']));
    }

    public function test_restore_puts_values_back(): void
    {
        $peeled = $this->peeler->peel('"Test" has been added to your cart.');

        $this->assertSame(
            '"Prueba" se ha añadido a tu carrito.',
            $this->peeler->restore('"%1$s" se ha añadido a tu carrito.', ['Prueba'])
        );
        $this->assertSame('"%1$s" has been added to your cart.', $peeled['skeleton']);
    }

    public function test_a_dropped_placeholder_fails_restore(): void
    {
        $this->assertNull($this->peeler->restore('se ha añadido a tu carrito.', ['Prueba']));
        $this->assertFalse($this->peeler->survived('se ha añadido a tu carrito.', ['Prueba']));
    }

    public function test_survived_is_true_when_every_placeholder_is_present(): void
    {
        $this->assertTrue($this->peeler->survived('"%1$s" y "%2$s"', ['A', 'B']));
    }

    public function test_quotes_inside_markup_markers_are_not_peeled(): void
    {
        $this->assertNull(
            $this->peeler->peel('Read our <a data-lt="0">pricing guide</a> today.')
        );
    }

    public function test_href_quotes_are_not_peeled(): void
    {
        $this->assertNull(
            $this->peeler->peel('Read our <a href="/pricing">pricing guide</a> today.')
        );
    }

    public function test_a_hash_quantity_token_becomes_a_placeholder(): void
    {
        $peeled = $this->peeler->peel('### in cart');

        $this->assertSame('%1$s in cart', $peeled['skeleton']);
        $this->assertSame(['###'], $peeled['values']);
    }

    public function test_a_hash_token_is_restored_for_javascript(): void
    {
        $peeled = $this->peeler->peel('### in cart');

        $this->assertSame(
            '### en el carrito',
            $this->peeler->restore('%1$s en el carrito', $peeled['values'])
        );
    }

    public function test_four_hashes_are_not_the_quantity_token(): void
    {
        $this->assertNull($this->peeler->peel('#### in cart'));
    }

    public function test_a_token_nobody_configured_is_not_peeled(): void
    {
        $this->assertNull((new InterpolationPeeler)->peel('### in cart'));
    }

    public function test_a_longer_token_wins_over_a_shorter_one_inside_it(): void
    {
        $peeled = (new InterpolationPeeler(['{qty}', '{qty}{unit}']))->peel('Add {qty}{unit} to cart');

        $this->assertSame('Add %1$s to cart', $peeled['skeleton']);
        $this->assertSame(['{qty}{unit}'], $peeled['values']);
    }

    public function test_a_leading_digit_is_not_peeled(): void
    {
        $this->assertNull($this->peeler->peel('1 in cart'));
    }

    public function test_a_numeric_coupon_code_is_peeled(): void
    {
        $peeled = $this->peeler->peel('Coupon "1231" cannot be applied because it does not exist.');

        $this->assertSame('Coupon "%1$s" cannot be applied because it does not exist.', $peeled['skeleton']);
        $this->assertSame(['1231'], $peeled['values']);
    }

    public function test_a_double_escaped_store_api_coupon_shares_the_quot_skeleton(): void
    {
        $peeled = $this->peeler->peel('Coupon &amp;quot;1231&amp;quot; cannot be applied because it does not exist.');

        $this->assertSame('Coupon &quot;%1$s&quot; cannot be applied because it does not exist.', $peeled['skeleton']);
        $this->assertSame(['1231'], $peeled['values']);
        $this->assertSame(
            'Coupon &quot;1231&quot; no puede aplicarse porque no existe.',
            $this->peeler->restore('Coupon &quot;%1$s&quot; no puede aplicarse porque no existe.', $peeled['values'])
        );
    }

    public function test_numeric_curly_quote_entities_share_the_curly_skeleton(): void
    {
        $peeled = $this->peeler->peel('&#8220;Test&#8221; is out of stock and cannot be purchased.');

        $this->assertSame('“%1$s” is out of stock and cannot be purchased.', $peeled['skeleton']);
        $this->assertSame(['Test'], $peeled['values']);
    }

    public function test_a_quoted_punctuation_mark_is_not_a_value(): void
    {
        $this->assertNull($this->peeler->peel('See item "—" for details.'));
    }

    public function test_an_unnumbered_sprintf_s_becomes_a_placeholder(): void
    {
        $peeled = $this->peeler->peel('Reduce quantity of %s');

        $this->assertSame('Reduce quantity of %1$s', $peeled['skeleton']);
        $this->assertSame(['%s'], $peeled['values']);
    }

    public function test_an_unnumbered_sprintf_d_is_restored(): void
    {
        $peeled = $this->peeler->peel('(items: %d)');

        $this->assertSame('(items: %1$s)', $peeled['skeleton']);
        $this->assertSame(
            '(artículos: %d)',
            $this->peeler->restore('(artículos: %1$s)', $peeled['values'])
        );
    }

    public function test_a_numbered_placeholder_is_not_peeled_again(): void
    {
        $this->assertNull($this->peeler->peel('Price is %1$s%2$s'));
    }

    public function test_an_observed_template_peels_an_unquoted_value(): void
    {
        $peeled = $this->peeler->peel(
            'Billing First name is a required field.',
            [],
            ['%s is a required field.']
        );

        $this->assertSame('%1$s is a required field.', $peeled['skeleton']);
        $this->assertSame(['Billing First name'], $peeled['values']);
        $this->assertSame(
            'Billing First name es un campo obligatorio.',
            $this->peeler->restore('%1$s es un campo obligatorio.', $peeled['values'])
        );
    }

    public function test_a_template_with_several_tokens_captures_each(): void
    {
        $peeled = $this->peeler->peel(
            'The provided email address (x@y.test) is not valid for ZZ',
            [],
            ['The provided email address (%s) is not valid for %s']
        );

        $this->assertSame('The provided email address (%1$s) is not valid for %2$s', $peeled['skeleton']);
        $this->assertSame(['x@y.test', 'ZZ'], $peeled['values']);
    }

    public function test_the_most_specific_template_wins(): void
    {
        $peeled = $this->peeler->peel(
            'Sorry, we do not ship orders to the provided country (ZZ)',
            [],
            [
                'Sorry, we do not ship orders to the provided country (%s)',
                'Sorry, %s',
            ]
        );

        $this->assertSame('Sorry, we do not ship orders to the provided country (%1$s)', $peeled['skeleton']);
    }

    public function test_a_template_does_not_swallow_a_quoted_placeholder(): void
    {
        // Quotes already isolated the value; the wider template would nest one
        // placeholder inside another.
        $peeled = $this->peeler->peel(
            '“Test” has been added to your cart.',
            [],
            ['%s has been added to your cart.']
        );

        $this->assertSame('“%1$s” has been added to your cart.', $peeled['skeleton']);
        $this->assertSame(['Test'], $peeled['values']);
    }

    public function test_a_template_with_no_words_of_its_own_matches_nothing(): void
    {
        $this->assertNull($this->peeler->peel('Bill, Smith', [], ['%s, %s']));
    }

    public function test_a_template_has_to_match_the_whole_sentence(): void
    {
        $this->assertNull(
            $this->peeler->peel('Note: Billing First name is a required field. Thanks.', [], ['%s is a required field.'])
        );
    }
}
