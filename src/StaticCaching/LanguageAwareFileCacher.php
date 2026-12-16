<?php

declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\StaticCaching;

use Statamic\StaticCaching\Cachers\FileCacher;

/**
 * Statamic's file cacher, keyed by the address a visitor asked for.
 *
 * Files land at `static/es/about_.html`, which is exactly where the web server looks for `/es/about`.
 */
class LanguageAwareFileCacher extends FileCacher
{
    use UsesTheAddressVisitorsSaw;
}
