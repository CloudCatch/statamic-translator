<?php

declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Tests\Unit;

use CloudCatch\StatamicTranslator\Providers\TranslationQa;
use PHPUnit\Framework\TestCase;

/**
 * @covers \CloudCatch\StatamicTranslator\Providers\TranslationQa
 */
final class TranslationQaTest extends TestCase
{
    private TranslationQa $qa;

    protected function setUp(): void
    {
        $this->qa = new TranslationQa;
    }

    public function test_a_sentence_handed_back_unchanged_is_a_passthrough(): void
    {
        $source = 'Orders placed before noon ship the same day.';

        $this->assertSame(TranslationQa::PASSTHROUGH, $this->qa->verdict($source, $source, 'en', 'es'));
    }

    public function test_a_short_string_handed_back_unchanged_is_kept(): void
    {
        // Names, codes and loanwords come back as they went, correctly.
        $this->assertNull($this->qa->verdict('Acme Cloud', 'Acme Cloud', 'en', 'es'));
        $this->assertNull($this->qa->verdict('OK', 'OK', 'en', 'de'));
        $this->assertNull($this->qa->verdict('Add to cart', 'Add to cart', 'en', 'de'));
    }

    public function test_a_regional_variant_may_come_back_unchanged(): void
    {
        $source = 'Orders placed before noon ship the same day.';

        $this->assertNull($this->qa->verdict($source, $source, 'en-US', 'en-GB'));
    }

    public function test_a_source_made_of_protected_tokens_is_kept_whatever_comes_back(): void
    {
        $this->assertNull($this->qa->verdict('__LT1__ __LT2__ __LTM1__', '__LT1__ __LT2__ __LTM1__', 'en', 'es'));
    }

    public function test_a_translation_that_collapsed_is_a_length_outlier(): void
    {
        $source = 'Orders placed before noon ship the same day, and everything else goes out the next morning.';

        $this->assertSame(TranslationQa::LENGTH, $this->qa->verdict($source, 'Pedidos.', 'en', 'es'));
    }

    public function test_a_translation_that_ballooned_is_a_length_outlier(): void
    {
        $source = 'Orders placed before noon ship the same day.';
        $text = str_repeat('Los pedidos realizados antes del mediodía se envían el mismo día. ', 4);

        $this->assertSame(TranslationQa::LENGTH, $this->qa->verdict($source, $text, 'en', 'es'));
    }

    public function test_an_ordinary_translation_passes(): void
    {
        $this->assertNull(
            $this->qa->verdict(
                'Orders placed before noon ship the same day.',
                'Los pedidos realizados antes del mediodía se envían el mismo día.',
                'en',
                'es'
            )
        );
    }

    public function test_a_short_source_has_no_proportion_to_check(): void
    {
        $this->assertNull($this->qa->verdict('Shop', 'Boutique en ligne', 'en', 'fr'));
        $this->assertNull($this->qa->verdict('Read our guide today', 'Lee', 'en', 'es'));
    }

    public function test_japanese_is_allowed_to_be_much_shorter(): void
    {
        $this->assertNull(
            $this->qa->verdict(
                'Orders placed before noon ship the same day, every day.',
                '正午前の注文は当日発送。',
                'en',
                'ja'
            )
        );
    }

    public function test_out_of_japanese_is_allowed_to_be_much_longer(): void
    {
        $this->assertNull(
            $this->qa->verdict(
                '正午前の注文は当日発送されます。',
                'Orders placed before noon are shipped on the same day they are received.',
                'ja',
                'en'
            )
        );
    }

    public function test_markup_and_tokens_do_not_count_towards_length(): void
    {
        $source = 'Read our <a data-lt="1">pricing guide</a> today, before the __LTM1__ offer ends.';
        $text = 'Lee nuestra <a data-lt="1">guía de precios</a> hoy, antes de que termine la oferta de __LTM1__.';

        $this->assertNull($this->qa->verdict($source, $text, 'en', 'es'));
    }
}
