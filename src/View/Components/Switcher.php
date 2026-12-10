<?php
declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\View\Components;

use Closure;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Contracts\View\View;
use Illuminate\Support\HtmlString;
use Illuminate\View\Component;
use CloudCatch\StatamicTranslator\Frontend\Switcher as SwitcherService;

/**
 * <x-translator-switcher /> for Blade templates.
 *
 * Takes the same options as the Antlers tag: layout, label style, flags and so on.
 */
class Switcher extends Component
{
    /**
     * @param string|null $layout list, dropdown or select.
     * @param string|null $labels native, english, both or code.
     */
    public function __construct(
        public ?string $layout = null,
        public ?string $labels = null,
        public ?string $flags = null,
        public ?string $flagShape = null,
        public ?bool $hideCurrent = null,
        public ?bool $landmark = null,
        public ?string $landmarkLabel = null
    ) {
    }

    public function render(): View|Htmlable|Closure|string
    {
        $overrides = array_filter([
            'layout'        => $this->layout,
            'labelStyle'    => $this->labels,
            'flags'         => $this->flags,
            'flagShape'     => $this->flagShape,
            'hideCurrent'   => $this->hideCurrent,
            'showLandmark'  => $this->landmark,
            'landmarkLabel' => $this->landmarkLabel,
        ], static fn ($value): bool => $value !== null);

        $html = app(SwitcherService::class)->template($overrides);

        return new HtmlString($html);
    }
}
