<?php

declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Contracts;

/**
 * Minimal PSR-3-style logger.
 *
 * Implementations must never log API keys or sensitive request payloads.
 */
interface Logger
{
    /**
     * Log a debug-level message.
     *
     * @param  string  $message  Message.
     * @param  array<string, mixed>  $context  Structured context.
     */
    public function debug(string $message, array $context = []): void;

    /**
     * Log an info-level message.
     *
     * @param  string  $message  Message.
     * @param  array<string, mixed>  $context  Structured context.
     */
    public function info(string $message, array $context = []): void;

    /**
     * Log an error-level message.
     *
     * @param  string  $message  Message.
     * @param  array<string, mixed>  $context  Structured context.
     */
    public function error(string $message, array $context = []): void;
}
