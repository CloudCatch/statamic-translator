<?php
declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Tags;

use CloudCatch\StatamicTranslator\Frontend\Switcher;
use CloudCatch\StatamicTranslator\Language\LanguageConfigRepository;
use CloudCatch\StatamicTranslator\Support\Locales;
use CloudCatch\StatamicTranslator\Support\RequestContext;
use Statamic\Tags\Tags;

/**
 * Antlers access to the language switcher and the current language.
 *
 *   {{ translator:switcher }}                         The switcher, as the site is set up.
 *   {{ translator:switcher layout="dropdown" }}       With options for this placement.
 *   {{ translator:links }}...{{ /translator:links }}   Loop over the languages yourself.
 *   {{ translator:locale }}  {{ translator:lang }}     The language being read.
 *   {{ translator:dir }}                              ltr or rtl.
 *   {{ translator:url locale="es" }}                  This page in another language.
 *   {{ translator:auto }}...{{ /translator:auto }}     Template text to translate even on a hand-written page.
 */
class Translator extends Tags
{
    protected static $handle = 'translator';

    /**
     * {{ translator:switcher }}
     */
    public function switcher(): string
    {
        return app(Switcher::class)->template($this->overrides());
    }

    /**
     * {{ translator:auto }}...{{ /translator:auto }}
     *
     * Marks template text that should be machine-translated on a page that is otherwise written by hand.
     * Anywhere else it is a no-op.
     */
    public function auto(): string
    {
        $content = (string) $this->parse();

        // Only a hand-written page has anything to translate: every other page is translated whole or not at all.
        if (! app(RequestContext::class)->isHandwritten()) {
            return $content;
        }

        return \CloudCatch\StatamicTranslator\HTML\AutoRegions::OPEN . $content . \CloudCatch\StatamicTranslator\HTML\AutoRegions::CLOSE;
    }

    /**
     * {{ translator:links }}
     *
     * @return array<int, array<string, mixed>>
     */
    public function links(): array
    {
        $links = app(Switcher::class)->links($this->params->get('labels'));

        if ($this->params->bool('hide_current', false)) {
            $links = array_values(array_filter($links, static fn (array $link): bool => ! $link['current']));
        }

        return $links;
    }

    /**
     * {{ translator:locale }}: the language code being read, such as `es`.
     */
    public function locale(): string
    {
        return app(RequestContext::class)->current();
    }

    /**
     * {{ translator:lang }}: the same language as a BCP 47 tag for `lang="..."`.
     */
    public function lang(): string
    {
        return Locales::bcp47(app(RequestContext::class)->current());
    }

    /**
     * {{ translator:dir }}
     */
    public function dir(): string
    {
        return Locales::direction(app(RequestContext::class)->current());
    }

    /**
     * {{ translator:source }}: the language the site is written in.
     */
    public function source(): string
    {
        return app(LanguageConfigRepository::class)->source();
    }

    /**
     * {{ translator:is_translated }}
     */
    public function isTranslated(): bool
    {
        return app(RequestContext::class)->isTranslated();
    }

    /**
     * {{ translator:url locale="es" }}
     */
    public function url(): string
    {
        $wanted = (string) $this->params->get('locale', '');

        foreach (app(Switcher::class)->links('code') as $link) {
            if ($link['locale'] === $wanted) {
                return $link['url'];
            }
        }

        return '';
    }

    /**
     * Options a template chose to set, in the vocabulary of the Blade component and the settings.
     *
     * @return array<string, mixed>
     */
    private function overrides(): array
    {
        $map = [
            'layout'         => 'layout',
            'labels'         => 'labelStyle',
            'flags'          => 'flags',
            'flag_shape'     => 'flagShape',
            'hide_current'   => 'hideCurrent',
            'landmark'       => 'showLandmark',
            'landmark_label' => 'landmarkLabel',
        ];

        $out = [];

        foreach ($map as $param => $option) {
            if ($this->params->has($param)) {
                $out[$option] = $this->params->get($param);
            }
        }

        return $out;
    }
}
