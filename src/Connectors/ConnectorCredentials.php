<?php
declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Connectors;

use CloudCatch\StatamicTranslator\Support\Environment;

/**
 * Resolves a provider's API key.
 *
 * The environment wins over config, so a key supplied by whoever deploys the
 * site is not something a control panel setting can quietly override.
 */
final class ConnectorCredentials
{
    /** @var array<string, string> */
    private array $resolved = [];

    public function apiKey(string $connectorId): string
    {
        if (isset($this->resolved[$connectorId])) {
            return $this->resolved[$connectorId];
        }

        $definition = ConnectorRegistrar::definitions()[$connectorId] ?? null;
        $key        = '';

        if ($definition !== null) {
            $key = Environment::get($definition['env']);

            if ($key === '') {
                $key = Environment::constant($definition['env']);
            }

            if ($key === '' && function_exists('config')) {
                $configured = config($definition['config']);
                $key        = is_string($configured) ? $configured : '';
            }
        }

        return $this->resolved[$connectorId] = trim($key);
    }

    public function isConnected(string $connectorId): bool
    {
        return $this->apiKey($connectorId) !== '';
    }

    public function flush(): void
    {
        $this->resolved = [];
    }

    public function label(string $connectorId): string
    {
        return ConnectorRegistrar::definitions()[$connectorId]['name'] ?? $connectorId;
    }

    /**
     * Keep a secret out of anything that gets logged.
     */
    public static function redact(string $text, string $secret): string
    {
        return $secret === '' ? $text : str_replace($secret, '[redacted]', $text);
    }
}
