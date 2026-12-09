<?php
declare(strict_types=1);

namespace Localepro\Statamic\Support;

use Illuminate\Support\Facades\Log;
use Localepro\Statamic\Contracts\Logger;

final class LaravelLogger implements Logger
{
    public function debug(string $message, array $context = []): void
    {
        Log::debug('LocalePro: ' . $message, $context);
    }

    public function info(string $message, array $context = []): void
    {
        Log::info('LocalePro: ' . $message, $context);
    }

    public function error(string $message, array $context = []): void
    {
        Log::error('LocalePro: ' . $message, $context);
    }
}
