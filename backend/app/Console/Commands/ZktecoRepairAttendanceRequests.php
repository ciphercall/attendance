<?php

namespace App\Console\Commands;

use App\Models\AttendanceDevice;
use App\Models\AttendanceRequest;
use App\Models\ErpEmployee;
use App\Models\ZktecoAccessEvent;
use App\Models\ZktecoDeviceUser;
use App\Services\Attendance\AttendanceRequestDayMerger;
use App\Services\Erp\ErpApiClient;
use App\Services\Erp\ErpMasterDataSyncService;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class ZktecoRepairAttendanceRequests extends Command
{
    protected $signature = 'zkteco:repair-attendance-requests
        {--from= : Only repair requests on or after this date (Y-m-d)}
        {--to= : Only repair requests on or before this date (Y-m-d)}
        {--days= : Only repair requests within the last N days (request_date or created_at)}
        {--employee-id= : Only repair requests for this device PIN / employee_id (comma-separated)}
        {--skip-enrich : Skip ERP sector/metadata enrichment phase}
        {--skip-master-sync : Skip ERP master-data sync (sectors/employees)}
        {--clamp-future : Shift future-dated requests+events back when created_at is today/yesterday (maintenance)}
        {--no-clamp-receive-time : Skip receive-time clamp even when config enables it}
        {--pretend : Show changes without writing}
        {--force : Apply changes (required when not using --pretend)}';

    protected $description = 'Rebuild zkteco attendance request dates/times from access events, sync ERP master data, and warm enrichment caches';

    public function handle(ErpApiClient $erp, ErpMasterDataSyncService $masterSync): int
    {
        $pretend = (bool) $this->option('pretend');
        $force = (bool) $this->option('force');

        if (! $pretend && ! $force) {
            $this->error('Refusing to write without --force. Use --pretend to preview changes first.');

            return self::FAILURE;
        }

        $timezone = (string) config('app.timezone');
        $clampFuture = (bool) $this->option('clamp-future')
            || (bool) config('zkteco.attendance_repair.clamp_future', false);
        $clampReceiveTime = ! (bool) $this->option('no-clamp-receive-time')
            && (bool) config('zkteco.attendance_repair.clamp_receive_time', true);
        $query = $this->baseRequestQuery($timezone);
        $daysWindow = $this->resolvedDaysWindow($timezone);

        $scanned = 0;
        $changed = 0;
        $skipped = 0;
        $clamped = 0;
        $receiveClamped = 0;
        $sanitizedOut = 0;
        $sanitizedMidnightIn = 0;
        $changedPins = [];

        (clone $query)->chunkById(200, function ($requests) use (
            &$scanned,
            &$changed,
            &$skipped,
            &$clamped,
            &$receiveClamped,
            &$sanitizedOut,
            &$sanitizedMidnightIn,
            &$changedPins,
            $pretend,
            $timezone,
            $clampFuture,
            $clampReceiveTime
        ) {
            foreach ($requests as $request) {
                $scanned++;
                $repair = $this->repairPlanForRequest($request, $timezone);
                $clampTag = '';

                if ($repair === null && $clampReceiveTime) {
                    $repair = $this->clampReceiveTimePlanForRequest($request, $timezone);
                    if ($repair !== null) {
                        $clampTag = ' [clamp-receive-time]';
                    }
                }

                if ($repair === null && $clampFuture) {
                    $repair = $this->clampFuturePlanForRequest($request, $timezone);
                    if ($repair !== null) {
                        $clampTag = ' [clamp-future]';
                    }
                }

                // Compose sanitizers on top of rebuild/clamp (not only when rebuild is null).
                $probe = $request->replicate();
                $probe->id = $request->id;
                $probe->exists = true;
                $isDiscard = is_array($repair) && ! empty($repair['discard']);
                if ($repair !== null && ! $isDiscard) {
                    $probe->request_date = $repair['request_date'];
                    $probe->requested_in_time = $repair['requested_in_time'];
                    $probe->requested_out_time = $repair['requested_out_time'];
                }

                $clampEventIds = $repair['clamp_event_ids'] ?? null;
                $clampDays = $repair['clamp_days'] ?? null;

                if (! $isDiscard) {
                    $sanitizeOut = $this->sanitizePrematureOutPlan($probe, $timezone);
                    if ($sanitizeOut !== null) {
                        $repair = array_merge($repair ?? [], $sanitizeOut);
                        $clampTag .= ' [sanitize-out]';
                        $sanitizedOut++;
                        $probe->requested_out_time = null;
                    }

                    $sanitizeMidnight = $this->sanitizeBogusMidnightInPlan($probe, $timezone);
                    if ($sanitizeMidnight !== null) {
                        $repair = array_merge($repair ?? [], $sanitizeMidnight);
                        $clampTag .= ' [sanitize-midnight-in]';
                        $sanitizedMidnightIn++;
                    }
                } else {
                    $clampTag .= ' [discard-dump-replay]';
                }

                if ($repair !== null) {
                    if ($clampEventIds !== null) {
                        $repair['clamp_event_ids'] = $clampEventIds;
                    }
                    if ($clampDays !== null) {
                        $repair['clamp_days'] = $clampDays;
                    }
                }

                if ($repair === null) {
                    $skipped++;

                    continue;
                }

                $changed++;
                if (str_contains($clampTag, 'clamp-receive-time')) {
                    $receiveClamped++;
                }
                if (str_contains($clampTag, 'clamp-future')) {
                    $clamped++;
                }
                $changedPins[] = (int) $request->employee_id;
                if (! empty($repair['discard'])) {
                    $this->line(sprintf(
                        'Request #%d pin=%d %s -> discard [discard-dump-replay]',
                        $request->id,
                        $request->employee_id,
                        Carbon::parse($request->request_date)->toDateString()
                    ));
                } else {
                    $this->line(sprintf(
                        'Request #%d pin=%d %s -> date=%s in=%s out=%s%s',
                        $request->id,
                        $request->employee_id,
                        Carbon::parse($request->request_date)->toDateString(),
                        $repair['request_date'],
                        $repair['requested_in_time'],
                        $repair['requested_out_time'] ?? 'null',
                        $clampTag
                    ));
                }

                if ($pretend) {
                    continue;
                }

                $this->persistRepairedRequest($request, $repair);
            }
        });

        $mode = $pretend ? 'Pretend' : 'Applied';
        $summary = sprintf(
            '%s: scanned=%d changed=%d receive_clamped=%d clamped=%d sanitized_out=%d sanitized_midnight_in=%d skipped=%d',
            $mode,
            $scanned,
            $changed,
            $receiveClamped,
            $clamped,
            $sanitizedOut,
            $sanitizedMidnightIn,
            $skipped
        );
        $this->info($summary);

        $masterSyncStats = [
            'enabled' => false,
            'sectors' => 0,
            'departments' => 0,
            'designations' => 0,
            'employees' => 0,
            'warmed' => 0,
        ];

        $shouldMasterSync = ! (bool) $this->option('skip-master-sync')
            && (bool) config('zkteco.attendance_repair.master_sync_enabled', true)
            && $erp->isEnabled();

        if ($shouldMasterSync) {
            try {
                $masterSyncStats = array_merge(
                    ['enabled' => true],
                    $masterSync->sync(config('erp.token'), $pretend)
                );
                $this->info(sprintf(
                    '%s master sync: sectors=%d departments=%d designations=%d employees=%d warmed=%d',
                    $mode,
                    $masterSyncStats['sectors'],
                    $masterSyncStats['departments'],
                    $masterSyncStats['designations'],
                    $masterSyncStats['employees'],
                    $masterSyncStats['warmed']
                ));
            } catch (\Throwable $exception) {
                $this->warn('ERP master sync failed: '.$exception->getMessage());
                Log::warning('zkteco:repair-attendance-requests master sync failed', [
                    'message' => $exception->getMessage(),
                ]);
            }
        }

        $enrichStats = [
            'enabled' => false,
            'pins_considered' => 0,
            'pins_warmed' => 0,
            'sector_backfills' => 0,
            'sector_planned' => 0,
            'metadata_backfills' => 0,
            'metadata_still_incomplete' => 0,
        ];

        $shouldEnrich = ! (bool) $this->option('skip-enrich')
            && (bool) config('zkteco.attendance_repair.enrich_enabled', true);

        if ($shouldEnrich) {
            try {
                $enrichStats = $this->enrichRequests($query, $erp, $pretend);
                $this->info(sprintf(
                    '%s enrich: pins_considered=%d pins_warmed=%d sector_backfills=%d metadata_backfills=%d metadata_still_incomplete=%d',
                    $mode,
                    $enrichStats['pins_considered'],
                    $enrichStats['pins_warmed'],
                    $pretend ? $enrichStats['sector_planned'] : $enrichStats['sector_backfills'],
                    $enrichStats['metadata_backfills'],
                    $enrichStats['metadata_still_incomplete']
                ));
            } catch (\Throwable $exception) {
                Log::warning('zkteco:repair-attendance-requests enrich failed', [
                    'error' => $exception->getMessage(),
                ]);
                $this->warn('ERP enrichment failed; date/time repair still applied.');
            }
        }

        if (! $pretend) {
            $samplePins = array_slice(array_values(array_unique($changedPins)), 0, 20);
            Log::info('zkteco:repair-attendance-requests finished', [
                'scanned' => $scanned,
                'changed' => $changed,
                'receive_clamped' => $receiveClamped,
                'clamped' => $clamped,
                'skipped' => $skipped,
                'clamp_receive_time' => $clampReceiveTime,
                'clamp_future' => $clampFuture,
                'sample_pins' => $samplePins,
                'days' => $daysWindow,
                'master_sync' => $masterSyncStats,
                'enrich' => $enrichStats,
            ]);
        }

        return self::SUCCESS;
    }

    private function baseRequestQuery(string $timezone): Builder
    {
        $query = AttendanceRequest::query()
            ->where('device_type', 'zkteco')
            ->orderBy('request_date')
            ->orderBy('employee_id');

        if ($this->option('from')) {
            $query->whereDate('request_date', '>=', $this->option('from'));
        }

        if ($this->option('to')) {
            $query->whereDate('request_date', '<=', $this->option('to'));
        }

        $daysWindow = $this->resolvedDaysWindow($timezone);
        if ($daysWindow !== null) {
            $since = Carbon::now($timezone)->subDays($daysWindow)->startOfDay();
            $query->where(function ($builder) use ($since) {
                $builder->whereDate('request_date', '>=', $since->toDateString())
                    ->orWhere('created_at', '>=', $since);
            });
        }

        if ($this->option('employee-id')) {
            $pins = collect(preg_split('/[,\s]+/', (string) $this->option('employee-id'), -1, PREG_SPLIT_NO_EMPTY))
                ->map(fn ($value) => (int) $value)
                ->filter(fn (int $pin) => $pin > 0)
                ->unique()
                ->values()
                ->all();
            if ($pins !== []) {
                $query->whereIn('employee_id', $pins);
            }
        }

        return $query;
    }

    private function resolvedDaysWindow(string $timezone): ?int
    {
        $daysOption = $this->option('days');
        if ($daysOption === null || $daysOption === '') {
            return null;
        }

        return max(1, (int) $daysOption);
    }

    /**
     * @return array{
     *     enabled: bool,
     *     pins_considered: int,
     *     pins_warmed: int,
     *     sector_backfills: int,
     *     sector_planned: int,
     *     metadata_backfills: int,
     *     metadata_still_incomplete: int
     * }
     */
    private function enrichRequests(Builder $query, ErpApiClient $erp, bool $pretend): array
    {
        $stats = [
            'enabled' => true,
            'pins_considered' => 0,
            'pins_warmed' => 0,
            'sector_backfills' => 0,
            'sector_planned' => 0,
            'metadata_backfills' => 0,
            'metadata_still_incomplete' => 0,
        ];

        if (! $erp->isEnabled()) {
            $this->warn('ERP API disabled; skipping enrichment phase.');

            return $stats;
        }

        $maxPins = max(1, (int) config('zkteco.attendance_repair.enrich_max_pins_per_run', 150));
        $rows = (clone $query)
            ->get(['id', 'employee_id', 'sector_id', 'device_identifier']);

        $pinsNeedingWarm = [];
        $nullSectorByPin = [];

        foreach ($rows as $request) {
            $pin = (int) $request->employee_id;
            if ($pin <= 0) {
                continue;
            }

            if ($request->sector_id === null || (int) $request->sector_id <= 0) {
                $nullSectorByPin[$pin][] = (int) $request->id;
            }

            if ($erp->zktecoPinNeedsEnrichment($pin)) {
                $pinsNeedingWarm[$pin] = true;
            }
        }

        $pinsToWarm = array_slice(array_map('intval', array_keys($pinsNeedingWarm)), 0, $maxPins);
        $stats['pins_considered'] = count($pinsToWarm);

        $resolved = [];
        if ($pinsToWarm !== []) {
            if ($pretend) {
                foreach ($pinsToWarm as $pin) {
                    $this->line(sprintf('Enrich pin=%d -> warm ERP profile cache', $pin));
                }
                $stats['pins_warmed'] = count($pinsToWarm);
            } else {
                $timeout = max(1, (int) config('erp.timeout', 15));
                $resolved = $erp->resolveEmployeeProfilesByZktecoPins(
                    null,
                    $pinsToWarm,
                    $timeout,
                    refetchIncomplete: true
                );
                $stats['pins_warmed'] = $erp->warmEmployeeProfilesFromZktecoPinResults($resolved);
                foreach ($resolved as $pin => $profile) {
                    $this->line(sprintf(
                        'Enriched pin=%d name=%s designation=%s department=%s sectorId=%s',
                        $pin,
                        $profile['name'] ?? '',
                        $profile['designation'] ?? 'null',
                        $profile['department'] ?? 'null',
                        $profile['sectorId'] ?? 'null'
                    ));
                }
            }
        }

        $allPins = [];
        $pinSectorMap = [];
        foreach ($rows as $request) {
            $pin = (int) $request->employee_id;
            if ($pin <= 0) {
                continue;
            }

            $allPins[$pin] = true;
            if (($request->sector_id ?? null) !== null && (int) $request->sector_id > 0) {
                $pinSectorMap[$pin] = (int) $request->sector_id;
            }
        }

        $metadataProfiles = [];
        $pinsNeedingResolve = [];
        foreach (array_map('intval', array_keys($allPins)) as $pin) {
            if (isset($resolved[$pin])) {
                $metadataProfiles[$pin] = $this->normalizeResolvePinProfile($pin, $resolved[$pin]);
            } else {
                $pinsNeedingResolve[] = $pin;
            }
        }

        if ($pinsNeedingResolve !== [] && ! $pretend) {
            $timeout = max(1, (int) config('erp.timeout', 15));
            $extraResolved = $erp->resolveEmployeeProfilesByZktecoPins(
                null,
                $pinsNeedingResolve,
                $timeout,
                refetchIncomplete: true
            );
            foreach ($extraResolved as $pin => $profile) {
                $metadataProfiles[(int) $pin] = $this->normalizeResolvePinProfile((int) $pin, $profile);
            }
        }

        $incompleteHints = [];
        foreach (array_map('intval', array_keys($allPins)) as $pin) {
            $profile = $metadataProfiles[$pin] ?? null;
            $name = trim((string) ($profile['name'] ?? ''));
            if ($name === '' || $this->employeeProfileHasMetadata($profile)) {
                continue;
            }

            $sectorId = $pinSectorMap[$pin] ?? (int) ($profile['sector_id'] ?? 0);
            if ($sectorId <= 0) {
                continue;
            }

            $incompleteHints[] = [
                'pin' => $pin,
                'sector_id' => $sectorId,
                'name' => $name,
            ];
        }

        if ($incompleteHints !== []) {
            if ($pretend) {
                foreach ($incompleteHints as $hint) {
                    $this->line(sprintf(
                        'Enrich pin=%d -> metadata backfill by name (%s)',
                        $hint['pin'],
                        $hint['name']
                    ));
                }
            } else {
                $beforeComplete = [];
                foreach ($incompleteHints as $hint) {
                    $pin = (int) $hint['pin'];
                    $beforeComplete[$pin] = $this->employeeProfileHasMetadata($metadataProfiles[$pin] ?? null);
                }

                $erp->enrichEmployeeProfilesByNames(null, $incompleteHints, $metadataProfiles);

                foreach ($incompleteHints as $hint) {
                    $pin = (int) $hint['pin'];
                    $profile = $metadataProfiles[$pin] ?? null;
                    if ($profile === null) {
                        continue;
                    }

                    if (! $beforeComplete[$pin] && $this->employeeProfileHasMetadata($profile)) {
                        $stats['metadata_backfills']++;
                        $this->line(sprintf(
                            'Metadata backfill pin=%d designation=%s department=%s',
                            $pin,
                            $profile['designation'] ?? 'null',
                            $profile['department'] ?? 'null'
                        ));
                    }

                    if ($this->persistErpEmployeeMirror($pin, $profile)) {
                        $erp->warmEmployeeProfilesFromZktecoPinResults([
                            $pin => [
                                'employeeId' => (int) ($profile['erp_employee_id'] ?? $pin),
                                'emp_id' => $profile['emp_id'] ?? null,
                                'name' => $profile['name'],
                                'designation' => $profile['designation'] ?? null,
                                'department' => $profile['department'] ?? null,
                                'sectorId' => $profile['sector_id'] ?? null,
                            ],
                        ]);
                    }
                }
            }
        }

        foreach (array_map('intval', array_keys($allPins)) as $pin) {
            $profile = $metadataProfiles[$pin] ?? null;
            if ($profile === null || trim((string) ($profile['name'] ?? '')) === '') {
                continue;
            }

            if ($this->employeeProfileHasMetadata($profile)) {
                continue;
            }

            $stats['metadata_still_incomplete']++;
            $this->line(sprintf(
                'Metadata still incomplete pin=%d name=%s (check ERP approved EmployeeFacility)',
                $pin,
                $profile['name']
            ));
        }

        if (! $pretend) {
            foreach ($metadataProfiles as $pin => $profile) {
                if ($this->employeeProfileHasMetadata($profile)) {
                    $this->persistErpEmployeeMirror((int) $pin, $profile);
                }
            }
        }

        // Sector backfill for null sector_id rows (never overwrite non-null).
        $deviceSectorCache = [];
        $deviceUserSectorCache = [];

        foreach ($rows as $request) {
            if ($request->sector_id !== null && (int) $request->sector_id > 0) {
                continue;
            }

            $pin = (int) $request->employee_id;
            $sectorId = null;

            $deviceSn = filled($request->device_identifier) ? (string) $request->device_identifier : '';
            if ($deviceSn !== '') {
                if (! array_key_exists($deviceSn, $deviceSectorCache)) {
                    $device = AttendanceDevice::query()
                        ->where('device_type', 'zkteco')
                        ->where('status', 'approved')
                        ->where(function ($builder) use ($deviceSn) {
                            $builder->where('device_sn', $deviceSn)
                                ->orWhere('device_identifier', $deviceSn);
                        })
                        ->first(['sector_id']);
                    $deviceSectorCache[$deviceSn] = $device?->sector_id ? (int) $device->sector_id : null;
                }
                $sectorId = $deviceSectorCache[$deviceSn];
            }

            if (($sectorId === null || $sectorId <= 0) && isset($resolved[$pin]['sectorId'])) {
                $sectorId = (int) $resolved[$pin]['sectorId'];
            }

            if ($sectorId === null || $sectorId <= 0) {
                if (! array_key_exists($pin, $deviceUserSectorCache)) {
                    $deviceUserSectorCache[$pin] = ZktecoDeviceUser::query()
                        ->where('pin', (string) $pin)
                        ->whereNotNull('sector_id')
                        ->where('sector_id', '>', 0)
                        ->value('sector_id');
                    $deviceUserSectorCache[$pin] = $deviceUserSectorCache[$pin] !== null
                        ? (int) $deviceUserSectorCache[$pin]
                        : null;
                }
                $sectorId = $deviceUserSectorCache[$pin];
            }

            if ($sectorId === null || $sectorId <= 0) {
                $sectorId = ErpEmployee::query()
                    ->where(function ($builder) use ($pin) {
                        $builder->where('pin', $pin)->orWhere('erp_employee_id', $pin);
                    })
                    ->whereNotNull('sector_id')
                    ->where('sector_id', '>', 0)
                    ->value('sector_id');
                $sectorId = $sectorId !== null ? (int) $sectorId : null;
            }

            if ($sectorId === null || $sectorId <= 0) {
                continue;
            }

            $stats['sector_planned']++;
            $this->line(sprintf(
                'Request #%d pin=%d sector_id null -> %d',
                $request->id,
                $pin,
                $sectorId
            ));

            if ($pretend) {
                continue;
            }

            $updated = AttendanceRequest::query()
                ->whereKey($request->id)
                ->where(function ($builder) {
                    $builder->whereNull('sector_id')->orWhere('sector_id', '<=', 0);
                })
                ->update(['sector_id' => $sectorId]);

            if ($updated > 0) {
                $stats['sector_backfills']++;
            }
        }

        return $stats;
    }

    /**
     * @return array{
     *     request_date: string,
     *     requested_in_time: string,
     *     requested_out_time: string|null,
     *     clamp_days?: int,
     *     clamp_event_ids?: list<int>
     * }|null
     */
    private function repairPlanForRequest(AttendanceRequest $request, string $timezone): ?array
    {
        $pin = (int) $request->employee_id;
        if ($pin <= 0) {
            return null;
        }

        $today = Carbon::now($timezone)->toDateString();
        $requestDate = Carbon::parse($request->request_date, $timezone)->startOfDay();
        $createdDate = $request->created_at
            ? Carbon::parse($request->created_at, $timezone)->startOfDay()
            : null;

        $windowStart = $requestDate->copy()->subDays(3);
        $windowEnd = $requestDate->copy()->addDays(3)->endOfDay();
        if ($createdDate !== null) {
            $windowStart = $windowStart->min($createdDate->copy()->subDays(3));
            $windowEnd = $windowEnd->max($createdDate->copy()->addDays(3)->endOfDay());
        }

        $eventsQuery = ZktecoAccessEvent::query()
            ->where('pin', $pin)
            ->where('event_category', 'access')
            ->whereBetween('event_time', [$windowStart->toDateTimeString(), $windowEnd->toDateTimeString()])
            ->orderBy('event_time');

        if (filled($request->device_identifier)) {
            $eventsQuery->where('device_sn', (string) $request->device_identifier);
        }

        /** @var Collection<int, array{time: Carbon, in_out_status: int, recorded_at: Carbon|null, source: string, day_shifted: bool}> $eventRows */
        $eventRows = $eventsQuery
            ->get(['event_time', 'in_out_status', 'recorded_at', 'source', 'payload'])
            ->map(fn (ZktecoAccessEvent $event) => $this->mapAccessEventRow($event, $timezone))
            ->filter(fn (array $row) => ! $this->isUnusableMachinePunchTime($row['time'], $row['recorded_at'], $timezone))
            ->values();

        if ($eventRows->isEmpty()) {
            return null;
        }

        $targetIn = $request->requested_in_time
            ? Carbon::parse($request->requested_in_time)->timezone($timezone)
            : null;
        $targetOut = $request->requested_out_time
            ? Carbon::parse($request->requested_out_time)->timezone($timezone)
            : null;

        $byDay = $eventRows->groupBy(fn (array $row) => $row['time']->toDateString());

        $requestDayKey = $requestDate->toDateString();
        $requestDayRows = $byDay->get($requestDayKey, collect())->values();
        $requestDayTimes = $requestDayRows->map(fn (array $row) => $row['time'])->values();
        $requestDayInMatch = $this->bestClockMatchScore($requestDayTimes, $targetIn);
        $requestIsFuture = $requestDayKey > $today;

        // Exact in-clock match on request_date: keep that day unless it is a future civil
        // date and another in-window day also has an exact in-clock match.
        if ($requestDayRows->isNotEmpty() && $requestDayInMatch >= 100) {
            $otherStrongDay = false;
            if ($requestIsFuture) {
                foreach ($byDay as $day => $dayRows) {
                    if ((string) $day === $requestDayKey) {
                        continue;
                    }
                    $dayTimes = $dayRows->map(fn (array $row) => $row['time'])->values();
                    if ($this->bestClockMatchScore($dayTimes, $targetIn) >= 100) {
                        $otherStrongDay = true;
                        break;
                    }
                }
            }

            if (! $otherStrongDay) {
                return $this->planFromDayEvents($request, $requestDayRows, $timezone);
            }
        }

        $bestDay = null;
        $bestScore = null;
        $bestRows = null;

        foreach ($byDay as $day => $dayRows) {
            /** @var Collection<int, array{time: Carbon, in_out_status: int}> $dayRows */
            $dayRows = $dayRows->sortBy(fn (array $row) => $row['time']->timestamp)->values();
            $dayTimes = $dayRows->map(fn (array $row) => $row['time'])->values();
            $score = $this->scoreDay($dayTimes, $targetIn, $targetOut, (string) $day, $requestDate, $createdDate, $today);

            if ($bestScore === null || $score > $bestScore) {
                $bestScore = $score;
                $bestDay = (string) $day;
                $bestRows = $dayRows;
            }
        }

        if ($bestRows === null || $bestRows->isEmpty() || $bestScore === null || $bestScore < 60) {
            return null;
        }

        return $this->planFromDayEvents($request, $bestRows, $timezone);
    }

    /**
     * When request_date and all candidate events sit after today, shift them back by
     * (request_date - today) days if created_at is today or yesterday (Dhaka civil).
     *
     * @return array{
     *     request_date: string,
     *     requested_in_time: string,
     *     requested_out_time: string|null,
     *     clamp_days: int,
     *     clamp_event_ids: list<int>
     * }|null
     */
    private function clampFuturePlanForRequest(AttendanceRequest $request, string $timezone): ?array
    {
        $pin = (int) $request->employee_id;
        if ($pin <= 0) {
            return null;
        }

        $today = Carbon::now($timezone)->startOfDay();
        $requestDate = Carbon::parse($request->request_date, $timezone)->startOfDay();
        if ($requestDate->lte($today)) {
            return null;
        }

        $createdDate = $request->created_at
            ? Carbon::parse($request->created_at, $timezone)->startOfDay()
            : null;
        if ($createdDate === null) {
            return null;
        }

        $yesterday = $today->copy()->subDay();
        if ($createdDate->lt($yesterday) || $createdDate->gt($today)) {
            return null;
        }

        $windowStart = $requestDate->copy()->subDays(3);
        $windowEnd = $requestDate->copy()->addDays(3)->endOfDay();
        $windowStart = $windowStart->min($createdDate->copy()->subDays(3));
        $windowEnd = $windowEnd->max($createdDate->copy()->addDays(3)->endOfDay());

        $eventsQuery = ZktecoAccessEvent::query()
            ->where('pin', $pin)
            ->where('event_category', 'access')
            ->whereBetween('event_time', [$windowStart->toDateTimeString(), $windowEnd->toDateTimeString()])
            ->orderBy('event_time');

        if (filled($request->device_identifier)) {
            $eventsQuery->where('device_sn', (string) $request->device_identifier);
        }

        $events = $eventsQuery->get(['id', 'event_time']);
        if ($events->isEmpty()) {
            return null;
        }

        $todayKey = $today->toDateString();
        foreach ($events as $event) {
            $eventDay = Carbon::parse($event->event_time, $timezone)->toDateString();
            if ($eventDay <= $todayKey) {
                return null;
            }
        }

        $deltaDays = (int) $today->diffInDays($requestDate);
        if ($deltaDays < 1) {
            return null;
        }

        $inTime = $request->requested_in_time
            ? Carbon::parse($request->requested_in_time, $timezone)->subDays($deltaDays)
            : Carbon::parse($events->first()->event_time, $timezone)->subDays($deltaDays);
        $outTime = $request->requested_out_time
            ? Carbon::parse($request->requested_out_time, $timezone)->subDays($deltaDays)
            : null;

        $newDate = $requestDate->copy()->subDays($deltaDays)->toDateString();
        $newIn = $inTime->toDateTimeString();
        $newOut = $outTime?->toDateTimeString();

        $currentDate = $requestDate->toDateString();
        $currentIn = $request->requested_in_time?->format('Y-m-d H:i:s');
        $currentOut = $request->requested_out_time?->format('Y-m-d H:i:s');

        if ($currentDate === $newDate && $currentIn === $newIn && $currentOut === $newOut) {
            return null;
        }

        return [
            'request_date' => $newDate,
            'requested_in_time' => $newIn,
            'requested_out_time' => $newOut,
            'clamp_days' => $deltaDays,
            'clamp_event_ids' => $events->pluck('id')->map(fn ($id) => (int) $id)->values()->all(),
        ];
    }

    /**
     * When event_time civil day is ahead of recorded_at for all matching events, shift
     * request + events back by the common delta (device clock skew cluster).
     *
     * @return array{
     *     request_date: string,
     *     requested_in_time: string,
     *     requested_out_time: string|null,
     *     clamp_days: int,
     *     clamp_event_ids: list<int>
     * }|null
     */
    private function clampReceiveTimePlanForRequest(AttendanceRequest $request, string $timezone): ?array
    {
        $pin = (int) $request->employee_id;
        if ($pin <= 0) {
            return null;
        }

        $requestDate = Carbon::parse($request->request_date, $timezone)->startOfDay();
        $createdDate = $request->created_at
            ? Carbon::parse($request->created_at, $timezone)->startOfDay()
            : null;

        $windowStart = $requestDate->copy()->subDays(3);
        $windowEnd = $requestDate->copy()->addDays(3)->endOfDay();
        if ($createdDate !== null) {
            $windowStart = $windowStart->min($createdDate->copy()->subDays(3));
            $windowEnd = $windowEnd->max($createdDate->copy()->addDays(3)->endOfDay());
        }

        $eventsQuery = ZktecoAccessEvent::query()
            ->where('pin', $pin)
            ->where('event_category', 'access')
            ->whereBetween('event_time', [$windowStart->toDateTimeString(), $windowEnd->toDateTimeString()])
            ->whereNotNull('recorded_at')
            ->orderBy('event_time');

        if (filled($request->device_identifier)) {
            $eventsQuery->where('device_sn', (string) $request->device_identifier);
        }

        $events = $eventsQuery->get(['id', 'event_time', 'recorded_at']);
        $requestDayKey = $requestDate->toDateString();

        /** @var \Illuminate\Support\Collection<int, ZktecoAccessEvent> $cluster */
        $cluster = $events->filter(function (ZktecoAccessEvent $event) use ($timezone, $requestDayKey) {
            return Carbon::parse($event->event_time, $timezone)->toDateString() === $requestDayKey;
        })->values();

        if ($cluster->isEmpty()) {
            return null;
        }

        $deltaDays = null;

        foreach ($cluster as $event) {
            $eventDay = Carbon::parse($event->event_time, $timezone)->startOfDay();
            $recordedDay = Carbon::parse($event->recorded_at, $timezone)->startOfDay();

            if ($eventDay->lte($recordedDay)) {
                return null;
            }

            $eventDelta = (int) $recordedDay->diffInDays($eventDay);
            if ($eventDelta < 1) {
                return null;
            }

            if ($deltaDays === null) {
                $deltaDays = $eventDelta;
            } elseif ($deltaDays !== $eventDelta) {
                return null;
            }
        }

        if ($deltaDays === null || $deltaDays < 1) {
            return null;
        }

        /** @var Carbon $minRecordedDay */
        $minRecordedDay = $cluster
            ->map(fn (ZktecoAccessEvent $event) => Carbon::parse($event->recorded_at, $timezone)->startOfDay())
            ->sortBy(fn (Carbon $day) => $day->timestamp)
            ->first();

        $alignedRequestDate = $minRecordedDay->copy()->addDays($deltaDays)->toDateString();
        if ($alignedRequestDate !== $requestDayKey) {
            return null;
        }

        $inTime = $request->requested_in_time
            ? Carbon::parse($request->requested_in_time, $timezone)->subDays($deltaDays)
            : Carbon::parse($cluster->first()->event_time, $timezone)->subDays($deltaDays);
        $outTime = $request->requested_out_time
            ? Carbon::parse($request->requested_out_time, $timezone)->subDays($deltaDays)
            : null;

        $newDate = $requestDate->copy()->subDays($deltaDays)->toDateString();
        $newIn = $inTime->toDateTimeString();
        $newOut = $outTime?->toDateTimeString();

        $currentDate = $requestDate->toDateString();
        $currentIn = $request->requested_in_time?->format('Y-m-d H:i:s');
        $currentOut = $request->requested_out_time?->format('Y-m-d H:i:s');

        if ($currentDate === $newDate && $currentIn === $newIn && $currentOut === $newOut) {
            return null;
        }

        return [
            'request_date' => $newDate,
            'requested_in_time' => $newIn,
            'requested_out_time' => $newOut,
            'clamp_days' => $deltaDays,
            'clamp_event_ids' => $cluster->pluck('id')->map(fn ($id) => (int) $id)->values()->all(),
        ];
    }

    /**
     * @param  array{request_date?: string, requested_in_time?: string|null, requested_out_time?: string|null, discard?: bool, clamp_event_ids?: list<int>, clamp_days?: int}  $repair
     */
    private function persistRepairedRequest(AttendanceRequest $request, array $repair): void
    {
        if (! empty($repair['discard'])) {
            $this->persistDiscardDumpReplay($request);

            return;
        }

        $attempt = function () use ($request, $repair): void {
            DB::transaction(function () use ($request, $repair): void {
                if (! empty($repair['clamp_event_ids']) && ! empty($repair['clamp_days'])) {
                    $this->shiftAccessEventsByDays(
                        $repair['clamp_event_ids'],
                        (int) $repair['clamp_days']
                    );
                }

                $this->writeRepairedRequest($request, $repair);
            });
        };

        try {
            $attempt();
        } catch (UniqueConstraintViolationException) {
            $request->refresh();
            $attempt();
        }
    }

    /**
     * @param  array{request_date: string, requested_in_time: string, requested_out_time: string|null}  $repair
     */
    private function writeRepairedRequest(AttendanceRequest $request, array $repair): void
    {
        $newDate = Carbon::parse((string) $repair['request_date'])->toDateString();
        $currentDate = Carbon::parse($request->request_date)->toDateString();

        if ($newDate !== $currentDate) {
            $destination = $this->dayMerger()->destinationFor(
                (int) $request->employee_id,
                $newDate,
                (int) $request->id
            );
            if ($destination !== null) {
                $this->dayMerger()->mergeRepairInto($destination, $request, $repair);
                $sourceId = (int) $request->id;
                $request->delete();
                $this->overlayDestinationDayEvents($destination, (string) config('app.timezone'));
                $this->line(sprintf(
                    'Merged request #%d into #%d on %s',
                    $sourceId,
                    $destination->id,
                    $newDate
                ));

                return;
            }
        }

        $request->request_date = $repair['request_date'];
        $request->requested_in_time = $repair['requested_in_time'];
        $request->requested_out_time = $repair['requested_out_time'];
        $request->save();
    }

    private function dayMerger(): AttendanceRequestDayMerger
    {
        return app(AttendanceRequestDayMerger::class);
    }

    private function overlayDestinationDayEvents(AttendanceRequest $destination, string $timezone): void
    {
        $destination->refresh();
        $hadOut = $destination->requested_out_time !== null;
        $pin = (int) $destination->employee_id;
        $dayStart = Carbon::parse($destination->request_date, $timezone)->startOfDay();
        $dayEnd = $dayStart->copy()->endOfDay();

        $eventRows = ZktecoAccessEvent::query()
            ->where('pin', $pin)
            ->where('event_category', 'access')
            ->whereBetween('event_time', [$dayStart->toDateTimeString(), $dayEnd->toDateTimeString()])
            ->orderBy('event_time')
            ->get(['event_time', 'in_out_status', 'recorded_at', 'source', 'payload'])
            ->map(fn (ZktecoAccessEvent $event) => $this->mapAccessEventRow($event, $timezone))
            ->filter(fn (array $row) => ! $this->isUnusableMachinePunchTime($row['time'], $row['recorded_at'], $timezone))
            ->values();

        if ($eventRows->isEmpty()) {
            return;
        }

        $plan = $this->planFromDayEvents($destination, $eventRows, $timezone);
        if ($plan === null || ! empty($plan['discard'])) {
            return;
        }

        $destination->requested_in_time = $this->dayMerger()->earliestTime([
            $destination->requested_in_time,
            $plan['requested_in_time'] ?? null,
        ]);
        if (! $hadOut) {
            $destination->requested_out_time = $plan['requested_out_time'] ?? null;
        }
        $destination->save();
    }

    /**
     * @param  list<int>  $eventIds
     */
    private function shiftAccessEventsByDays(array $eventIds, int $days): void
    {
        if ($eventIds === [] || $days < 1) {
            return;
        }

        $timezone = (string) config('app.timezone');

        ZktecoAccessEvent::query()
            ->whereIn('id', $eventIds)
            ->orderBy('id')
            ->each(function (ZktecoAccessEvent $event) use ($days, $timezone) {
                $previousTime = Carbon::parse($event->event_time, $timezone);
                $event->event_time = $previousTime->copy()->subDays($days);

                $payload = is_array($event->payload)
                    ? $event->payload
                    : (json_decode((string) $event->payload, true) ?: []);
                $hashTime = isset($payload['device_time_raw']) && is_string($payload['device_time_raw'])
                    && trim($payload['device_time_raw']) !== ''
                    ? trim($payload['device_time_raw'])
                    : $previousTime->toDateTimeString();

                $event->event_hash = hash('sha256', implode('|', [
                    (string) $event->device_sn,
                    $hashTime,
                    (string) ($event->pin ?? 0),
                    (string) ($event->event_code ?? 0),
                    (string) ($event->verify_type ?? 0),
                    (string) ($event->event_index ?? ''),
                    (string) ($event->door_number ?? 1),
                    (string) ($event->in_out_status ?? 2),
                ]));
                $event->save();
            });
    }

    /**
     * @return array{time: Carbon, in_out_status: int, recorded_at: Carbon|null, source: string, day_shifted: bool}
     */
    private function mapAccessEventRow(ZktecoAccessEvent $event, string $timezone): array
    {
        $time = Carbon::parse($event->event_time)->timezone($timezone);

        return [
            'time' => $time,
            'in_out_status' => (int) ($event->in_out_status ?? 2),
            'recorded_at' => $event->recorded_at
                ? Carbon::parse($event->recorded_at)->timezone($timezone)
                : null,
            'source' => (string) ($event->source ?? ''),
            'day_shifted' => $this->isDayShiftedPayload($event->payload, $time, $timezone),
        ];
    }

    /**
     * @param  mixed  $payload
     */
    private function isDayShiftedPayload(mixed $payload, Carbon $eventTime, string $timezone): bool
    {
        $data = is_array($payload)
            ? $payload
            : (is_string($payload) ? (json_decode($payload, true) ?: []) : []);
        $raw = $data['device_time_raw'] ?? null;
        if (! is_string($raw) || trim($raw) === '') {
            return false;
        }

        try {
            $rawDay = Carbon::parse(trim($raw), $timezone)->toDateString();
        } catch (\Throwable) {
            return true;
        }

        return $rawDay !== $eventTime->toDateString();
    }

    /**
     * Unshifted live rtlog (empty/legacy source counts as live). Dumps and day-shifted
     * punches are audit-only for In.
     *
     * @param  array{source?: string, day_shifted?: bool}  $row
     */
    private function isAttendanceEligibleLive(array $row): bool
    {
        if (! empty($row['day_shifted'])) {
            return false;
        }

        return ! $this->isDumpSource($row['source'] ?? '');
    }

    /**
     * @param  Collection<int, array{time: Carbon, in_out_status: int, recorded_at?: Carbon|null, source?: string, day_shifted?: bool}>  $dayEvents
     * @return array{request_date?: string, requested_in_time?: string|null, requested_out_time?: string|null, discard?: bool}|null
     */
    private function planFromDayEvents(AttendanceRequest $request, Collection $dayEvents, string $timezone): ?array
    {
        $dayEvents = $dayEvents
            ->filter(fn (array $row) => ! $this->isUnusableMachinePunchTime(
                $row['time'],
                $row['recorded_at'] ?? null,
                $timezone,
            ))
            ->sortBy(fn (array $row) => $row['time']->timestamp)
            ->values();
        if ($dayEvents->isEmpty()) {
            return null;
        }

        $minGapMinutes = max(0, (int) config('zkteco.attendance_out_min_gap_minutes', 0));
        $liveEvents = $dayEvents->filter(fn (array $row) => $this->isAttendanceEligibleLive($row))->values();
        $hasLive = $liveEvents->isNotEmpty();

        if (! $hasLive) {
            $earliest = $dayEvents->first();

            return [
                'discard' => true,
                'request_date' => $earliest['time']->toDateString(),
                'requested_in_time' => null,
                'requested_out_time' => null,
            ];
        }

        // Earliest unshifted live punch is in (align with live merge; ignore dumps / day-shift).
        $inTime = $liveEvents->map(fn (array $row) => $row['time'])->first();
        $outTime = null;

        $outTimes = $dayEvents
            ->filter(function (array $row) {
                // Day-shifted never sets Out.
                if (! empty($row['day_shifted'])) {
                    return false;
                }
                if ($this->isAttendanceEligibleLive($row)) {
                    return true;
                }

                // Dump exit only may extend out on a day that already has live In.
                return $this->isDumpSource($row['source'] ?? '')
                    && (int) $row['in_out_status'] === 1;
            })
            ->map(fn (array $row) => $row['time'])
            ->values();

        if ($outTimes->isNotEmpty()) {
            $candidate = $outTimes->last();
            if ($candidate->gt($inTime)
                && ($minGapMinutes === 0 || $candidate->diffInMinutes($inTime, true) >= $minGapMinutes)) {
                $outTime = $candidate;
            }
        }

        if ($outTime !== null && $outTime->lt($inTime)) {
            $outTime = null;
        }

        $newDate = $inTime->toDateString();
        $newIn = $inTime->toDateTimeString();
        $newOut = $outTime?->toDateTimeString();

        $currentDate = Carbon::parse($request->request_date, $timezone)->toDateString();
        $currentIn = $request->requested_in_time?->format('Y-m-d H:i:s');
        $currentOut = $request->requested_out_time?->format('Y-m-d H:i:s');

        if ($currentDate === $newDate && $currentIn === $newIn && $currentOut === $newOut) {
            return null;
        }

        // Invented out==in (single punch mirrored as out): leave for premature-out sanitize
        // so receive/future clamp plans are not blocked by a rebuild-only out clear.
        if ($currentDate === $newDate && $currentIn === $newIn && $newOut === null
            && $currentOut !== null && $currentOut === $currentIn) {
            return null;
        }

        return [
            'request_date' => $newDate,
            'requested_in_time' => $newIn,
            'requested_out_time' => $newOut,
        ];
    }

    /**
     * Clear premature outs that are ahead of server now() (plus grace).
     * Short-gap outs are kept under last-punch-wins; only chronology (out <= in) is cleared.
     *
     * @return array{request_date: string, requested_in_time: string, requested_out_time: string|null}|null
     */
    private function sanitizePrematureOutPlan(AttendanceRequest $request, string $timezone): ?array
    {
        if ($request->requested_in_time === null || $request->requested_out_time === null) {
            return null;
        }

        $inTime = Carbon::parse($request->requested_in_time, $timezone);
        $outTime = Carbon::parse($request->requested_out_time, $timezone);
        $now = Carbon::now($timezone);
        $graceSeconds = max(0, (int) config('zkteco.clamp_future_event_seconds', 120));

        $clearOut = false;

        if ($outTime->gt($now->copy()->addSeconds($graceSeconds))) {
            $clearOut = true;
        } elseif ($outTime->lte($inTime)) {
            $clearOut = true;
        }

        if (! $clearOut) {
            return null;
        }

        return [
            'request_date' => Carbon::parse($request->request_date, $timezone)->toDateString(),
            'requested_in_time' => $inTime->toDateTimeString(),
            'requested_out_time' => null,
        ];
    }

    /**
     * Invented overnight in (00:00–01:00) with a later mid-morning "out": promote out → in, clear out.
     *
     * @return array{request_date: string, requested_in_time: string, requested_out_time: string|null}|null
     */
    private function sanitizeBogusMidnightInPlan(AttendanceRequest $request, string $timezone): ?array
    {
        if ($request->requested_in_time === null || $request->requested_out_time === null) {
            return null;
        }

        $inTime = Carbon::parse($request->requested_in_time, $timezone);
        $outTime = Carbon::parse($request->requested_out_time, $timezone);

        if ($inTime->toDateString() !== $outTime->toDateString()) {
            return null;
        }

        $inMinutes = ((int) $inTime->format('H') * 60) + (int) $inTime->format('i');
        $outHour = (int) $outTime->format('H');

        // Bogus clamp stamp in the first hour; real punch mid-morning or later same day.
        if ($inMinutes >= 60 || $outHour < 6 || ! $outTime->gt($inTime)) {
            return null;
        }

        return [
            'request_date' => Carbon::parse($request->request_date, $timezone)->toDateString(),
            'requested_in_time' => $outTime->toDateTimeString(),
            'requested_out_time' => null,
        ];
    }

    /**
     * SenseFace / transaction-dump punches that are ahead of server now or receive time
     * must not rebuild attendance in/out (same rule as live machine merge).
     */
    private function isUnusableMachinePunchTime(Carbon $eventTime, ?Carbon $recordedAt, string $timezone): bool
    {
        $graceSeconds = max(0, (int) config('zkteco.clamp_future_event_seconds', 120));
        $event = $eventTime->copy()->timezone($timezone);

        if ($event->gt(Carbon::now($timezone)->addSeconds($graceSeconds))) {
            return true;
        }

        if ($recordedAt !== null) {
            $receive = $recordedAt->copy()->timezone($timezone);
            if ($event->gt($receive->copy()->addSeconds($graceSeconds))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Transaction dumps (`POST /iclock/querydata` and `cdata tabledata` transaction)
     * are stored as source=querydata. Empty/legacy source is treated as live rtlog.
     */
    private function isDumpSource(?string $source): bool
    {
        return strtolower(trim((string) $source)) === 'querydata';
    }

    /**
     * Delete pending machine-only leftovers. Mixed / approved / android keep the row
     * with in/out cleared so a dump replay is not shown as a visit.
     */
    private function persistDiscardDumpReplay(AttendanceRequest $request): void
    {
        $status = strtolower((string) ($request->status ?? ''));
        $deviceType = strtolower((string) ($request->device_type ?? ''));
        $requestType = strtolower(trim((string) ($request->request_type ?? '')));
        $isPendingZktecoOnly = $status === 'pending'
            && $deviceType === 'zkteco'
            && in_array($requestType, ['zkteco_daily_span', ''], true);

        if ($isPendingZktecoOnly) {
            Log::info('zkteco:repair-attendance-requests [discard-dump-replay]', [
                'action' => 'deleted',
                'request_id' => $request->id,
                'pin' => (int) $request->employee_id,
                'request_date' => Carbon::parse($request->request_date)->toDateString(),
            ]);
            $request->delete();

            return;
        }

        $request->requested_in_time = null;
        $request->requested_out_time = null;
        $request->save();
        Log::info('zkteco:repair-attendance-requests [discard-dump-replay]', [
            'action' => 'cleared',
            'request_id' => $request->id,
            'pin' => (int) $request->employee_id,
            'request_date' => Carbon::parse($request->request_date)->toDateString(),
            'device_type' => $deviceType,
            'status' => $status,
        ]);
    }

    /**
     * @param  Collection<int, Carbon>  $dayTimes
     * @return array{request_date: string, requested_in_time: string, requested_out_time: string|null}|null
     */
    private function planFromDayTimes(AttendanceRequest $request, Collection $dayTimes, string $timezone): ?array
    {
        $rows = $dayTimes->map(fn (Carbon $time) => [
            'time' => $time,
            'in_out_status' => 2,
            'recorded_at' => null,
        ])->values();

        return $this->planFromDayEvents($request, $rows, $timezone);
    }

    /**
     * @param  Collection<int, Carbon>  $dayTimes
     */
    private function scoreDay(
        Collection $dayTimes,
        ?Carbon $targetIn,
        ?Carbon $targetOut,
        string $day,
        Carbon $requestDate,
        ?Carbon $createdDate,
        string $today,
    ): int {
        $score = 0;

        $inMatch = $this->bestClockMatchScore($dayTimes, $targetIn);
        $outMatch = $this->bestClockMatchScore($dayTimes, $targetOut);
        $score += $inMatch + $outMatch;

        if ($day === $requestDate->toDateString()) {
            $score += 5;
        }

        // Bias against ingest-day stamp when that day lacks a solid in-clock match.
        if (
            $createdDate !== null
            && $day === $createdDate->toDateString()
            && $requestDate->toDateString() === $createdDate->toDateString()
            && $inMatch < 100
        ) {
            $score -= 40;
        }

        // Prefer past/today civil days over future-dated event clusters.
        if ($day > $today) {
            $score -= 50;
        }

        if ($dayTimes->isNotEmpty()) {
            $score += 1;
        }

        return $score;
    }

    /**
     * @param  Collection<int, Carbon>  $dayTimes
     */
    private function bestClockMatchScore(Collection $dayTimes, ?Carbon $target): int
    {
        if ($target === null || $dayTimes->isEmpty()) {
            return 0;
        }

        $best = 0;
        $targetSeconds = ($target->hour * 3600) + ($target->minute * 60) + $target->second;

        foreach ($dayTimes as $time) {
            $seconds = ($time->hour * 3600) + ($time->minute * 60) + $time->second;
            $delta = abs($seconds - $targetSeconds);

            if ($delta === 0) {
                return 100;
            }

            if ($delta <= 2) {
                $best = max($best, 90);
            } elseif ($delta <= 60) {
                $best = max($best, 60);
            } elseif ($delta <= 300) {
                $best = max($best, 30);
            }
        }

        return $best;
    }

    /**
     * @param  array{employeeId?: int, emp_id?: string|null, name?: string, designation?: string|null, department?: string|null, sectorId?: int|null}  $profile
     * @return array{name: string, designation: string|null, department: string|null, erp_employee_id: int|null, emp_id: string|null, sector_id: int|null}
     */
    private function normalizeResolvePinProfile(int $pin, array $profile): array
    {
        return [
            'name' => trim((string) ($profile['name'] ?? '')),
            'designation' => $profile['designation'] ?? null,
            'department' => $profile['department'] ?? null,
            'erp_employee_id' => isset($profile['employeeId']) ? (int) $profile['employeeId'] : $pin,
            'emp_id' => $profile['emp_id'] ?? null,
            'sector_id' => isset($profile['sectorId']) && is_numeric($profile['sectorId'])
                ? (int) $profile['sectorId']
                : null,
        ];
    }

    /**
     * @param  array{name?: string, designation?: string|null, department?: string|null, erp_employee_id?: int|null, emp_id?: string|null, sector_id?: int|null}  $profile
     */
    private function persistErpEmployeeMirror(int $pin, array $profile): bool
    {
        $name = trim((string) ($profile['name'] ?? ''));
        if ($name === '') {
            return false;
        }

        $erpEmployeeId = (int) ($profile['erp_employee_id'] ?? 0);
        if ($erpEmployeeId <= 0) {
            $erpEmployeeId = $pin;
        }

        ErpEmployee::query()->updateOrCreate(
            ['erp_employee_id' => $erpEmployeeId],
            [
                'emp_id' => $profile['emp_id'] ?? null,
                'pin' => $pin,
                'name' => $name,
                'sector_id' => isset($profile['sector_id']) && (int) $profile['sector_id'] > 0
                    ? (int) $profile['sector_id']
                    : null,
                'designation_name' => $profile['designation'] ?? null,
                'department_name' => $profile['department'] ?? null,
                'synced_at' => Carbon::now(),
            ]
        );

        return true;
    }

    /**
     * @param  array{name?: string, designation?: string|null, department?: string|null}|null  $profile
     */
    private function employeeProfileHasMetadata(?array $profile): bool
    {
        if ($profile === null) {
            return false;
        }

        return ($profile['designation'] ?? null) !== null
            && ($profile['department'] ?? null) !== null;
    }
}
