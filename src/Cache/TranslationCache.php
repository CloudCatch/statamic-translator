<?php
declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Cache;

use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Cache;

/**
 * Two layers in front of the translations table: a per-request dictionary and
 * the application cache.
 *
 * A warm page costs one cache read for every string on it. Entries are keyed by
 * a generation number, so flushing is a single increment that makes every old
 * entry unreachable without scanning for them.
 */
final class TranslationCache
{
    private const MISS = "\0__translator_miss__\0";
    private const TTL  = 86400;
    private const GENERATION_KEY = 'translator:generation';

    /** @var array<string, string> */
    private array $resolved = [];

    private ?int $generation = null;

    /**
     * Look strings up without touching the database.
     *
     * @param string[] $hashes
     * @return array{hits: array<string, string>, misses: string[], unknown: string[], request_hits: int, object_hits: int}
     */
    public function getMany(string $locale, array $hashes): array
    {
        $hits        = [];
        $misses      = [];
        $unknown     = [];
        $requestHits = 0;
        $objectHits  = 0;
        $lookup      = [];

        foreach ($hashes as $hash) {
            $key = $this->key($locale, $hash);

            if (! array_key_exists($key, $this->resolved)) {
                $lookup[$key] = $hash;
                continue;
            }

            ++$requestHits;

            if ($this->resolved[$key] === self::MISS) {
                $misses[] = $hash;
            } else {
                $hits[$hash] = $this->resolved[$key];
            }
        }

        if ($lookup !== []) {
            $found = $this->store()->many(array_keys($lookup));

            foreach ($lookup as $key => $hash) {
                $value = $found[$key] ?? null;

                if (! is_string($value)) {
                    $unknown[] = $hash;
                    continue;
                }

                ++$objectHits;
                $this->resolved[$key] = $value;

                if ($value === self::MISS) {
                    $misses[] = $hash;
                } else {
                    $hits[$hash] = $value;
                }
            }
        }

        return [
            'hits'         => $hits,
            'misses'       => $misses,
            'unknown'      => $unknown,
            'request_hits' => $requestHits,
            'object_hits'  => $objectHits,
        ];
    }

    public function put(string $locale, string $hash, string $value): void
    {
        $this->putMany($locale, [$hash => $value]);
    }

    /**
     * @param array<string, string> $values Hash => translation.
     */
    public function putMany(string $locale, array $values): void
    {
        if ($values === []) {
            return;
        }

        $keyed = [];

        foreach ($values as $hash => $value) {
            $key                    = $this->key($locale, (string) $hash);
            $this->resolved[$key]   = $value;
            $keyed[$key]            = $value;
        }

        $this->store()->putMany($keyed, self::TTL);
    }

    public function putMiss(string $locale, string $hash): void
    {
        $this->putMisses($locale, [$hash]);
    }

    /**
     * Remember that these have no translation, so the next request does not ask the database again.
     *
     * @param string[] $hashes
     */
    public function putMisses(string $locale, array $hashes): void
    {
        if ($hashes === []) {
            return;
        }

        $keyed = [];

        foreach ($hashes as $hash) {
            $key                  = $this->key($locale, (string) $hash);
            $this->resolved[$key] = self::MISS;
            $keyed[$key]          = self::MISS;
        }

        $this->store()->putMany($keyed, self::TTL);
    }

    public function forget(string $locale, string $hash): void
    {
        $key = $this->key($locale, $hash);

        unset($this->resolved[$key]);
        $this->store()->forget($key);
    }

    public function flushRequestCache(): void
    {
        $this->resolved = [];
    }

    /**
     * Make every cached translation unreachable.
     */
    public function flush(): void
    {
        $next = $this->generation() + 1;

        $this->store()->forever(self::GENERATION_KEY, $next);

        $this->generation = $next;
        $this->resolved   = [];
    }

    private function key(string $locale, string $hash): string
    {
        return 'translator:' . $this->generation() . ':' . $locale . ':' . $hash;
    }

    private function generation(): int
    {
        return $this->generation ??= (int) $this->store()->get(self::GENERATION_KEY, 1);
    }

    private function store(): Repository
    {
        $name = config('translator.cache_store');

        return $name ? Cache::store($name) : Cache::store();
    }
}
