<?php
declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Support;

use Illuminate\Support\Facades\Log;
use CloudCatch\StatamicTranslator\Contracts\Logger;

final class LaravelLogger implements Logger
{
    public function debug(string $message, array $context = []): void
    {
        Log::debug('Statamic Translator: ' . $message, $context);
    }

    public function info(string $message, array $context = []): void
    {
        Log::info('Statamic Translator: ' . $message, $context);
    }

    public function error(string $message, array $context = []): void
    {
        Log::error('Statamic Translator: ' . $message, $context);
    }
}
