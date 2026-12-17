<?php

namespace App\Services\Reports;

use App\Models\MobileFcmToken;
use App\Models\MobileLocationPing;
use App\Services\Erp\ErpLocalMasterDataReader;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class GeoPresenceQuery
{
    public function __construct(private ErpLocalMasterDataReader $localMaster) {}

    /**
     * @return array{
     *     generated_at: string,
     *     online: Collection<int, array<string, mixed>>,
     *     background: Collection<int, array<string, mixed>>,
     *     offline: Collection<int, array<string, mixed>>
     * }
     */
    public function classify(?Carbon $now = null): array
    {
        $now = ($now ?? Carbon::now())->copy()->timezone((string) config('app.timezone'));
        $onlineSeconds = max(60, (int) config('zkteco.geo.presence.online_seconds', 720));
        $backgroundSeconds = max($onlineSeconds, (int) config('zkteco.geo.presence.background_seconds', 2100));
        $lookbackHours = max(1, (int) config('zkteco.geo.presence.roster_lookback_hours', 24));

        $ids = $this->rosterEmployeeIds($now->copy()->subHours($lookbackHours));
        $latest = $this->latestPingsByEmployee($ids);
        $profiles = $this->localMaster->profilesByPins($ids);

        $online = collect();
        $background = collect();
        $offline = collect();

        foreach ($ids as $employeeId) {
            $row = $this->rowForEmployee($employeeId, $latest[$employeeId] ?? null, $profiles[$employeeId] ?? null, $now, $onlineSeconds, $backgroundSeconds);
            match ($row['state']) {
                'online' => $online->push($row),
                'background' => $background->push($row),
                default => $offline->push($row),
            };
        }

        $sorter = fn (array $a, array $b) => ($a['age_seconds'] ?? PHP_INT_MAX) <=> ($b['age_seconds'] ?? PHP_INT_MAX);

        return [
            'generated_at' => $now->toDateTimeString(),
            'online' => $online->sort($sorter)->values(),
            'background' => $background->sort($sorter)->values(),
            'offline' => $offline->sort($sorter)->values(),
        ];
    }

    /**
     * @param  array{sector_id?: int, department_id?: int, designation_id?: int, device_id?: string}  $masterData  narrows the options to employees of the selected sector/department/designation (or with pings from the selected device)
     * @return list<array{id: int, name: string, pin: int, label: string, search: string}>
     */
    public function employeeOptions(array $masterData = []): array
    {
        $pingIds = MobileLocationPing::query()
            ->where('employee_id', '>', 0)
            ->distinct()
            ->pluck('employee_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $ids = array_merge($this->rosterEmployeeIds(Carbon::now()->subDay()), $pingIds);

        return app(ReportEmployeeOptions::class)->all($ids, $masterData);
    }

    /**
     * @return list<int>
     */
    private function rosterEmployeeIds(Carbon $since): array
    {
        $fcmIds = MobileFcmToken::query()
            ->where('geo_tracking_enabled', true)
            ->where('employee_id', '>', 0)
            ->distinct()
            ->pluck('employee_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $pingIds = MobileLocationPing::query()
            ->where('captured_at', '>=', $since)
            ->where('employee_id', '>', 0)
            ->distinct()
            ->pluck('employee_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $ids = array_values(array_unique(array_filter(array_merge($fcmIds, $pingIds), fn (int $id) => $id > 0)));
        sort($ids);

        return $ids;
    }

    /**
     * @param  list<int>  $employeeIds
     * @return array<int, object{employee_id: int, captured_at: mixed, source: mixed}>
     */
    private function latestPingsByEmployee(array $employeeIds): array
    {
        if ($employeeIds === []) {
            return [];
        }

        $driver = DB::connection()->getDriverName();
        $query = MobileLocationPing::query()
            ->select(['employee_id', 'captured_at', 'source'])
            ->whereIn('employee_id', $employeeIds);

        if ($driver === 'pgsql') {
            $rows = $query
                ->distinct('employee_id')
                ->orderBy('employee_id')
                ->orderByDesc('captured_at')
                ->get();
        } else {
            $latestIds = MobileLocationPing::query()
                ->selectRaw('MAX(id) as id')
                ->whereIn('employee_id', $employeeIds)
                ->groupBy('employee_id')
                ->pluck('id');
            $rows = MobileLocationPing::query()
                ->select(['employee_id', 'captured_at', 'source'])
                ->whereIn('id', $latestIds)
                ->get();
        }

        $map = [];
        foreach ($rows as $row) {
            $map[(int) $row->employee_id] = $row;
        }

        return $map;
    }

    /**
     * @param  array{name?: string}|null  $profile
     * @return array<string, mixed>
     */
    private function rowForEmployee(
        int $employeeId,
        mixed $latest,
        ?array $profile,
        Carbon $now,
        int $onlineSeconds,
        int $backgroundSeconds,
    ): array {
        $name = trim((string) ($profile['name'] ?? '')) ?: "Employee #{$employeeId}";
        $label = $name.' (PIN '.$employeeId.')';
        $capturedAt = $latest?->captured_at ? Carbon::parse($latest->captured_at) : null;
        $source = strtolower(trim((string) ($latest->source ?? '')));
        $ageSeconds = $capturedAt ? max(0, $capturedAt->diffInSeconds($now, true)) : null;

        $state = 'offline';
        if ($ageSeconds !== null && $ageSeconds <= $onlineSeconds && $source === 'foreground') {
            $state = 'online';
        } elseif ($ageSeconds !== null && $ageSeconds <= $backgroundSeconds) {
            $state = 'background';
        }

        return [
            'employee_id' => $employeeId,
            'employee_name' => $name,
            'label' => $label,
            'source' => $source !== '' ? $source : null,
            'last_ping' => $capturedAt?->toDateTimeString(),
            'age_seconds' => $ageSeconds,
            'duration_label' => $this->durationLabel($capturedAt, $now, $state),
            'state' => $state,
        ];
    }

    private function durationLabel(?Carbon $capturedAt, Carbon $now, string $state): string
    {
        if ($capturedAt === null) {
            return 'never';
        }

        $human = $capturedAt->diffForHumans($now);

        return match ($state) {
            'offline' => 'last ping '.$human,
            default => 'seen '.$human,
        };
    }
}
