<?php
declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Frontend;

use CloudCatch\StatamicTranslator\Language\LanguageConfigRepository;
use CloudCatch\StatamicTranslator\Support\Escape;
use CloudCatch\StatamicTranslator\Support\Hooks;

/**
 * The switcher a site gets without placing anything: a corner of every page.
 *
 * It is a placement, not a second switcher. The links, options, markup and assets
 * all come from the classes every other placement uses; what lives here is where
 * it sits and whether it should be there at all.
 */
final class FloatingSwitcher
{
    /** @var string[] */
    public const POSITIONS = ['bottom_right', 'bottom_left', 'top_right', 'top_left'];

    /**
     * Shapes worth having in a corner.
     *
     * `select` is missing on purpose: the script folds a list into a `<select>`, and a bare
     * select floating over a page reads as part of the page's own form.
     *
     * @var string[]
     */
    public const LAYOUTS = ['dropdown', 'list'];

    public function __construct(
        private readonly Switcher $switcher,
        private readonly LanguageConfigRepository $config
    ) {
    }

    /**
     * The corner switcher's markup, or an empty string when it should not appear.
     *
     * Asked after the page rendered, which is the only moment the answer to "did the page
     * already offer the languages itself?" is known.
     */
    public function markup(): string
    {
        $config = $this->config->all();

        if (empty($config['switcher_floating'])) {
            return '';
        }

        if (! Hooks::filter('translator_floating_switcher', true)) {
            return '';
        }

        if (! empty($config['switcher_floating_only_when_alone']) && $this->switcher->hasRendered()) {
            return '';
        }

        $switcher = $this->switcher->floating([
            'layout'       => (string) $config['switcher_floating_layout'],
            'showLandmark' => true,
        ]);

        if ($switcher === '') {
            return '';
        }

        return sprintf(
            '<div class="%1$s" style="%2$s">%3$s</div>',
            Escape::attr($this->classes($config)),
            Escape::attr($this->offset($config)),
            $switcher
        );
    }

    /**
     * The wrapper's classes: the corner, and whether phones get it.
     *
     * @param array<string, mixed> $config
     */
    private function classes(array $config): string
    {
        $position = (string) $config['switcher_floating_position'];
        $classes  = ['translator-floating', 'translator-floating--' . str_replace('_', '-', $position)];

        if (empty($config['switcher_floating_on_mobile'])) {
            $classes[] = 'translator-floating--desktop';
        }

        return implode(' ', $classes);
    }

    /**
     * How far from the edges it sits, as a custom property the stylesheet reads.
     *
     * @param array<string, mixed> $config
     */
    private function offset(array $config): string
    {
        return sprintf('--translator-floating-offset:%dpx', (int) $config['switcher_floating_offset']);
    }
}
