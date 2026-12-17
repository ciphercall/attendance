<?php

namespace App\Services\ZKTeco;

use App\Models\AttendanceDevice;
use App\Models\User;
use App\Models\ZktecoAccessEvent;
use App\Models\ZktecoDeviceCommand;
use App\Models\ZktecoDeviceStatus;
use App\Models\ZktecoDeviceUser;
use App\Models\ZktecoRawLog;
use App\Services\AccessControlService;
use App\Support\SafeCache;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class ZktecoDashboardService
{
    public function __construct(private AccessControlService $accessControl) {}

    public function stats(?User $user = null): array
    {
        $userKey = $user?->id ?? 'guest';
        $cacheKey = 'zkteco.dashboard.stats.'.$userKey;

        return SafeCache::remember($cacheKey, 45, function () use ($user) {
            $devices = $this->dashboardDevices($user);
            $onlineCount = collect($devices)->where('is_online', true)->count();
            $endpointStats = $this->endpointStats($user);
            $endpointTraffic = $this->endpointTraffic($endpointStats);
            $syncTargets = $this->syncTargets($devices);
            $recentRawLogs = $this->recentRawLogsQuery($user);

            return [
                'devices' => $devices,
                'connected_devices' => $devices,
                'users' => $this->scopedUserQuery($user)->whereNull('deleted_at')->count(),
                'total_logs' => (clone $recentRawLogs)->count(),
                'total_logs_window_hours' => $this->rawLogStatsWindowHours(),
                'access_today' => $this->userVerificationEventsQuery($user)
                    ->whereDate('event_time', now()->toDateString())
                    ->count(),
                'online_devices' => $onlineCount,
                'pending_approval_devices' => collect($devices)->where('registry_status', 'pending')->count(),
                'alarm_events' => $this->scopedAccessEventsQuery($user)->where('event_category', 'alarm')->whereDate('event_time', now()->toDateString())->count(),
                'last_heartbeat' => $this->resolveLastHeartbeat($endpointStats),
                'endpoint_stats' => $endpointStats,
                'endpoint_traffic' => $endpointTraffic,
                'upload_stats' => $this->uploadStats($user),
                'sync_targets' => $syncTargets,
            ];
        });
    }

    private function rawLogStatsWindowHours(): int
    {
        return max(1, (int) config('zkteco.dashboard.raw_log_stats_window_hours', 48));
    }

    private function recentRawLogsQuery(?User $user = null): Builder
    {
        return $this->scopedRawLogsQuery($user)
            ->where('created_at', '>=', now()->subHours($this->rawLogStatsWindowHours()));
    }

    public function accessEvents(Request $request, ?User $user = null): LengthAwarePaginator
    {
        $query = $request->boolean('include_door_events')
            ? $this->scopedAccessEventsQuery($user)
            : $this->userVerificationEventsQuery($user);

        $query->latest('event_time');

        if ($request->filled('device_sn')) {
            $query->where('device_sn', (string) $request->string('device_sn'));
        }

        $this->applyAccessEventFilters($query, $request);

        return $query->paginate($request->integer('per_page', 25));
    }

    public function deviceStatus(Request $request, ?User $user = null): LengthAwarePaginator
    {
        $query = $this->scopedDeviceStatusQuery($user)->latest('status_time');
        if ($request->filled('device_sn')) {
            $query->where('device_sn', (string) $request->string('device_sn'));
        }

        return $query->paginate($request->integer('per_page', 25));
    }

    public function users(Request $request, ?User $user = null): LengthAwarePaginator
    {
        $query = $this->scopedUserQuery($user)->latest();
        if ($request->filled('device_sn')) {
            $query->where('device_sn', (string) $request->string('device_sn'));
        }

        $this->applyDeviceUserFilters($query, $request);

        return $query->paginate($request->integer('per_page', 25));
    }

    public function rawLogs(Request $request, ?User $user = null): LengthAwarePaginator
    {
        $query = $this->scopedRawLogsQuery($user)->latest();
        if ($request->filled('device_sn')) {
            $query->where('device_sn', (string) $request->string('device_sn'));
        }
        if ($request->filled('endpoint')) {
            $query->where('endpoint', (string) $request->string('endpoint'));
        }
        if ($request->filled('method')) {
            $query->where('method', strtoupper((string) $request->string('method')));
        }

        if ($request->filled('search')) {
            $term = '%'.trim((string) $request->string('search')).'%';
            $query->where(function (Builder $inner) use ($term) {
                $inner->where('endpoint', 'like', $term)
                    ->orWhere('device_sn', 'like', $term)
                    ->orWhere('raw_body', 'like', $term)
                    ->orWhere('ip', 'like', $term);
            });
        }

        return $query->paginate($request->integer('per_page', 25));
    }

    public function timeline(Request $request, ?User $user = null): array
    {
        $hours = min(max($request->integer('hours', 24), 1), 168);
        $since = now()->subHours($hours);
        $hourBucketExpression = $this->hourBucketSql('created_at');

        $rows = $this->scopedRawLogsQuery($user)
            ->where('created_at', '>=', $since)
            ->selectRaw("{$hourBucketExpression} as hour, endpoint, count(*) as cnt")
            ->groupBy('hour', 'endpoint')
            ->orderBy('hour')
            ->get();

        return ['timeline' => $rows];
    }

    public function commandSummaryForUser(string $deviceSn, int $pin): array
    {
        $summary = ['pending' => 0, 'sent' => 0, 'acked' => 0, 'failed' => 0];
        $commands = ZktecoDeviceCommand::query()
            ->where('device_sn', $deviceSn)
            ->where('pin', $pin)
            ->latest()
            ->limit(20)
            ->get(['status']);

        foreach ($commands as $command) {
            $status = strtolower((string) $command->status);
            if (array_key_exists($status, $summary)) {
                $summary[$status]++;
            }
        }

        return $summary;
    }

    private function dashboardDevices(?User $user = null): array
    {
        $deviceSns = $this->recentRawLogsQuery($user)
            ->whereNotNull('device_sn')
            ->where('device_sn', '!=', '')
            ->distinct()
            ->pluck('device_sn')
            ->filter()
            ->values();

        if ($deviceSns->isEmpty()) {
            return [];
        }

        $registryRows = AttendanceDevice::query()
            ->where('device_type', 'zkteco')
            ->where(function (Builder $query) use ($deviceSns) {
                $query->whereIn('device_sn', $deviceSns)
                    ->orWhereIn('device_identifier', $deviceSns);
            })
            ->get();

        $registryBySn = $registryRows->keyBy(fn (AttendanceDevice $device) => (string) $device->device_sn);

        foreach ($registryRows as $registry) {
            if ($registry->device_identifier && ! $registryBySn->has($registry->device_identifier)) {
                $registryBySn->put((string) $registry->device_identifier, $registry);
            }
        }

        $networkMetaBySn = $this->latestDeviceNetworkMetaBySn($deviceSns->all());

        return $deviceSns
            ->map(function (string $sn) use ($registryBySn, $networkMetaBySn) {
                $networkMeta = $networkMetaBySn[$sn] ?? ['last_seen' => null, 'ip' => null];
                $lastSeenCarbon = $networkMeta['last_seen'];
                $registry = $registryBySn->get($sn);
                $registryStatus = $this->registryStatusForDevice($registry);

                return [
                    'sn' => $sn,
                    'name' => $registry?->device_name ?: $registry?->device_identifier ?: $sn,
                    'device_identifier' => $registry?->device_identifier,
                    'ip' => $networkMeta['ip'],
                    'last_seen' => $lastSeenCarbon?->toDateTimeString(),
                    'is_online' => $lastSeenCarbon?->gt(now()->subMinutes(2)) ?? false,
                    'registry_status' => $registryStatus,
                    'is_approved' => $registryStatus === 'approved',
                ];
            })
            ->sortByDesc(fn (array $device) => $device['last_seen'] ?? '')
            ->values()
            ->all();
    }

    private function registryStatusForDevice(?AttendanceDevice $registry): string
    {
        if (! $registry) {
            return 'unregistered';
        }

        return strtolower((string) $registry->status) === 'approved' ? 'approved' : 'pending';
    }

    private function endpointTraffic(array $endpointStats): array
    {
        $maxCount = (int) collect($endpointStats)->max('cnt');
        $maxCount = $maxCount > 0 ? $maxCount : 1;

        return collect($endpointStats)
            ->values()
            ->map(function (array $stat, int $index) use ($maxCount) {
                $count = (int) ($stat['cnt'] ?? 0);
                $method = strtoupper((string) ($stat['method'] ?? ''));

                return [
                    'rank' => $index + 1,
                    'endpoint' => (string) ($stat['endpoint'] ?? ''),
                    'method' => $method,
                    'count' => $count,
                    'progress_percent' => (int) round(($count / $maxCount) * 100),
                    'last_hit' => $stat['last_hit'] ?? null,
                ];
            })
            ->all();
    }

    private function syncTargets(array $devices): array
    {
        return collect($devices)
            ->map(fn (array $device) => [
                'sn' => $device['sn'] ?? null,
                'name' => $device['name'] ?? ($device['sn'] ?? null),
                'is_online' => (bool) ($device['is_online'] ?? false),
                'last_seen' => $device['last_seen'] ?? null,
                'ip' => $device['ip'] ?? null,
                'registry_status' => $device['registry_status'] ?? 'unregistered',
                'is_approved' => (bool) ($device['is_approved'] ?? false),
            ])
            ->filter(fn (array $device) => filled($device['sn']))
            ->values()
            ->all();
    }

    /**
     * @param  array<int, string>  $deviceSns
     * @return array<string, array{last_seen: ?Carbon, ip: mixed}>
     */
    private function latestDeviceNetworkMetaBySn(array $deviceSns): array
    {
        return app(ZktecoDevicePresence::class)->lastSeenBySn($deviceSns);
    }

    private function latestDeviceNetworkMeta(string $deviceSn): array
    {
        return $this->latestDeviceNetworkMetaBySn([$deviceSn])[$deviceSn]
            ?? ['last_seen' => null, 'ip' => null];
    }

    private function endpointStats(?User $user = null): array
    {
        return $this->recentRawLogsQuery($user)
            ->selectRaw('endpoint, method, count(*) as cnt, max(created_at) as last_hit')
            ->groupBy('endpoint', 'method')
            ->orderByDesc('cnt')
            ->get()
            ->map(fn (ZktecoRawLog $row) => [
                'endpoint' => $row->endpoint,
                'method' => $row->method,
                'cnt' => (int) $row->cnt,
                'last_hit' => $this->formatLastHit($row->last_hit),
            ])->all();
    }

    private function userVerificationEventsQuery(?User $user = null): Builder
    {
        return $this->scopedAccessEventsQuery($user)
            ->where('event_category', 'access')
            ->where('pin', '>', 0);
    }

    /**
     * @param  array<int, array{endpoint?: string, method?: string, last_hit?: ?string}>  $endpointStats
     */
    private function resolveLastHeartbeat(array $endpointStats): ?string
    {
        $pingRow = collect($endpointStats)->first(
            fn (array $row) => ($row['endpoint'] ?? '') === '/iclock/ping'
                && strtoupper((string) ($row['method'] ?? '')) === 'GET'
        );

        $lastHit = $pingRow
            ? $this->parseLastHit($pingRow['last_hit'] ?? null)
            : collect($endpointStats)
                ->filter(fn (array $row) => in_array($row['endpoint'] ?? '', ['/iclock/ping', '/iclock/getrequest'], true))
                ->map(fn (array $row) => $this->parseLastHit($row['last_hit'] ?? null))
                ->filter()
                ->sortByDesc(fn (?Carbon $carbon) => $carbon?->timestamp ?? 0)
                ->first();

        return $lastHit?->diffForHumans();
    }

    private function formatLastHit(mixed $value): ?string
    {
        return $this->parseLastHit($value)?->toDateTimeString();
    }

    private function parseLastHit(mixed $value): ?Carbon
    {
        if ($value === null || $value === '') {
            return null;
        }

        try {
            return Carbon::parse($value);
        } catch (\Throwable) {
            return null;
        }
    }

    private function uploadStats(?User $user = null): array
    {
        $tableNameExpression = $this->jsonTextExtractSql('query_params', 'table');

        return $this->recentRawLogsQuery($user)
            ->where('endpoint', '/iclock/cdata')
            ->where('method', 'POST')
            ->selectRaw("COALESCE({$tableNameExpression}, '(none)') as table_name, count(*) as cnt")
            ->groupBy('table_name')
            ->pluck('cnt', 'table_name')
            ->map(fn ($cnt) => (int) $cnt)
            ->all();
    }

    private function jsonTextExtractSql(string $column, string $key): string
    {
        $driver = DB::connection()->getDriverName();

        return match ($driver) {
            'pgsql' => "({$column}->>'{$key}')",
            'sqlite' => "json_extract({$column}, '$.{$key}')",
            default => "JSON_UNQUOTE(JSON_EXTRACT({$column}, '$.{$key}'))",
        };
    }

    private function hourBucketSql(string $column): string
    {
        $driver = DB::connection()->getDriverName();

        return match ($driver) {
            'pgsql' => "DATE_TRUNC('hour', {$column})",
            'sqlite' => "strftime('%Y-%m-%d %H:00:00', {$column})",
            default => "DATE_FORMAT({$column}, '%Y-%m-%d %H:00:00')",
        };
    }

    private function scopedRawLogsQuery(?User $user = null): Builder
    {
        $query = ZktecoRawLog::query();
        $query = $this->applySectorScopeByDeviceSn($query, $user);

        return $query;
    }

    private function scopedAccessEventsQuery(?User $user = null): Builder
    {
        $query = ZktecoAccessEvent::query();
        return $this->applySectorScopeByDeviceSn($query, $user);
    }

    private function scopedDeviceStatusQuery(?User $user = null): Builder
    {
        $query = ZktecoDeviceStatus::query();
        return $this->applySectorScopeByDeviceSn($query, $user);
    }

    private function scopedUserQuery(?User $user = null): Builder
    {
        $query = ZktecoDeviceUser::query()->withTrashed();

        return $this->applySectorScopeByDeviceSn($query, $user);
    }

    public function deviceUserCountForSn(string $deviceSn, bool $includeDeleted = true): int
    {
        $query = $this->scopedUserQuery()
            ->where('device_sn', $deviceSn);

        if (! $includeDeleted) {
            $query->whereNull('deleted_at');
        }

        return $query->count();
    }

    public function lastUserImportAt(string $deviceSn): ?Carbon
    {
        $log = $this->scopedRawLogsQuery()
            ->where('device_sn', $deviceSn)
            ->where('method', 'POST')
            ->where(function ($query) {
                $query->where('endpoint', '/iclock/querydata')
                    ->orWhere(function ($inner) {
                        $inner->where('endpoint', '/iclock/cdata')
                            ->where(function ($cdata) {
                                $tableExpression = $this->jsonTextExtractSql('query_params', 'table');
                                $tablenameExpression = $this->jsonTextExtractSql('query_params', 'tablename');

                                $cdata->whereRaw("LOWER({$tableExpression}) = 'tabledata'")
                                    ->whereRaw("LOWER({$tablenameExpression}) = 'user'")
                                    ->orWhereRaw("LOWER({$tableExpression}) = 'userinfo'");
                            });
                    });
            })
            ->latest('created_at')
            ->value('created_at');

        return $log ? Carbon::parse($log) : null;
    }

    /**
     * @return array<string, array{count: int, last_hit: ?string}>
     */
    public function deviceEndpointSummary(string $deviceSn): array
    {
        $deviceSn = trim($deviceSn);
        $endpoints = [
            '/iclock/getrequest',
            '/iclock/service/control',
            '/iclock/ping',
            '/iclock/cdata',
            '/iclock/querydata',
            '/iclock/devicecmd',
        ];

        $summary = [];

        foreach ($endpoints as $endpoint) {
            $row = ZktecoRawLog::query()
                ->where('device_sn', $deviceSn)
                ->where('endpoint', $endpoint)
                ->selectRaw('count(*) as cnt, max(created_at) as last_hit')
                ->first();

            $summary[$endpoint] = [
                'count' => (int) ($row->cnt ?? 0),
                'last_hit' => $row?->last_hit ? Carbon::parse($row->last_hit)->toDateTimeString() : null,
                'last_hit_label' => $row?->last_hit ? Carbon::parse($row->last_hit)->diffForHumans() : null,
            ];
        }

        return $summary;
    }

    public function deviceLacksCommandPoll(string $deviceSn, int $withinMinutes = 5): bool
    {
        $deviceSn = trim($deviceSn);
        if ($deviceSn === '') {
            return false;
        }

        $cutoff = now()->subMinutes(max(1, $withinMinutes));

        return ! ZktecoRawLog::query()
            ->where('device_sn', $deviceSn)
            ->where('method', 'GET')
            ->where('created_at', '>=', $cutoff)
            ->where(function ($query) {
                $query->where('endpoint', '/iclock/getrequest')
                    ->orWhere('endpoint', '/iclock/service/control');
            })
            ->exists();
    }

    public function deviceInitLoopDetected(string $deviceSn, int $withinMinutes = 5): bool
    {
        $deviceSn = trim($deviceSn);
        if ($deviceSn === '') {
            return false;
        }

        $cutoff = now()->subMinutes(max(1, $withinMinutes));

        $cdataGetCount = ZktecoRawLog::query()
            ->where('device_sn', $deviceSn)
            ->where('endpoint', '/iclock/cdata')
            ->where('method', 'GET')
            ->where('created_at', '>=', $cutoff)
            ->count();

        $getrequestCount = ZktecoRawLog::query()
            ->where('device_sn', $deviceSn)
            ->where('endpoint', '/iclock/getrequest')
            ->where('created_at', '>=', $cutoff)
            ->count();

        $registryPostCount = ZktecoRawLog::query()
            ->where('device_sn', $deviceSn)
            ->where('endpoint', '/iclock/registry')
            ->where('method', 'POST')
            ->where('created_at', '>=', $cutoff)
            ->count();

        return $cdataGetCount > 10 && $getrequestCount === 0 && $registryPostCount === 0;
    }

    /**
     * @return array<string, int>
     */
    public function deviceUserUploadStats(string $deviceSn): array
    {
        $deviceSn = trim($deviceSn);
        if ($deviceSn === '') {
            return [];
        }

        $tableExpression = $this->jsonTextExtractSql('query_params', 'table');
        $tablenameExpression = $this->jsonTextExtractSql('query_params', 'tablename');

        $tabledataUser = ZktecoRawLog::query()
            ->where('device_sn', $deviceSn)
            ->where('endpoint', '/iclock/cdata')
            ->where('method', 'POST')
            ->whereRaw("LOWER({$tableExpression}) = 'tabledata'")
            ->whereRaw("LOWER({$tablenameExpression}) = 'user'")
            ->count();

        $userinfo = ZktecoRawLog::query()
            ->where('device_sn', $deviceSn)
            ->where('endpoint', '/iclock/cdata')
            ->where('method', 'POST')
            ->whereRaw("LOWER({$tableExpression}) = 'userinfo'")
            ->count();

        $querydata = ZktecoRawLog::query()
            ->where('device_sn', $deviceSn)
            ->where('endpoint', '/iclock/querydata')
            ->where('method', 'POST')
            ->count();

        return [
            'cdata_tabledata_user' => $tabledataUser,
            'cdata_userinfo' => $userinfo,
            'querydata' => $querydata,
        ];
    }

    private function applySectorScopeByDeviceSn(Builder $query, ?User $user = null): Builder
    {
        if (! $user || $this->accessControl->isPrivileged($user)) {
            return $query;
        }

        $allowedSns = AttendanceDevice::query()
            ->where('device_type', 'zkteco')
            ->where('status', 'approved');

        $this->applySectorScope($allowedSns, 'sector_id', $user);
        $sns = $allowedSns->pluck('device_sn')->filter()->values()->all();

        if ($sns === []) {
            return $query->whereRaw('1 = 0');
        }

        return $query->whereIn('device_sn', $sns);
    }

    private function applySectorScope(Builder $query, string $column, ?User $user = null): Builder
    {
        if ($user) {
            return $this->accessControl->applySectorScope($query, $column, $user);
        }

        return $this->accessControl->applySectorScope($query, $column);
    }

    private function applyAccessEventFilters(Builder $query, Request $request): void
    {
        $range = (string) $request->string('range', '');
        if ($range !== '') {
            $since = match ($range) {
                '1h' => now()->subHour(),
                '24h' => now()->subDay(),
                '7d' => now()->subDays(7),
                'today' => now()->startOfDay(),
                default => null,
            };

            if ($since !== null) {
                $query->where('event_time', '>=', $since);
            }
        }

        if ($request->filled('pin')) {
            $query->where('pin', (int) $request->integer('pin'));
        }

        if ($request->filled('direction')) {
            $direction = (string) $request->string('direction');
            $query->where(function (Builder $inner) use ($direction) {
                $inner->where('in_out_label', 'like', '%'.$direction.'%')
                    ->orWhere('in_out_status', 'like', '%'.$direction.'%');
            });
        }

        if ($request->filled('verify')) {
            $verify = (string) $request->string('verify');
            $query->where(function (Builder $inner) use ($verify) {
                $inner->where('verify_label', 'like', '%'.$verify.'%')
                    ->orWhere('verify_type', 'like', '%'.$verify.'%');
            });
        }

        if ($request->filled('search')) {
            $term = '%'.trim((string) $request->string('search')).'%';
            $query->where(function (Builder $inner) use ($term) {
                $inner->where('event_label', 'like', $term)
                    ->orWhere('device_sn', 'like', $term)
                    ->orWhere('verify_label', 'like', $term)
                    ->orWhere('in_out_label', 'like', $term)
                    ->orWhereRaw('CAST(pin AS TEXT) LIKE ?', [$term]);
            });
        }
    }

    private function applyDeviceUserFilters(Builder $query, Request $request): void
    {
        if ($request->filled('search')) {
            $term = '%'.trim((string) $request->string('search')).'%';
            $query->where(function (Builder $inner) use ($term) {
                $inner->where('name', 'like', $term)
                    ->orWhere('device_sn', 'like', $term)
                    ->orWhereRaw('CAST(pin AS TEXT) LIKE ?', [$term])
                    ->orWhereRaw('CAST(employee_id AS TEXT) LIKE ?', [$term]);
            });
        }

        $syncStatus = strtolower((string) $request->string('sync_status', ''));
        if ($syncStatus === '') {
            return;
        }

        $query->where(function (Builder $outer) use ($syncStatus) {
            if ($syncStatus === 'failed') {
                $outer->where('status', 'deleted')
                    ->orWhereExists(function ($exists) {
                        $exists->selectRaw('1')
                            ->from('zkteco_device_commands')
                            ->whereColumn('zkteco_device_commands.device_sn', 'zkteco_device_users.device_sn')
                            ->whereColumn('zkteco_device_commands.pin', 'zkteco_device_users.pin')
                            ->where('zkteco_device_commands.status', 'failed');
                    });

                return;
            }

            if ($syncStatus === 'syncing') {
                $outer->whereExists(function ($exists) {
                    $exists->selectRaw('1')
                        ->from('zkteco_device_commands')
                        ->whereColumn('zkteco_device_commands.device_sn', 'zkteco_device_users.device_sn')
                        ->whereColumn('zkteco_device_commands.pin', 'zkteco_device_users.pin')
                        ->whereIn('zkteco_device_commands.status', ['pending', 'sent']);
                });

                return;
            }

            if ($syncStatus === 'synced') {
                $outer->where('status', 'active')
                    ->whereNotExists(function ($exists) {
                        $exists->selectRaw('1')
                            ->from('zkteco_device_commands')
                            ->whereColumn('zkteco_device_commands.device_sn', 'zkteco_device_users.device_sn')
                            ->whereColumn('zkteco_device_commands.pin', 'zkteco_device_users.pin')
                            ->whereIn('zkteco_device_commands.status', ['pending', 'sent', 'failed']);
                    });

                return;
            }

            if ($syncStatus === 'pending') {
                $outer->where('status', '!=', 'deleted')
                    ->whereNotExists(function ($exists) {
                        $exists->selectRaw('1')
                            ->from('zkteco_device_commands')
                            ->whereColumn('zkteco_device_commands.device_sn', 'zkteco_device_users.device_sn')
                            ->whereColumn('zkteco_device_commands.pin', 'zkteco_device_users.pin');
                    });
            }
        });
    }
}
