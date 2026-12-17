<?php

namespace App\Services;

use App\Jobs\MirrorMobileDayToHrm;
use App\Models\AttendanceDevice;
use App\Models\AttendanceRequest;
use App\Models\ErpEmployee;
use App\Models\ZktecoAccessEvent;
use App\Services\Erp\ErpApiClient;
use App\Services\ZKTeco\ZktecoEventTimeParser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class AttendanceRequestWorkflowService
{
    public function __construct(
        private ErpApiClient $erpApi,
        private ZktecoEventTimeParser $eventTimeParser,
    ) {}

    public function baseQuery(): Builder
    {
        return AttendanceRequest::query();
    }

    /**
     * Store one mobile punch and report what actually reached the row.
     *
     * `effective` is the honest answer to "was my time saved?": `recorded` when
     * the sent stamp is the stored value, `adjusted` when the server receive time
     * replaced a future client stamp, `discarded` when the row kept another value
     * for that side of the day.
     *
     * @return array{request: AttendanceRequest, effective: array{inTime: string|null, outTime: string|null, timeAdjusted: bool, status: string, warnings: list<string>}}
     */
    public function submitOrUpdate(array $payload): array
    {
        $employeeId = (int) ($payload['employeeId'] ?? 0);
        $direction = strtolower((string) ($payload['direction'] ?? 'in'));
        $requestType = (string) ($payload['requestType'] ?? 'self_punch');
        $deviceType = (string) ($payload['deviceType'] ?? 'android');
        $deviceIdentifier = $payload['deviceIdentifier'] ?? null;

        if (! empty($payload['eventTime'])) {
            $eventTime = Carbon::parse($payload['eventTime']);
        } else {
            $eventTime = $direction === 'out'
                ? Carbon::parse($payload['requestedOutTime'] ?? now()->toDateTimeString())
                : Carbon::parse($payload['requestedInTime'] ?? now()->toDateTimeString());
        }
        $eventTime = $eventTime->copy()->timezone(config('app.timezone'));
        $attDate = Carbon::parse($payload['attDate'] ?? $eventTime->toDateString())->toDateString();
        $punchDate = $eventTime->toDateString();
        if ($attDate !== $punchDate) {
            $attDate = $punchDate;
        }

        return DB::transaction(function () use (
            $payload,
            $employeeId,
            $direction,
            $requestType,
            $deviceType,
            $deviceIdentifier,
            $eventTime,
            $attDate
        ) {
            // One row per employee/day so machine-in + android-out share a record.
            $request = AttendanceRequest::query()
                ->where('employee_id', $employeeId)
                ->whereDate('request_date', $attDate)
                ->orderByDesc('id')
                ->lockForUpdate()
                ->first();

            $isNew = false;
            if (! $request) {
                $request = new AttendanceRequest();
                $request->employee_id = $employeeId;
                $request->request_date = $attDate;
                $request->request_type = $requestType;
                $request->workflow_stage = 'Requested';
                $isNew = true;
            }

            // Same ownership rule as a terminal punch: the row belongs to the
            // employee's sector, and the punching device's sector is provenance.
            $sectorId = $this->resolveSectorIdForEmployee($employeeId);
            if ($sectorId !== null) {
                $request->sector_id = $sectorId;

                if ($deviceIdentifier !== null && $deviceIdentifier !== '') {
                    $request->device_sector_id = $sectorId;
                }
            }

            if (array_key_exists('lat', $payload)) {
                $request->lat = $payload['lat'];
            }
            if (array_key_exists('lng', $payload)) {
                $request->lng = $payload['lng'];
            }
            if (array_key_exists('address', $payload)) {
                $request->address = $payload['address'];
            }
            if (array_key_exists('face_verified', $payload)) {
                $request->face_verified = (bool) $payload['face_verified'];
            }
            if (array_key_exists('reason', $payload)) {
                $request->reason = $payload['reason'];
            }

            $existingDeviceType = strtolower((string) ($request->device_type ?? ''));
            $incomingDeviceType = strtolower($deviceType);
            if ($existingDeviceType !== '' && $existingDeviceType !== $incomingDeviceType) {
                $request->device_type = 'mixed';
            } else {
                $request->device_type = $deviceType;
            }

            // Keep machine SN when android overlays the same day.
            if ($deviceIdentifier) {
                $isMachineSn = $existingDeviceType === 'zkteco'
                    || str_starts_with(strtoupper((string) $request->device_identifier), 'VGU')
                    || str_starts_with(strtoupper((string) $request->device_identifier), 'ZK');
                if (! $isMachineSn || $incomingDeviceType === 'zkteco') {
                    $request->device_identifier = $deviceIdentifier;
                }
            }

            $warnings = [];
            $clampedToServerTime = false;
            $outResult = ['wrote_out' => false, 'backfilled_in' => false];

            if ($direction === 'in') {
                // Do not wipe an earlier machine check-in with a later android in.
                if ($request->requested_in_time === null
                    || $eventTime->lt(Carbon::parse($request->requested_in_time))) {
                    $request->requested_in_time = $eventTime;
                }
            } else {
                $graceSeconds = max(0, (int) config('zkteco.clamp_future_event_seconds', 120));
                if ($eventTime->gt(now()->addSeconds($graceSeconds))) {
                    // A client stamp ahead of the server is never trusted; the punch
                    // is still stored, at the server receive time, and reported.
                    $eventTime = now();
                    $clampedToServerTime = true;
                    $warnings[] = 'Client time was ahead of the server and was stored as the server receive time.';
                }
                $minGapMinutes = max(0, (int) config('zkteco.attendance_out_min_gap_minutes', 0));
                $outResult = $this->maybeExtendOutTime($request, $eventTime, $minGapMinutes);
                if ($outResult['backfilled_in']) {
                    $warnings[] = 'The day had no check-in, so the out punch was stored as both in and out.';
                }
            }

            $this->normalizeDirectionalChronology($request, $outResult['wrote_out'], $warnings);

            $timeChanged = $isNew || $request->isDirty(['requested_in_time', 'requested_out_time']);

            // Approval is reopened only when the punch moved a time. A duplicate or
            // mirrored punch must never reopen a decided day.
            if ($timeChanged) {
                $request->status = 'pending';
                $request->supervisor_status = 'pending';
                $request->hr_status = 'pending';
                $request->supervisor_remarks = null;
                $request->hr_remarks = null;
                $request->workflow_stage = 'Requested';
            }

            $request->save();

            $request = $request->fresh();
            $inTime = $request->requested_in_time;
            $outTime = $request->requested_out_time;
            $timeAdjusted = $clampedToServerTime && $this->sameSecond($outTime, $eventTime);

            if ($direction === 'in') {
                if ($this->sameSecond($inTime, $eventTime)) {
                    $status = 'recorded';
                } else {
                    $status = 'discarded';
                    $warnings[] = 'An earlier check-in is already stored for this day.';
                }
            } elseif ($this->sameSecond($outTime, $eventTime)) {
                $status = $timeAdjusted ? 'adjusted' : 'recorded';
            } else {
                $status = 'discarded';
                $warnings[] = $outTime !== null
                    ? 'A later out time is already stored for this day.'
                    : 'The out time could not be stored.';
            }

            return [
                'request' => $request,
                'effective' => [
                    'inTime' => $inTime?->format('Y-m-d H:i:s'),
                    'outTime' => $outTime?->format('Y-m-d H:i:s'),
                    'timeAdjusted' => $timeAdjusted,
                    'status' => $status,
                    'warnings' => $warnings,
                ],
            ];
        });
    }

    /**
     * The stored column has no sub-second precision, so "this is my punch" is a
     * second-precision comparison — microseconds must not report a mismatch.
     */
    private function sameSecond(mixed $stored, Carbon $sent): bool
    {
        return $stored !== null && Carbon::parse($stored)->getTimestamp() === $sent->getTimestamp();
    }

    /**
     * Only an out this submission wrote may be cleared. A value another writer
     * stored on the same day (a terminal, a mirror) is never nulled here — the
     * punch is reported instead.
     *
     * @param  list<string>  $warnings
     */
    protected function normalizeDirectionalChronology(
        AttendanceRequest $request,
        bool $outWrittenByThisRequest,
        array &$warnings = [],
    ): void {
        if ($request->requested_in_time === null || $request->requested_out_time === null) {
            return;
        }

        $inTime = Carbon::parse($request->requested_in_time);
        $outTime = Carbon::parse($request->requested_out_time);

        if ($outTime->lt($inTime)) {
            if (! $outWrittenByThisRequest) {
                $warnings[] = 'The stored out time is before the check-in; it was written by another source and is kept.';

                return;
            }

            $request->requested_out_time = null;

            return;
        }

        if (! $outWrittenByThisRequest) {
            return;
        }

        $graceSeconds = max(0, (int) config('zkteco.clamp_future_event_seconds', 120));
        if ($outTime->gt(now()->addSeconds($graceSeconds))) {
            $request->requested_out_time = null;
        }
    }

    /**
     * ERP over HTTP first, then the local master copy. A mobile punch must not be
     * left without a sector just because the ERP API is disabled or briefly down —
     * the machine path already resolves it from erp_employees, and the two paths
     * have to agree on which sector owns the day.
     */
    protected function resolveSectorIdForEmployee(int $employeeId): ?int
    {
        if ($this->erpApi->isEnabled()) {
            $token = trim((string) config('erp.token', ''));
            $employee = $this->erpApi->findEmployeeWithToken($token !== '' ? $token : null, $employeeId);

            $sectorId = is_array($employee) ? ($employee['sector_id'] ?? $employee['sectorId'] ?? null) : null;
            if (is_numeric($sectorId) && (int) $sectorId > 0) {
                return (int) $sectorId;
            }
        }

        $local = ErpEmployee::query()->where('erp_employee_id', $employeeId)->value('sector_id');

        return is_numeric($local) && (int) $local > 0 ? (int) $local : null;
    }

    public function submitDeviceRtlog(string $deviceSn, string $body): int
    {
        $lines = preg_split('/\r?\n/', trim($body)) ?: [];
        $count = 0;

        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }

            $fields = $this->eventTimeParser->parseDeviceEventFields($line);
            if ($fields === []) {
                continue;
            }

            $pin = (int) ($fields['pin'] ?? 0);
            if ($pin <= 0) {
                continue;
            }

            $eventTime = $this->parseLineEventTime($fields);
            if ($eventTime === null) {
                continue;
            }

            $this->mergeDailySpanRequest($deviceSn, $pin, $eventTime, 2);
            $count++;
        }

        return $count;
    }

    public function recordFromAccessEvent(ZktecoAccessEvent $event): void
    {
        if (! $event->pin || ! $event->event_time) {
            $this->skipAttendance($event, 'no-pin-time');

            return;
        }

        if ($event->event_category !== 'access') {
            // Surprising: a stored punch that is not classified as access never
            // becomes attendance, and nothing else says so.
            $this->skipAttendance($event, 'not-access-category', 'info');

            return;
        }

        // Day-shifted punches (receive-time clamp / dump keep HH:MM) are audit-only.
        if ($this->isDayShiftedAccessEvent($event)) {
            $this->skipAttendance($event, 'day-shifted');

            return;
        }

        $eventTime = Carbon::parse($event->event_time, config('app.timezone'))->timezone(config('app.timezone'));
        $recordedAt = $event->recorded_at
            ? Carbon::parse($event->recorded_at, config('app.timezone'))->timezone(config('app.timezone'))
            : null;

        // Machine / dump stamps ahead of server now or receive time must not drive attendance.
        if ($this->isUnusableMachinePunchTime($eventTime, $recordedAt)) {
            // A terminal whose clock runs ahead silently loses every punch, so
            // this one is worth an info line rather than a debug one.
            $this->skipAttendance($event, 'clock-skew', 'info');

            return;
        }

        $this->mergeDailySpanRequest(
            (string) $event->device_sn,
            (int) $event->pin,
            $eventTime,
            isset($event->in_out_status) ? (int) $event->in_out_status : 2,
            (string) ($event->source ?? ''),
        );
    }

    /**
     * A punch that is stored but never becomes attendance used to leave no trace
     * at all, which made "the device is not sending" and "we threw it away"
     * indistinguishable. One line per skip, naming the reason.
     */
    private function skipAttendance(ZktecoAccessEvent $event, string $reason, string $level = 'debug'): void
    {
        Log::log($level, 'zkteco.attendance_skip', [
            'reason' => $reason,
            'raw_log_id' => $event->raw_log_id,
            'device_sn' => $event->device_sn,
            'pin' => $event->pin,
            'event_time' => $event->event_time ? (string) $event->event_time : null,
            'event_category' => $event->event_category,
            'recorded_at' => $event->recorded_at ? (string) $event->recorded_at : null,
        ]);
    }

    /**
     * Vendor-neutral entry point for a machine punch. ZKTeco continues to use
     * recordFromAccessEvent(); a second vendor normalizes its own event row and
     * calls this method instead of faking a ZktecoAccessEvent.
     */
    public function recordVendorAccessEvent(
        string $deviceSn,
        int $employeeId,
        Carbon $eventTime,
        int $inOutStatus = 2,
        string $source = '',
        string $deviceType = 'zkteco',
        ?Carbon $recordedAt = null,
    ): string {
        if ($employeeId <= 0 || $deviceSn === '') {
            return 'rejected_employee';
        }

        if ($this->isUnusableMachinePunchTime($eventTime, $recordedAt)) {
            return 'rejected_time';
        }

        $this->mergeDailySpanRequest($deviceSn, $employeeId, $eventTime, $inOutStatus, $source, $deviceType, $recordedAt);

        return 'recorded';
    }

    protected function mergeDailySpanRequest(
        string $deviceSn,
        int $employeeId,
        Carbon $eventTime,
        int $inOutStatus = 2,
        string $source = '',
        string $vendorType = 'zkteco',
        ?Carbon $recordedAt = null,
    ): void {
        $eventTime = $eventTime->copy()->timezone(config('app.timezone'));

        // Belt-and-suspenders for submitDeviceRtlog and any direct callers.
        if ($this->isUnusableMachinePunchTime($eventTime, $recordedAt)) {
            return;
        }

        $date = $eventTime->toDateString();
        $isDump = $this->isDumpSource($source);
        $vendorType = strtolower(trim($vendorType)) ?: 'zkteco';
        // Debounce only (default 0): last-punch-wins — every later punch updates out.
        $minGapMinutes = max(0, (int) config('zkteco.attendance_out_min_gap_minutes', 0));
        // Resolved outside the transaction: a shift-window call is HTTP, never a
        // reason to hold a row lock.
        $shiftWindow = $this->resolveTerminalShiftWindow($employeeId, $eventTime, $recordedAt);

        // Collected inside the transaction and dispatched only after it commits:
        // a rollback must not mirror a day that was never written.
        $mirroredRequestId = null;

        DB::transaction(function () use (
            $deviceSn,
            $employeeId,
            $eventTime,
            $inOutStatus,
            $isDump,
            $minGapMinutes,
            $date,
            $vendorType,
            $recordedAt,
            $shiftWindow,
            &$mirroredRequestId
        ) {
            // Prefer any existing same-day row (android / mixed / zkteco) so dual-device
            // punches stay on one attendance request.
            $request = AttendanceRequest::query()
                ->where('employee_id', $employeeId)
                ->whereDate('request_date', $date)
                ->orderByDesc('id')
                ->lockForUpdate()
                ->first();

            // Querydata dumps must not invent a day. Live rtlog (or an existing
            // android/mixed row) still creates or updates attendance.
            if (! $request && $isDump) {
                return;
            }

            if (! $request) {
                $request = new AttendanceRequest();
                $request->employee_id = $employeeId;
                $request->request_date = $date;
                $request->request_type = $vendorType.'_daily_span';
                $request->device_type = $vendorType;
                $request->workflow_stage = 'Requested';
                $request->status = 'pending';
            } else {
                $existingDeviceType = strtolower((string) ($request->device_type ?? ''));
                if ($existingDeviceType !== '' && $existingDeviceType !== $vendorType) {
                    $request->device_type = 'mixed';
                } else {
                    $request->device_type = $vendorType;
                }
                if ($request->request_type === null || $request->request_type === '') {
                    $request->request_type = $vendorType.'_daily_span';
                }
                $request->workflow_stage = $request->workflow_stage ?? 'Requested';
                $request->status = $request->status ?? 'pending';
            }

            $request->device_identifier = $deviceSn;

            // Terminal punches are never rejected for being late; HRM's window only
            // annotates the row so reviewers see the lateness.
            $request->time_source = 'terminal';

            // Ownership follows the person, never the terminal: an employee may
            // punch at any approved device in any sector and the row still has to
            // appear in their own sector's team attendance and reports.
            $deviceSectorId = AttendanceDevice::query()
                ->where('device_type', $vendorType)
                ->where('status', 'approved')
                ->where(function ($query) use ($deviceSn) {
                    $query->where('device_sn', $deviceSn)
                        ->orWhere('device_identifier', $deviceSn);
                })
                ->value('sector_id');

            if ($deviceSectorId) {
                $request->device_sector_id = (int) $deviceSectorId;
            }

            $employeeSectorId = ErpEmployee::query()
                ->where('erp_employee_id', $employeeId)
                ->value('sector_id');

            if ($employeeSectorId) {
                $request->sector_id = (int) $employeeSectorId;
            } elseif (! $request->sector_id && $deviceSectorId) {
                $request->sector_id = (int) $deviceSectorId;
            }

            if ($inOutStatus === 1) {
                // Exit: never moves in; updates out when after in (last-punch-wins).
                // Dump exits may extend out on an existing day; dumps never set In.
                if (! $request->requested_in_time) {
                    // Hikvision terminals routinely report the first punch of the
                    // day as a check-out (attendance mode / alternating direction).
                    // Dropping it makes the whole day invisible, so record the
                    // first punch as the arrival instead of discarding a valid,
                    // mapped, approved punch.
                    if ($vendorType !== 'hikvision') {
                        return;
                    }

                    $request->requested_in_time = $eventTime;
                    $this->applyArrivalWindowMarkers($request, $shiftWindow);
                    $request->save();
                    $mirroredRequestId = (int) $request->id;

                    Log::info('hikvision.out_only_promoted_to_in', [
                        'device' => $deviceSn,
                        'employee_id' => $employeeId,
                        'event_time' => $eventTime->toDateTimeString(),
                    ]);

                    return;
                }
                $this->maybeExtendOutTime($request, $eventTime, $minGapMinutes, $recordedAt);
                // Departure lateness must not overwrite the arrival late minutes.
                $request->outside_window = (bool) ($request->outside_window || $shiftWindow['out']['outside_window']);
                $request->save();
                $mirroredRequestId = (int) $request->id;

                return;
            }

            // Querydata never sets or moves In (phantom dump / skip-day clones).
            if ($isDump) {
                return;
            }

            // Entry (0) or n/a (2/other): earliest live punch is in; later live punches update out.
            if (! $request->requested_in_time || $eventTime->lt(Carbon::parse($request->requested_in_time))) {
                $request->requested_in_time = $eventTime;
                $this->applyArrivalWindowMarkers($request, $shiftWindow);
            } else {
                $this->maybeExtendOutTime($request, $eventTime, $minGapMinutes, $recordedAt);
                $request->outside_window = (bool) ($request->outside_window || $shiftWindow['out']['outside_window']);
            }

            $request->save();
            $mirroredRequestId = (int) $request->id;
        });

        if ($mirroredRequestId !== null && trim((string) config('integration.hrm_base_url', '')) !== '') {
            try {
                MirrorMobileDayToHrm::dispatch($mirroredRequestId);
            } catch (\Throwable $e) {
                // The punch is already stored; a queue hiccup must not fail ingest.
                Log::warning('mobile_mirror.dispatch_failed', [
                    'attendance_request_id' => $mirroredRequestId,
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }

    /**
     * @param  array{in: array{late_minutes: int, outside_window: bool}, out: array{late_minutes: int, outside_window: bool}}  $shiftWindow
     */
    protected function applyArrivalWindowMarkers(AttendanceRequest $request, array $shiftWindow): void
    {
        $request->late_minutes = (int) $shiftWindow['in']['late_minutes'];
        $request->outside_window = (bool) $shiftWindow['in']['outside_window'];
    }

    /**
     * Late minutes for a terminal stamp, judged against the PIN's own HRM shift.
     *
     * Both sides are resolved at once so a single punch never costs two HTTP
     * calls. HRM reports deadlines relative to its own "now"; the deadlines are
     * therefore rebuilt on the stamp's own day, which keeps backfilled rtlog
     * punches honest. When the shift is unknown every marker stays neutral — the
     * app never guesses lateness.
     *
     * @return array{in: array{late_minutes: int, outside_window: bool}, out: array{late_minutes: int, outside_window: bool}}
     */
    protected function resolveTerminalShiftWindow(int $employeeId, Carbon $eventTime, ?Carbon $recordedAt): array
    {
        $neutral = [
            'in' => ['late_minutes' => 0, 'outside_window' => false],
            'out' => ['late_minutes' => 0, 'outside_window' => false],
        ];

        $window = $this->erpApi->employeeShiftWindow((string) $employeeId);
        $shift = is_array($window['shift'] ?? null) ? $window['shift'] : null;
        if ($shift === null) {
            return $neutral;
        }

        $tz = (string) config('app.timezone');
        $stamp = $eventTime->copy()->timezone($tz);
        $referenceDay = $stamp->toDateString();

        if ($this->isUnusableMachinePunchTime($eventTime, $recordedAt)) {
            // Device clock is off: keep the punch's time-of-day but anchor the
            // window to HRM's internet day instead of the implausible stamp date.
            $internetNow = $this->erpInternetNow();
            if ($internetNow !== null) {
                $referenceDay = $internetNow->timezone($tz)->toDateString();
            }
        }

        $punchAt = Carbon::parse($referenceDay.' '.$stamp->format('H:i:s'), $tz);

        return [
            'in' => $this->windowSideOutcome($punchAt, $referenceDay, $shift['start_time'] ?? null, $window, 'in', $tz),
            'out' => $this->windowSideOutcome($punchAt, $referenceDay, $shift['end_time'] ?? null, $window, 'out', $tz),
        ];
    }

    /**
     * @param  array<string, mixed>  $window
     * @return array{late_minutes: int, outside_window: bool}
     */
    protected function windowSideOutcome(Carbon $punchAt, string $day, mixed $sideStart, array $window, string $side, string $tz): array
    {
        $neutral = ['late_minutes' => 0, 'outside_window' => false];

        $startHi = is_string($sideStart) ? trim($sideStart) : '';
        if ($startHi === '') {
            return $neutral;
        }

        $grace = max(0, (int) ($window['window'][$side]['grace_minutes'] ?? ($window['grace_minutes'] ?? 0)));

        try {
            $deadline = Carbon::parse($day.' '.$startHi, $tz)->addMinutes($grace);
        } catch (\Throwable) {
            return $neutral;
        }

        if ($punchAt->lte($deadline)) {
            return $neutral;
        }

        return [
            'late_minutes' => (int) $deadline->diffInMinutes($punchAt),
            'outside_window' => true,
        ];
    }

    protected function erpInternetNow(): ?Carbon
    {
        $time = $this->erpApi->internetTime();
        $internetTime = is_string($time['internet_time'] ?? null) ? trim((string) $time['internet_time']) : '';
        if ($internetTime === '') {
            return null;
        }

        try {
            return Carbon::parse($internetTime);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Receive-time day-shift stamps original device time in payload.device_time_raw.
     * Those rows stay for audit but must not drive attendance In/Out.
     */
    protected function isDayShiftedAccessEvent(ZktecoAccessEvent $event): bool
    {
        $payload = is_array($event->payload) ? $event->payload : [];
        $raw = $payload['device_time_raw'] ?? null;
        if (! is_string($raw) || trim($raw) === '') {
            return false;
        }

        $tz = (string) config('app.timezone');
        try {
            $eventDay = Carbon::parse($event->event_time, $tz)->toDateString();
            $rawDay = Carbon::parse(trim($raw), $tz)->toDateString();
        } catch (\Throwable) {
            return true;
        }

        return $eventDay !== $rawDay;
    }

    protected function isDumpSource(string $source): bool
    {
        return strtolower(trim($source)) === 'querydata';
    }

    /**
     * Last-punch-wins: any punch strictly after in (and optional debounce gap) extends out.
     * Future / post-receive machine stamps are ignored (SenseFace dump clock bugs).
     *
     * @return array{wrote_out: bool, backfilled_in: bool}
     */
    protected function maybeExtendOutTime(AttendanceRequest $request, Carbon $eventTime, int $minGapMinutes, ?Carbon $recordedAt = null): array
    {
        if ($this->isUnusableMachinePunchTime($eventTime, $recordedAt)) {
            return ['wrote_out' => false, 'backfilled_in' => false];
        }

        // An out-only day is a real day: the same instant closes and opens it, so
        // the punch is never dropped for missing its own arrival.
        if (! $request->requested_in_time) {
            $request->requested_in_time = $eventTime;
            $request->requested_out_time = $eventTime;

            return ['wrote_out' => true, 'backfilled_in' => true];
        }

        $inTime = Carbon::parse($request->requested_in_time);
        if (! $eventTime->gt($inTime)) {
            return ['wrote_out' => false, 'backfilled_in' => false];
        }

        if ($minGapMinutes > 0 && $eventTime->diffInMinutes($inTime, true) < $minGapMinutes) {
            return ['wrote_out' => false, 'backfilled_in' => false];
        }

        if (! $request->requested_out_time || $eventTime->gt(Carbon::parse($request->requested_out_time))) {
            $request->requested_out_time = $eventTime;

            return ['wrote_out' => true, 'backfilled_in' => false];
        }

        return ['wrote_out' => false, 'backfilled_in' => false];
    }

    /**
     * Reject machine punches that are still in the future vs server clock, or stamped
     * materially after the raw-log receive instant (stale transaction-dump clones).
     */
    protected function isUnusableMachinePunchTime(Carbon $eventTime, ?Carbon $recordedAt): bool
    {
        $graceSeconds = max(0, (int) config('zkteco.clamp_future_event_seconds', 120));
        $tz = (string) config('app.timezone');
        $event = $eventTime->copy()->timezone($tz);

        if ($event->gt(now($tz)->addSeconds($graceSeconds))) {
            return true;
        }

        if ($recordedAt !== null) {
            $receive = $recordedAt->copy()->timezone($tz);
            if ($event->gt($receive->copy()->addSeconds($graceSeconds))) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, string>  $fields
     */
    protected function parseLineEventTime(array $fields): ?Carbon
    {
        $time = $fields['time'] ?? null;
        if (! is_string($time) || trim($time) === '') {
            return null;
        }

        try {
            return Carbon::parse($time, config('app.timezone'));
        } catch (\Throwable) {
            return null;
        }
    }

    public function workflowStageLabel(AttendanceRequest $request): string
    {
        $status = strtolower((string) $request->status);
        $supervisorStatus = strtolower((string) ($request->supervisor_status ?? 'pending'));
        $hrStatus = strtolower((string) ($request->hr_status ?? 'pending'));

        if ($status === 'approved') {
            return 'HR Approved';
        }

        if ($status === 'rejected') {
            return 'Rejected';
        }

        if (in_array($supervisorStatus, ['approved', 'skipped'], true) && $hrStatus === 'pending') {
            return 'Awaiting HR';
        }

        if ($supervisorStatus === 'pending' || $supervisorStatus === '') {
            return 'Awaiting Team Leader';
        }

        return (string) ($request->workflow_stage ?: 'Requested');
    }

    public function applySupervisorDecision(AttendanceRequest $request, string $decision, ?string $remarks = null): AttendanceRequest
    {
        $decision = strtolower($decision);

        if (strtolower((string) $request->status) !== 'pending') {
            throw new \InvalidArgumentException('This request is not awaiting a team leader decision.');
        }

        $supervisorStatus = strtolower((string) ($request->supervisor_status ?? 'pending'));
        if ($supervisorStatus !== 'pending' && $supervisorStatus !== '') {
            throw new \InvalidArgumentException('This request is not awaiting a team leader decision.');
        }

        $request->supervisor_status = $decision;
        $request->supervisor_remarks = $remarks;

        if ($decision === 'approved') {
            $request->status = 'pending';
            $request->hr_status = $request->hr_status ?: 'pending';
            $request->workflow_stage = 'Awaiting HR';
        } else {
            $request->status = 'rejected';
            $request->workflow_stage = 'Rejected';
        }

        $request->save();

        return $request->fresh();
    }

    public function applyHrDecision(AttendanceRequest $request, string $decision, ?string $remarks = null): AttendanceRequest
    {
        $decision = strtolower($decision);

        if (strtolower((string) $request->status) !== 'pending') {
            throw new \InvalidArgumentException('This request is not awaiting HR decision.');
        }

        $supervisorStatus = strtolower((string) ($request->supervisor_status ?? 'pending'));
        if (! in_array($supervisorStatus, ['approved', 'skipped'], true)) {
            throw new \InvalidArgumentException('Team leader approval is required before HR can act.');
        }

        $request->hr_status = $decision;
        $request->hr_remarks = $remarks;

        if ($decision === 'approved') {
            $request->status = 'approved';
            $request->workflow_stage = 'HR Approved';
        } else {
            $request->status = 'rejected';
            $request->workflow_stage = 'Rejected';
        }

        $request->save();

        return $request->fresh();
    }
}
