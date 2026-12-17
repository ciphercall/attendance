<?php

namespace App\Services\ZKTeco;

use App\Models\ZktecoRawLog;
use Illuminate\Support\Carbon;

/**
 * ZKTeco terminals are never dialled: they poll `/iclock/*`. Liveness is
 * therefore inferred from the last raw log the terminal produced, which is the
 * same signal the dashboard already shows. Kept in one place so the sync engine
 * and the dashboard cannot disagree about which terminal is reachable.
 */
class ZktecoDevicePresence
{
    public function onlineMinutes(): int
    {
        return max(1, (int) config('devices.presence.zkteco_online_minutes', 2));
    }

    /**
     * @param  array<int, string>  $deviceSns
     * @return array<string, array{last_seen: ?Carbon, ip: mixed}>
     */
    public function lastSeenBySn(array $deviceSns): array
    {
        $deviceSns = array_values(array_unique(array_filter(array_map(
            static fn ($sn): string => trim((string) $sn),
            $deviceSns
        ))));

        if ($deviceSns === []) {
            return [];
        }

        $lookbackHours = max(1, (int) config('zkteco.dashboard.raw_log_stats_window_hours', 48));

        $latestIds = ZktecoRawLog::query()
            ->selectRaw('MAX(id) as id')
            ->whereIn('device_sn', $deviceSns)
            ->where('created_at', '>=', now()->subHours($lookbackHours))
            ->groupBy('device_sn')
            ->pluck('id');

        $rows = ZktecoRawLog::query()
            ->whereIn('id', $latestIds)
            ->get(['device_sn', 'created_at', 'ip']);

        $meta = [];
        foreach ($rows as $row) {
            $meta[(string) $row->device_sn] = [
                'last_seen' => $row->created_at ? Carbon::parse($row->created_at) : null,
                'ip' => $row->ip,
            ];
        }

        return $meta;
    }

    public function lastSeen(string $deviceSn): ?Carbon
    {
        return $this->lastSeenBySn([$deviceSn])[trim($deviceSn)]['last_seen'] ?? null;
    }

    public function isOnline(string $deviceSn, ?int $minutes = null): bool
    {
        $lastSeen = $this->lastSeen($deviceSn);

        return $lastSeen !== null && $lastSeen->gt(now()->subMinutes($minutes ?? $this->onlineMinutes()));
    }
}
