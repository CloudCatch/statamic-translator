<?php

declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Frontend;

use CloudCatch\StatamicTranslator\Language\LanguageConfigRepository;
use CloudCatch\StatamicTranslator\Support\Hooks;
use CloudCatch\StatamicTranslator\Support\Locales;
use CloudCatch\StatamicTranslator\Support\Text;

/**
 * The one description of what a language switcher can be told to do.
 *
 * A switcher reaches a page four ways -- a block, a shortcode, a nav menu item and
 * a template tag -- and each used to decide for itself what it accepted. That is
 * how the nav menu ended up with a dropdown the block had never heard of. So the
 * options live here once, in the shape WordPress wants for block attributes, and
 * every placement is handed the same vocabulary: the block gets inspector controls
 * generated from it, the shortcode gets its attribute defaults from it, the menu
 * item renders its fields from it, and the Settings screen edits the defaults the
 * rest inherit. Adding an option means editing {@see self::FIELDS}, and adding one
 * with a site-wide default means naming it in
 * {@see LanguageConfigRepository::DEFAULTS} too, which
 * is the only thing here a constant cannot work out for itself.
 */
final class SwitcherOptions
{
    public const PLACEMENT_BLOCK = 'block';

    public const PLACEMENT_SHORTCODE = 'shortcode';

    public const PLACEMENT_NAV_MENU = 'nav_menu';

    public const PLACEMENT_TEMPLATE = 'template_tag';

    public const PLACEMENT_FLOATING = 'floating';

    /**
     * Shapes a switcher can take.
     *
     * `select` is not a separate rendering: it is a `list` that the frontend script
     * folds into a `<select>`, so a reader without JavaScript keeps the links and a
     * crawler always sees them.
     *
     * @var string[]
     */
    public const LAYOUTS = ['list', 'dropdown', 'select'];

    /**
     * The value meaning "whatever the site was set to".
     */
    public const INHERIT = 'inherit';

    /**
     * What a tri-state option says when it is not inheriting.
     */
    public const ON = 'on';

    public const OFF = 'off';

    /**
     * Every option, and everything each placement needs to know about it.
     *
     * `setting` names the site-wide default this option falls back to, and
     * `setting_default` is what that setting holds on a site nobody has configured;
     * both are null when the option only makes sense per placement. `shortcode` is
     * the snake_case spelling a shortcode attribute uses, because `labelStyle=` in a
     * shortcode would be out of place next to WordPress's own.
     *
     * The two enums are spread from the vocabularies that have to render them --
     * this class's own layouts, and the naming styles {@see Locales} can produce --
     * plus "inherit", which is a thing to say about an option rather than a value it
     * can hold. Writing them out again is how you get a choice offered in the
     * inspector that silently becomes the default when somebody picks it.
     *
     * @var array<string, array<string, mixed>>
     */
    private const FIELDS = [
        'layout' => [
            'type' => 'string',
            'enum' => [self::INHERIT, ...self::LAYOUTS],
            'default' => self::INHERIT,
            'setting' => 'switcher_layout',
            'setting_default' => 'list',
            'shortcode' => 'layout',
        ],
        'labelStyle' => [
            'type' => 'string',
            'enum' => [self::INHERIT, ...Locales::LABEL_STYLES],
            'default' => self::INHERIT,
            'setting' => 'switcher_labels',
            'setting_default' => 'native',
            'shortcode' => 'labels',
        ],
        'hideCurrent' => [
            'type' => 'boolean',
            'default' => false,
            'setting' => null,
            'setting_default' => null,
            'shortcode' => 'hide_current',
        ],
        'showLandmark' => [
            'type' => 'boolean',
            'default' => true,
            'setting' => null,
            'setting_default' => null,
            'shortcode' => 'landmark',
        ],
        'landmarkLabel' => [
            'type' => 'string',
            'default' => '',
            'setting' => null,
            'setting_default' => null,
            'shortcode' => 'landmark_label',
        ],
        'flags' => [
            // A tri-state rather than a boolean, for the same reason layout is: a
            // placement that never mentioned flags has not asked for them to be off.
            'type' => 'string',
            'enum' => [self::INHERIT, self::ON, self::OFF],
            'default' => self::INHERIT,
            'setting' => 'switcher_flags',
            'setting_default' => self::OFF,
            'shortcode' => 'flags',
        ],
        'flagShape' => [
            'type' => 'string',
            'enum' => [self::INHERIT, ...Flags::SHAPES],
            'default' => self::INHERIT,
            'setting' => 'switcher_flag_shape',
            'setting_default' => 'rectangle',
            'shortcode' => 'flag_shape',
        ],
    ];

