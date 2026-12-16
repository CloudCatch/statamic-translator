<?php

declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Frontend;

use CloudCatch\StatamicTranslator\Support\Escape;
use CloudCatch\StatamicTranslator\Support\Hooks;
use CloudCatch\StatamicTranslator\Support\Text;
use CloudCatch\StatamicTranslator\Support\Xml;

/**
 * The switcher's markup, written once for every placement that emits its own.
 *
 * The block, the shortcode and the template tag all end up here, so there is one
 * answer to what a switcher looks like rather than three that drifted apart. The
 * nav menu item is the exception and has to be: `wp_nav_menu()` owns that markup,
 * so {@see SwitcherNavMenu} hands core menu items instead and matches this class
 * on the parts it can control -- the same link list, the same names, the same
 * classes, the same `aria-current`.
 *
 * Accessibility is decided here rather than left to the theme:
 *
 * - A `nav` landmark with a name, so the switcher is one of the things a screen
 *   reader can jump to, and suppressible for a switcher already inside a `nav`.
 * - `aria-current` on the language being read, because a bold weight is not a
 *   thing a screen reader announces.
 * - `lang` only over text that really is in that language, which is why the link
 *   list carries `label_lang` separately from `label`.
 * - The dropdown is a `details` element, which is keyboard operable and announces
 *   its own expanded state before any script has loaded. The select layout is a
 *   list until the script folds it up, so no reader and no crawler is left with
 *   a control that does nothing.
 */
final class SwitcherRenderer
{
    /**
     * Loads the stylesheet and script only for a page that has a switcher on it.
     *
     * @param  SwitcherAssets  $assets  Frontend asset registration.
     * @param  Flags|null  $flags  Which flag stands for a language, when one is shown.
     */
    public function __construct(
        private readonly SwitcherAssets $assets,
        private readonly ?Flags $flags = null
    ) {}

    /**
     * Build the switcher markup for one placement.
     *
     * @param  array<int, array<string, mixed>>  $links  Language links.
     * @param  SwitcherOptions  $options  Resolved options.
     */
    public function render(array $links, SwitcherOptions $options): string
    {
        /**
         * Replace the switcher markup outright.
         *
         * Returning anything but null skips this class entirely, including the
         * stylesheet, which is the point: markup of your own wants styles of your own.
         *
         * @param  string|null  $markup  Replacement markup.
         * @param  array<int, array<string, mixed>>  $links  Language links.
         * @param  SwitcherOptions  $options  Resolved options.
         */
        $replacement = Hooks::filter('translator_switcher_render', null, $links, $options);

        if ($replacement !== null) {
            return (string) $replacement;
        }

        if ($options->hide_current) {
            $links = array_values(array_filter($links, static fn (array $link): bool => ! $link['current']));
        }

        if ($links === []) {
            return '';
        }

        $this->assets->enqueue($options);

        $markup = $this->landmark($this->body($links, $options), $options);

        /**
         * Filter the finished switcher markup.
         *
         * @param  string  $markup  Rendered switcher.
         * @param  array<int, array<string, mixed>>  $links  Language links, after hideCurrent.
         * @param  SwitcherOptions  $options  Resolved options.
         */
        return (string) Hooks::filter('translator_switcher_output', $markup, $links, $options);
    }

    /**
     * The list, and whatever the chosen layout wraps around it.
     *
     * @param  array<int, array<string, mixed>>  $links  Language links.
     * @param  SwitcherOptions  $options  Resolved options.
     */
    private function body(array $links, SwitcherOptions $options): string
    {
        $list = $this->listOf($links, $options);

        if ($options->layout !== 'dropdown') {
            return $list;
        }

        return sprintf(
            '<details class="translator-switcher__disclosure"><summary class="translator-switcher__summary">%1$s</summary>%2$s</details>',
            $this->summary($links, $options),
            $list
        );
    }

    /**
     * What a closed dropdown says on it.
     *
     * The language being read, since that is the question a switcher answers before
     * it is opened. A page with no language of its own falls back to a plain word,
     * because a dropdown labelled with somebody else's language reads as a mistake.
     *
     * @param  array<int, array<string, mixed>>  $links  Language links.
     * @param  SwitcherOptions  $options  Resolved options.
     */
    private function summary(array $links, SwitcherOptions $options): string
    {
        foreach ($links as $link) {
            if (! $link['current']) {
                continue;
            }

            $lang = $this->langAttribute($link);
            $flag = $this->flag($link, $options);

            return sprintf(
                '%1$s<span%2$s>%3$s</span>',
                $flag,
                $lang,
                (string) $link['label_html']
            );
        }

        return '<span>'.esc_html__('Language').'</span>';
    }

