<?php

declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\StaticCaching;

use Statamic\StaticCaching\Cachers\ApplicationCacher;

/**
 * Statamic's application cacher, keyed by the address a visitor asked for.
 */
class LanguageAwareApplicationCacher extends ApplicationCacher
{
    use UsesTheAddressVisitorsSaw;
}
