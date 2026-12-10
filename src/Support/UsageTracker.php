<?php
declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Support;

use Illuminate\Support\Facades\DB;

/**
 * Counts what each provider has been sent, per month.
 *
 * Backs the monthly spend ceiling and the usage meter in the control panel.
 */
final class UsageTracker
{
    private const MONTHS = 12;

    public static function table(): string
    {
        return config('translator.table_prefix', 'translator_') . 'usage';
    }

    /**
     * @param array{provider?:string, characters?:int, segments?:int, requests?:int} $usage
     */
    public function record(array $usage): void
    {
        $provider = (string) ($usage['provider'] ?? '');

        if ($provider === '') {
            return;
        }

        $month = gmdate('Y-m');
        $add   = [
            'characters' => max(0, (int) ($usage['characters'] ?? 0)),
            'segments'   => max(0, (int) ($usage['segments'] ?? 0)),
            'requests'   => max(0, (int) ($usage['requests'] ?? 0)),
        ];

        $updated = DB::table(self::table())
            ->where('month', $month)
            ->where('provider', $provider)
            ->update([
                'characters' => DB::raw('characters + ' . $add['characters']),
                'segments'   => DB::raw('segments + ' . $add['segments']),
                'requests'   => DB::raw('requests + ' . $add['requests']),
            ]);

        if ($updated === 0) {
            DB::table(self::table())->insertOrIgnore(['month' => $month, 'provider' => $provider] + $add);
        }

        $cutoff = gmdate('Y-m', strtotime('-' . self::MONTHS . ' months'));
        DB::table(self::table())->where('month', '<', $cutoff)->delete();
    }

    /**
     * @return array<string, array<string, array{characters:int, segments:int, requests:int}>> month => provider => totals
     */
    public function all(): array
    {
        $all = [];

        foreach (DB::table(self::table())->orderByDesc('month')->get() as $row) {
            $all[$row->month][$row->provider] = [
                'characters' => (int) $row->characters,
                'segments'   => (int) $row->segments,
                'requests'   => (int) $row->requests,
            ];
        }

        return $all;
    }

    /**
     * @return array<string, array{characters:int, segments:int, requests:int}>
     */
    public function month(string $month = ''): array
    {
        return $this->all()[$month !== '' ? $month : gmdate('Y-m')] ?? [];
    }

    public function characters(string $month = ''): int
    {
        return (int) DB::table(self::table())
            ->where('month', $month !== '' ? $month : gmdate('Y-m'))
            ->sum('characters');
    }
}