    /**
     * The resolved options, with nothing left saying "inherit".
     *
     * @param  string  $layout  One of {@see self::LAYOUTS}.
     * @param  string  $label_style  One of {@see Locales::LABEL_STYLES}.
     * @param  bool  $hide_current  Whether to omit the language being read.
     * @param  bool  $show_landmark  Whether to wrap the list in a `nav` element.
     * @param  string  $landmark_label  Accessible name for that element, empty for the default.
     * @param  string  $placement  Which placement asked, for filters to branch on.
     * @param  bool  $flags  Whether to show a flag beside each language.
     * @param  string  $flag_shape  One of {@see Flags::SHAPES}.
     */
    private function __construct(
        public readonly string $layout,
        public readonly string $label_style,
        public readonly bool $hide_current,
        public readonly bool $show_landmark,
        public readonly string $landmark_label,
        public readonly string $placement,
        public readonly bool $flags = false,
        public readonly string $flag_shape = 'rectangle'
    ) {}

    /**
     * The options as block attributes, which is where the inspector controls come from.
     *
     * WordPress generates a control per attribute for a PHP-registered block, so
     * the editor UI is this array and there is no editor script to keep in step.
     * Only keys WordPress understands are passed through; the rest of a field's
     * definition is for the other placements.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function schema(): array
    {
        $labels = self::labels();
        $schema = [];

        foreach (self::FIELDS as $name => $field) {
            $attribute = [
                'label' => $labels[$name],
                'type' => $field['type'],
                'default' => $field['default'],
            ];

            if (isset($field['enum'])) {
                $attribute['enum'] = $field['enum'];
            }

            $schema[$name] = $attribute;
        }

        return $schema;
    }

    /**
     * What each option is called where a human has to choose it.
     *
     * Kept out of {@see self::FIELDS} because a constant cannot call `\CloudCatch\StatamicTranslator\Support\Text::t()`, and
     * these have to reach the editor in the site's language.
     *
     * @return array<string, string>
     */
    public static function labels(): array
    {
        return [
            'layout' => Text::t('Layout'),
            'labelStyle' => Text::t('Language names'),
            'hideCurrent' => Text::t('Hide the language being read'),
            'showLandmark' => Text::t('Wrap in a navigation landmark'),
            'landmarkLabel' => Text::t('Name for that landmark'),
            'flags' => Text::t('Flags'),
            'flagShape' => Text::t('Flag shape'),
        ];
    }

    /**
     * The field definitions, for a placement that renders its own inputs.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function fields(): array
    {
        return self::FIELDS;
    }

    /**
     * The site-wide settings these options fall back to, as stored defaults.
     *
     * The Settings screen offers the same choices minus "inherit", since there is
     * nothing above a site setting for it to inherit from.
     *
     * @return array<string, string>
     */
    public static function settingDefaults(): array
    {
        $defaults = [];

        foreach (self::FIELDS as $field) {
            if (is_string($field['setting'])) {
                $defaults[$field['setting']] = (string) $field['setting_default'];
            }
        }

        return $defaults;
    }

    /**
     * The values each site-wide setting will accept.
     *
     * @return array<string, string[]>
     */
    public static function settingChoices(): array
    {
        $choices = [];

        foreach (self::FIELDS as $field) {
            $enum = $field['enum'] ?? null;

            if (! is_string($field['setting']) || $enum === null) {
                continue;
            }

            $choices[$field['setting']] = array_values(
                array_diff((array) $enum, [self::INHERIT])
            );
        }

        return $choices;
    }

    /**
     * The attribute names a shortcode accepts, mapped to their "unset" value.
     *
     * @return array<string, mixed>
     */
    public static function shortcodeDefaults(): array
    {
        $defaults = [];

        foreach (self::FIELDS as $field) {
            // Null, not the field default, so an attribute the author did not write
            // is distinguishable from one they wrote to the same value as the default.
            $defaults[(string) $field['shortcode']] = null;
        }

        return $defaults;
    }

