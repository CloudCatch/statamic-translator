<?php
declare(strict_types=1);

namespace Localepro\Statamic\Tags;

use Localepro\Statamic\Frontend\Switcher;
use Localepro\Statamic\Language\LanguageConfigRepository;
use Localepro\Statamic\Support\Locales;
use Localepro\Statamic\Support\RequestContext;
use Statamic\Tags\Tags;

/**
 * Antlers access to the language switcher and the current language.
 *
 *   {{ localepro:switcher }}                         The switcher, as the site is set up.
 *   {{ localepro:switcher layout="dropdown" }}       With options for this placement.
 *   {{ localepro:links }}...{{ /localepro:links }}   Loop over the languages yourself.
 *   {{ localepro:locale }}  {{ localepro:lang }}     The language being read.
 *   {{ localepro:dir }}                              ltr or rtl.
 *   {{ localepro:url locale="es" }}                  This page in another language.
 */
class Localepro extends Tags
{
    protected static $handle = 'localepro';

    /**
     * {{ localepro:switcher }}
     */
    public function switcher(): string
    {
        return app(Switcher::class)->template($this->overrides());
    }

    /**
     * {{ localepro:links }}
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
     * {{ localepro:locale }}: the language code being read, such as `es`.
     */
    public function locale(): string
    {
        return app(RequestContext::class)->current();
    }

    /**
     * {{ localepro:lang }}: the same language as a BCP 47 tag for `lang="..."`.
     */
    public function lang(): string
    {
        return Locales::bcp47(app(RequestContext::class)->current());
    }

    /**
     * {{ localepro:dir }}
     */
    public function dir(): string
    {
        return Locales::direction(app(RequestContext::class)->current());
    }

    /**
     * {{ localepro:source }}: the language the site is written in.
     */
    public function source(): string
    {
        return app(LanguageConfigRepository::class)->source();
    }

    /**
     * {{ localepro:is_translated }}
     */
    public function isTranslated(): bool
    {
        return app(RequestContext::class)->isTranslated();
    }

    /**
     * {{ localepro:url locale="es" }}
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
