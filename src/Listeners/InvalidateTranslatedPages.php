<?php
declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Listeners;

use CloudCatch\StatamicTranslator\Language\LanguageConfigRepository;
use CloudCatch\StatamicTranslator\StaticCaching\StaticPages;
use Statamic\Events\UrlInvalidated;

/**
 * Statamic invalidated an address: its translated copies go too.
 */
final class InvalidateTranslatedPages
{
    public function __construct(
        private readonly StaticPages $pages,
        private readonly LanguageConfigRepository $config
    ) {
    }

    public function handle(UrlInvalidated $event): void
    {
        $this->pages->invalidateVariants((string) $event->url, $this->config->enabled());
    }
}
