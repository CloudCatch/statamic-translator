<?php

declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Tests\Unit;

use CloudCatch\StatamicTranslator\Frontend\SwitcherOptions;
use CloudCatch\StatamicTranslator\Language\LanguageConfigRepository;
use CloudCatch\StatamicTranslator\Support\Locales;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * @covers \CloudCatch\StatamicTranslator\Frontend\SwitcherOptions
 */
final class SwitcherOptionsTest extends TestCase
{
    public function test_a_placement_that_says_nothing_gets_the_shipped_defaults(): void
    {
        $options = SwitcherOptions::resolve([], SwitcherOptions::PLACEMENT_BLOCK);

        $this->assertSame('list', $options->layout);
        $this->assertSame('native', $options->label_style);
        $this->assertFalse($options->hide_current);
        $this->assertTrue($options->show_landmark);
        $this->assertSame('', $options->landmark_label);
    }

    public function test_a_placement_that_says_nothing_falls_through_to_the_site(): void
    {
        $options = SwitcherOptions::resolve(
            [],
            SwitcherOptions::PLACEMENT_BLOCK,
            [
                'switcher_layout' => 'dropdown',
                'switcher_labels' => 'english',
            ]
        );

        $this->assertSame('dropdown', $options->layout);
        $this->assertSame('english', $options->label_style);
    }

    public function test_a_placement_outranks_the_site(): void
    {
        $options = SwitcherOptions::resolve(
            ['layout' => 'list'],
            SwitcherOptions::PLACEMENT_BLOCK,
            ['switcher_layout' => 'dropdown']
        );

        $this->assertSame('list', $options->layout);
    }

    public function test_saying_inherit_out_loud_is_the_same_as_saying_nothing(): void
    {
        $options = SwitcherOptions::resolve(
            ['layout' => SwitcherOptions::INHERIT],
            SwitcherOptions::PLACEMENT_BLOCK,
            ['switcher_layout' => 'select']
        );

        $this->assertSame('select', $options->layout);
    }

    /**
     * A form posts an empty string for a field left alone, and an option nobody
     * chose should defer rather than fall to the bottom of the enum.
     */
    public function test_an_empty_choice_defers_to_the_site(): void
    {
        $options = SwitcherOptions::resolve(
            ['labelStyle' => ''],
            SwitcherOptions::PLACEMENT_NAV_MENU,
            ['switcher_labels' => 'code']
        );

        $this->assertSame('code', $options->label_style);
    }

    public function test_a_value_no_placement_could_render_is_refused(): void
    {
        $options = SwitcherOptions::resolve(
            [
                'layout' => 'carousel',
                'labelStyle' => 'emoji',
            ],
            SwitcherOptions::PLACEMENT_SHORTCODE
        );

        $this->assertSame('list', $options->layout);
        $this->assertSame('native', $options->label_style);
    }

    /**
     * A shortcode attribute and a checkbox both arrive as strings, and a site
     * owner writing hide_current="yes" means the same thing as one writing "1".
     */
    public function test_the_ways_a_human_writes_yes_all_mean_yes(): void
    {
        foreach (['1', 'true', 'yes', 'on'] as $written) {
            $options = SwitcherOptions::resolve(
                ['hideCurrent' => $written],
                SwitcherOptions::PLACEMENT_SHORTCODE
            );

            $this->assertTrue($options->hide_current, "Failed for \"$written\".");
        }

        $this->assertTrue(
            SwitcherOptions::resolve(
                ['hideCurrent' => true],
                SwitcherOptions::PLACEMENT_BLOCK
            )->hide_current,
            'A block attribute arrives as a real boolean.'
        );
    }

    public function test_the_ways_a_human_writes_no_all_mean_no(): void
    {
        foreach (['0', 'false', 'no', 'off'] as $written) {
            $options = SwitcherOptions::resolve(
                ['showLandmark' => $written],
                SwitcherOptions::PLACEMENT_SHORTCODE
            );

            $this->assertFalse($options->show_landmark, "Failed for \"$written\".");
        }

        $this->assertFalse(
            SwitcherOptions::resolve(
                ['showLandmark' => false],
                SwitcherOptions::PLACEMENT_BLOCK
            )->show_landmark,
            'A block attribute arrives as a real boolean.'
        );
    }

