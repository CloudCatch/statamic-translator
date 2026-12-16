<?php

declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Providers;

use CloudCatch\StatamicTranslator\Support\Hooks;
use Illuminate\Support\Facades\Cache;

/**
 * Remembers that a provider asked us to stop calling it.
 *
 * Stored as a transient so a site without a persistent object cache still
 * skips the next visitor's HTTP call. Expiry is the probe: the next request
 * is allowed through, and another refusal re-opens.
 */
final class ProviderCircuit
{
    public const PREFIX = 'translator_circuit_';

    public const TTL_QUOTA = 3600;

    public const TTL_THROTTLED = 60;

    public const TTL_UNAVAILABLE = 120;

    public const TTL_AUTH = 600;

    /**
     * Known provider ids, used when asking which circuits are open.
     *
     * @var string[]
     */
    private const KNOWN = ['deepl', 'google-translate', 'microsoft-translator'];

    /**
     * Whether this provider should be skipped.
     *
     * @param  string  $id  Provider id.
     */
    public function isOpen(string $id): bool
    {
        return $this->state($id) !== null;
    }

    /**
     * Why the circuit is open, or an empty string when it is not.
     *
     * @param  string  $id  Provider id.
     */
    public function reason(string $id): string
    {
        $state = $this->state($id);

        return is_array($state) ? (string) ($state['reason'] ?? '') : '';
    }

    /**
     * Open the circuit for a while.
     *
     * @param  string  $id  Provider id.
     * @param  string  $reason  One of {@see ProviderError} constants.
     */
    public function trip(string $id, string $reason): void
    {
        if ($id === '' || $reason === '') {
            return;
        }

        $ttl = $this->ttl($id, $reason);

        Cache::put(
            self::key($id),
            [
                'reason' => $reason,
                'until' => time() + $ttl,
                'key' => self::keyFingerprint($id),
            ],
            $ttl
        );
    }

    /**
     * Close the circuit (tests, and a recovered probe).
     *
     * @param  string  $id  Provider id.
     */
    public function close(string $id): void
    {
        Cache::forget(self::key($id));
    }

    /**
     * Every open circuit, keyed by provider id.
     *
     * @param  string[]|null  $ids  Provider ids to inspect. Null means the ones this plugin ships.
     *                              An empty list inspects nothing, so a caller that found no
     *                              connected provider does not fall back to announcing the rest.
     * @return array<string, array{reason:string, until:int}>
     */
    public function openAll(?array $ids = null): array
    {
        if ($ids === null) {
            $ids = self::KNOWN;
        }

        $open = [];

        foreach ($ids as $id) {
            $state = $this->state((string) $id);

            if ($state !== null) {
                $open[(string) $id] = $state;
            }
        }

        return $open;
    }

    /**
     * Transient names an uninstall must delete.
     *
     * @return string[]
     */
    public static function transientKeys(): array
    {
        $keys = [];

        foreach (self::KNOWN as $id) {
            $keys[] = self::key($id);
        }

        return $keys;
    }

    /**
     * The stored state, or null when the circuit is closed or expired.
     *
     * @param  string  $id  Provider id.
     * @return array{reason:string, until:int}|null
     */
    private function state(string $id): ?array
    {
        $stored = Cache::get(self::key($id));

        if (! is_array($stored)) {
            return null;
        }

        $reason = (string) ($stored['reason'] ?? '');
        $until = (int) ($stored['until'] ?? 0);

        if ($reason === '') {
            return null;
        }

        // A rejected key stops mattering the moment the key is changed.
        if ($reason === ProviderError::AUTH && ($stored['key'] ?? '') !== self::keyFingerprint($id)) {
            return null;
        }

        return [
            'reason' => $reason,
            'until' => $until,
        ];
    }

    /**
     * Which key the provider was configured with, without keeping the key.
     *
     * @param  string  $id  Provider id.
     */
    private static function keyFingerprint(string $id): string
    {
        return md5((string) config('translator.providers.'.$id.'.api_key', '').'|'.(string) config('translator.providers.'.$id.'.region', ''));
    }

    /**
     * How long a trip should last.
     *
     * @param  string  $id  Provider id.
     * @param  string  $reason  Why it tripped.
     */
    private function ttl(string $id, string $reason): int
    {
        $default = match ($reason) {
            ProviderError::QUOTA => $this->quotaTtl($id),
            ProviderError::THROTTLED => self::TTL_THROTTLED,
            ProviderError::UNAVAILABLE => self::TTL_UNAVAILABLE,
            ProviderError::AUTH => self::TTL_AUTH,
            default => self::TTL_THROTTLED,
        };

        /**
         * Filter how long a provider circuit stays open.
         *
         * @param  int  $seconds  Seconds.
         * @param  string  $reason  Why it tripped.
         * @param  string  $id  Provider id.
         */
        return max(1, (int) Hooks::filter('translator_circuit_ttl', $default, $reason, $id));
    }

    /**
     * Quota is hours or the rest of the day, not seconds.
     *
     * Google's daily cap resets at midnight UTC. DeepL's is a billing period,
     * so an hour is long enough to stop hammering and short enough to recover
     * after someone raises the limit.
     *
     * @param  string  $id  Provider id.
     */
    private function quotaTtl(string $id): int
    {
        if ($id === 'google-translate') {
            return max(60, (int) (strtotime('tomorrow UTC') - time()));
        }

        return self::TTL_QUOTA;
    }

    /**
     * Transient name for one provider.
     *
     * @param  string  $id  Provider id.
     */
    private static function key(string $id): string
    {
        return self::PREFIX.$id;
    }
}