    /**
     * Translate shortcode attributes into the option names everything else uses.
     *
     * @param  array<string, mixed>  $atts  Shortcode attributes.
     * @return array<string, mixed>
     */
    public static function fromShortcode(array $atts): array
    {
        $overrides = [];

        foreach (self::FIELDS as $name => $field) {
            $written = $atts[(string) $field['shortcode']] ?? null;

            if ($written !== null) {
                $overrides[$name] = $written;
            }
        }

        return $overrides;
    }

    /**
     * Settle every option, with a placement's overrides on top of the site defaults.
     *
     * @param  array<string, mixed>  $overrides  Whatever this placement was configured with.
     * @param  string  $placement  One of the PLACEMENT_* constants.
     * @param  array<string, mixed>  $config  The plugin's saved settings.
     */
    public static function resolve(array $overrides, string $placement, array $config = []): self
    {
        $values = [];

        foreach (self::FIELDS as $name => $field) {
            $value = $overrides[$name] ?? null;

            // An option left alone, set to "inherit", or emptied out by a form that
            // submits blanks all mean the same thing: defer to the site.
            $unset = $value === null
                || $value === self::INHERIT
                || ($value === '' && $field['default'] === self::INHERIT);

            if ($unset) {
                $value = self::inherited($field, $config);
            }

            $values[$name] = self::cast($value, $field);
        }

        /**
         * Filter a switcher's options once the placement and the site have both spoken.
         *
         * @param  array<string, mixed>  $values  Resolved options, keyed as in the block schema.
         * @param  string  $placement  Which placement is rendering.
         * @param  array<string, mixed>  $overrides  What that placement was configured with.
         */
        $values = (array) Hooks::filter('translator_switcher_options', $values, $placement, $overrides);

        $flags = self::oneOf((string) ($values['flags'] ?? ''), [self::ON, self::OFF], self::fallback('flags'));

        return new self(
            self::oneOf((string) ($values['layout'] ?? ''), self::LAYOUTS, self::fallback('layout')),
            self::oneOf((string) ($values['labelStyle'] ?? ''), Locales::LABEL_STYLES, self::fallback('labelStyle')),
            (bool) ($values['hideCurrent'] ?? false),
            (bool) ($values['showLandmark'] ?? true),
            trim((string) ($values['landmarkLabel'] ?? '')),
            $placement,
            $flags === self::ON,
            self::oneOf((string) ($values['flagShape'] ?? ''), Flags::SHAPES, self::fallback('flagShape'))
        );
    }

    /**
     * What a field falls back to when the placement did not say.
     *
     * @param  array<string, mixed>  $field  Field definition.
     * @param  array<string, mixed>  $config  The plugin's saved settings.
     * @return mixed
     */
    private static function inherited(array $field, array $config)
    {
        $setting = $field['setting'];

        if (! is_string($setting)) {
            return $field['default'];
        }

        return $config[$setting] ?? $field['setting_default'] ?? $field['default'];
    }

    /**
     * What an option settles on when it was handed a value it does not have.
     *
     * The site-wide default, because a placement that named an unrecognized layout
     * has said nothing this class can act on, and a placement that says nothing
     * gets the site's answer.
     *
     * @param  string  $name  Option name, as keyed in {@see self::FIELDS}.
     */
    private static function fallback(string $name): string
    {
        return (string) self::FIELDS[$name]['setting_default'];
    }

    /**
     * Coerce a value written by a human into the type the field declares.
     *
     * A shortcode attribute and a checkbox both arrive as strings, so "1", "true"
     * and "yes" all have to mean the same thing as a real boolean.
     *
     * @param  mixed  $value  Submitted value.
     * @param  array<string, mixed>  $field  Field definition.
     * @return mixed
     */
    private static function cast($value, array $field)
    {
        if ($field['type'] === 'boolean') {
            if (is_bool($value)) {
                return $value;
            }

            return filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) !== null
                ? filter_var($value, FILTER_VALIDATE_BOOLEAN)
                : (bool) $field['default'];
        }

        return is_scalar($value) ? (string) $value : (string) $field['default'];
    }

    /**
     * A value from a known set, or the fallback when it is not one of them.
     *
     * @param  string  $value  Candidate.
     * @param  string[]  $allowed  Permitted values.
     * @param  string  $fallback  Value to use otherwise.
     */
    private static function oneOf(string $value, array $allowed, string $fallback): string
    {
        return in_array($value, $allowed, true) ? $value : $fallback;
    }
}