    public function test_nonsense_where_a_boolean_belongs_keeps_the_default(): void
    {
        $options = SwitcherOptions::resolve(
            ['showLandmark' => 'perhaps'],
            SwitcherOptions::PLACEMENT_SHORTCODE
        );

        $this->assertTrue($options->show_landmark);
    }

    public function test_a_placement_says_who_it_is_so_a_filter_can_tell(): void
    {
        $this->assertSame(
            SwitcherOptions::PLACEMENT_NAV_MENU,
            SwitcherOptions::resolve([], SwitcherOptions::PLACEMENT_NAV_MENU)->placement
        );
    }

    /* The shortcode's spelling --------------------------------------------- */

    public function test_a_shortcode_writes_its_attributes_the_way_wordpress_does(): void
    {
        $this->assertSame(
            ['layout', 'labels', 'hide_current', 'landmark', 'landmark_label', 'flags', 'flag_shape'],
            array_keys(SwitcherOptions::shortcodeDefaults()),
            'labelStyle= would look out of place next to WordPress\'s own attributes.'
        );
    }

    public function test_an_attribute_nobody_wrote_is_not_an_override(): void
    {
        $atts = SwitcherOptions::shortcodeDefaults();

        $this->assertSame([], SwitcherOptions::fromShortcode($atts));
    }

    public function test_an_attribute_somebody_wrote_becomes_one(): void
    {
        $atts = SwitcherOptions::shortcodeDefaults();
        $atts['labels'] = 'code';

        $this->assertSame(['labelStyle' => 'code'], SwitcherOptions::fromShortcode($atts));
    }

    /* The one description everything else reads ---------------------------- */

    public function test_the_block_schema_is_something_wordpress_can_generate_controls_from(): void
    {
        foreach (SwitcherOptions::schema() as $name => $attribute) {
            $this->assertArrayHasKey('type', $attribute, "$name has no type.");
            $this->assertArrayHasKey('default', $attribute, "$name has no default.");
            $this->assertArrayHasKey('label', $attribute, "$name would be labelled with its own variable name.");

            $this->assertContains(
                $attribute['type'],
                ['string', 'boolean', 'integer', 'number'],
                "$name is a type the editor cannot generate a control for."
            );
        }
    }

    public function test_the_naming_styles_are_the_ones_locales_can_actually_produce(): void
    {
        $schema = SwitcherOptions::schema();

        $this->assertSame(
            array_merge([SwitcherOptions::INHERIT], Locales::LABEL_STYLES),
            $schema['labelStyle']['enum'],
            'A style offered here that Locales does not know would silently become the default.'
        );
    }

    public function test_the_layouts_are_the_ones_the_renderer_can_actually_produce(): void
    {
        $schema = SwitcherOptions::schema();

        $this->assertSame(
            array_merge([SwitcherOptions::INHERIT], SwitcherOptions::LAYOUTS),
            $schema['layout']['enum']
        );
    }

    /**
     * A site setting has nothing above it to inherit from, so the choices it
     * offers are the placement's choices minus that one.
     */
    public function test_the_site_settings_offer_no_inherit(): void
    {
        foreach (SwitcherOptions::settingChoices() as $setting => $choices) {
            $this->assertNotContains(SwitcherOptions::INHERIT, $choices, "$setting offers a meaningless choice.");
        }
    }

    /**
     * Two places name a default because a PHP constant cannot call a method, so
     * the one thing that can be checked is that they still agree.
     */
    public function test_the_switcher_and_the_settings_store_agree_on_the_defaults(): void
    {
        $stored = (new ReflectionClass(LanguageConfigRepository::class))->getConstant('DEFAULTS');

        foreach (SwitcherOptions::settingDefaults() as $setting => $default) {
            $this->assertArrayHasKey($setting, $stored, "$setting is not a setting the plugin saves.");
            $this->assertSame($default, $stored[$setting], "$setting defaults to two different things.");
        }
    }

    public function test_every_default_the_settings_store_holds_is_one_the_switcher_accepts(): void
    {
        $stored = (new ReflectionClass(LanguageConfigRepository::class))->getConstant('DEFAULTS');

        foreach (SwitcherOptions::settingChoices() as $setting => $choices) {
            $this->assertContains($stored[$setting], $choices, "$setting defaults to something unrenderable.");
        }
    }
}
