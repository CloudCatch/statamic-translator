<?php

declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Tests\Support;

use CloudCatch\StatamicTranslator\Contracts\Logger;

/**
 * Logger that keeps entries in memory instead of writing anywhere.
 *
 * Tests use it both as a silent null logger and to assert that credentials never
 * reach a log line.
 */
final class RecordingLogger implements Logger
{
    /**
     * Recorded entries.
     *
     * @var array<int, array{level:string, message:string, context:array<string, mixed>}>
     */
    public array $entries = [];

    /**
     * {@inheritDoc}
     */
    public function debug(string $message, array $context = []): void
    {
        $this->record('debug', $message, $context);
    }

    /**
     * {@inheritDoc}
     */
    public function info(string $message, array $context = []): void
    {
        $this->record('info', $message, $context);
    }

    /**
     * {@inheritDoc}
     */
    public function error(string $message, array $context = []): void
    {
        $this->record('error', $message, $context);
    }

    /**
     * Everything logged so far, flattened into one searchable string.
     */
    public function dump(): string
    {
        $out = '';
        foreach ($this->entries as $entry) {
            $out .= $entry['level'].' '.$entry['message'].' '.json_encode($entry['context'])."\n";
        }

        return $out;
    }

    /**
     * Record an entry.
     *
     * @param  string  $level  Level.
     * @param  string  $message  Message.
     * @param  array<string, mixed>  $context  Context.
     */
    private function record(string $level, string $message, array $context): void
    {
        $this->entries[] = [
            'level' => $level,
            'message' => $message,
            'context' => $context,
        ];
    }
}
