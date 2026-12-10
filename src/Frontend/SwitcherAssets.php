<?php
declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Frontend;

/**
 * The switcher's stylesheet and script, on the pages that have a switcher.
 *
 * A switcher is rendered while a template is, long before the page is finished, so
 * this only remembers that one was. The response middleware then writes the files
 * into the page. Both are tiny and inlined, which costs a page without a switcher
 * nothing and a page with one no extra request.
 *
 * Neither depends on the script to work: the dropdown is a `details` element and the
 * select layout is a list of links until the script folds it up.
 */
final class SwitcherAssets
{
    private bool $style = false;
    private bool $script = false;

    public function __construct(private readonly string $directory)
    {
    }

    /**
     * Note that a switcher with these options is on the page.
     */
    public function enqueue(SwitcherOptions $options): void
    {
        $this->style = true;

        if (in_array($options->layout, ['dropdown', 'select'], true)) {
            $this->script = true;
        }
    }

    public function needed(): bool
    {
        return $this->style;
    }

    /**
     * The `<style>` element to put in the head, or an empty string.
     */
    public function styleTag(): string
    {
        if (! $this->style) {
            return '';
        }

        $css = $this->read('switcher.css');

        return $css === '' ? '' : '<style id="translator-switcher-css">' . $css . '</style>' . "\n";
    }

    /**
     * The `<script>` element to put at the end of the body, or an empty string.
     */
    public function scriptTag(): string
    {
        if (! $this->script) {
            return '';
        }

        $js = $this->read('switcher.js');

        return $js === '' ? '' : '<script id="translator-switcher-js">' . $js . '</script>' . "\n";
    }

    public function reset(): void
    {
        $this->style  = false;
        $this->script = false;
    }

    private function read(string $file): string
    {
        $path = rtrim($this->directory, '/') . '/' . $file;

        return is_readable($path) ? (string) file_get_contents($path) : '';
    }
}