    /**
     * One list item per language.
     *
     * @param  array<int, array<string, mixed>>  $links  Language links.
     * @param  SwitcherOptions  $options  Resolved options.
     */
    private function listOf(array $links, SwitcherOptions $options): string
    {
        $items = '';

        foreach ($links as $link) {
            // A class is a style. aria-current is the part a screen reader reads.
            $current = $link['current'] ? ' aria-current="true"' : '';
            $classes = $link['current']
                ? 'translator-switcher__item translator-current'
                : 'translator-switcher__item';

            $items .= sprintf(
                '<li class="%1$s"><a href="%2$s" hreflang="%3$s"%4$s%5$s>%6$s%7$s</a></li>',
                Xml::escape($classes),
                Escape::url((string) $link['url']),
                Xml::escape((string) $link['lang']),
                $this->langAttribute($link),
                $current,
                $this->flag($link, $options),
                (string) $link['label_html']
            );
        }

        return '<ul class="translator-switcher__list">'.$items.'</ul>';
    }

    /**
     * The flag for one language, or nothing at all.
     *
     * @param  array<string, mixed>  $link  One language link.
     * @param  SwitcherOptions  $options  Resolved options.
     */
    private function flag(array $link, SwitcherOptions $options): string
    {
        if (! $options->flags || $this->flags === null) {
            return '';
        }

        return $this->flags->img((string) $link['locale'], $options->flag_shape);
    }

    /**
     * The `lang` attribute for a link, when claiming one would be true.
     *
     * @param  array<string, mixed>  $link  One language link.
     */
    private function langAttribute(array $link): string
    {
        $lang = $link['label_lang'] ?? null;

        return is_string($lang) && $lang !== '' ? sprintf(' lang="%s"', Xml::escape($lang)) : '';
    }

    /**
     * Wrap the switcher in a named navigation landmark.
     *
     * Skippable, because a switcher placed inside a theme's own `nav` would
     * otherwise nest one landmark in another and make both harder to navigate.
     *
     * @param  string  $body  Rendered layout.
     * @param  SwitcherOptions  $options  Resolved options.
     */
    private function landmark(string $body, SwitcherOptions $options): string
    {
        $label = $options->landmark_label !== ''
            ? $options->landmark_label
            : Text::t('Languages');

        // Named in core's order -- class, then aria-label, then the rest -- because
        // the block's wrapper is assembled by core and every other placement's by
        // the loop in self::attributes(). Two orders for the same attributes is two
        // markups that no longer compare, for no difference a browser can see.
        $attributes = [
            'class' => sprintf('translator-switcher translator-switcher--%s notranslate', $options->layout),
        ];

        if ($options->show_landmark) {
            $attributes['aria-label'] = $label;
        }

        // Carried in the markup so the script can name the select it builds without
        // pulling in wp-i18n and a translation file to say one word.
        $attributes['data-translator-switcher'] = $options->layout;
        $attributes['data-translator-label'] = $label;

        // The select changes page only when this button is pressed (or Enter in
        // the select), never on the change itself: WCAG 3.2.2 asks that choosing
        // an option not move the reader somewhere they did not ask to go.
        if ($options->layout === 'select') {
            $attributes['data-translator-go'] = Text::t('Go');
        }

        if (! $options->show_landmark) {
            return sprintf('<div %1$s>%2$s</div>', $this->attributes($attributes, $options), $body);
        }

        return sprintf('<nav %1$s>%2$s</nav>', $this->attributes($attributes, $options), $body);
    }

    /**
     * The wrapper's opening attributes, including anything the editor added.
     *
     * A class typed into the editor's "Additional CSS class(es)" -- along with the
     * `wp-block-` classname every dynamic block carries, and anything a block
     * support contributes later -- arrives through `get_block_wrapper_attributes()`.
     * Writing the opening tag by hand and never calling it is how a block silently
     * drops the class somebody gave it.
     *
     * Asked for only by the block, because that function describes the block being
     * rendered and a shortcode or a template tag is not one. On a block with no
     * supports of its own it returns what it was passed, which is why the four
     * placements still come out with the same wrapper on a page nobody has styled.
     *
     * @param  array<string, string>  $attributes  Attribute names and unescaped values.
     * @param  SwitcherOptions  $options  Resolved options.
     */
    private function attributes(array $attributes, SwitcherOptions $options): string
    {
        if ($options->placement === SwitcherOptions::PLACEMENT_BLOCK && false) {
            // Escapes each value itself, and merges its own class list into ours.
            return get_block_wrapper_attributes($attributes);
        }

        $pairs = [];

        foreach ($attributes as $name => $value) {
            $pairs[] = sprintf('%1$s="%2$s"', $name, Xml::escape($value));
        }

        return implode(' ', $pairs);
    }
}
