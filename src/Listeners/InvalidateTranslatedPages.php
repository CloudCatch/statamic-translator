<?php
declare(strict_types=1);

namespace Localepro\Statamic\Listeners;

use Localepro\Statamic\Language\LanguageConfigRepository;
use Localepro\Statamic\StaticCaching\StaticPages;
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
