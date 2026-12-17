<?php

namespace App\Services\Hikvision;

use App\Models\ErpEmployee;
use App\Models\HikvisionAccessEvent;
use App\Models\HikvisionDevice;
use App\Models\HikvisionDeviceUser;
use App\Services\AttendanceRequestWorkflowService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

class HikvisionEventIngestionService
{
    /** @var array<string, array{0: ?int, 1: ?string}> */
    private array $employeeResolutionCache = [];

    public function __construct(
        private HikvisionPayloadDecoder $decoder,
        private HikvisionDeviceRegistryService $registry,
        private AttendanceRequestWorkflowService $workflow,
        private HikvisionPersonIngestionService $people,
    ) {}

    /**
     * @param  array<string, mixed>  $item
     */
    public function ingestEventItem(HikvisionDevice $device, array $item, ?int $rawLogId = null, ?Carbon $recordedAt = null): void
    {
        $payload = $this->decoder->decodeData($item['dataFormat'] ?? null, $item['data'] ?? null);

        if ($payload === null) {
            Log::warning('hikvision.event_undecodable', ['device' => $device->device_id]);

            return;
        }

        $this->ingestPayload($device, $payload, $rawLogId, $recordedAt);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function ingestPayload(HikvisionDevice $device, array $payload, ?int $rawLogId = null, ?Carbon $recordedAt = null): ?HikvisionAccessEvent
    {
        if (isset($payload['UserInfo']) || isset($payload['PersonInfo'])) {
            $this->people->ingestUserInfo($device, (array) ($payload['UserInfo'] ?? $payload['PersonInfo']));
        }

        $access = $payload['AccessControllerEvent'] ?? $payload['AcsEvent'] ?? $payload;
        if (! is_array($access)) {
            $this->reportSkip($device, 'not_an_access_event', $rawLogId);

            return null;
        }

        $employeeNo = $this->stringValue($access, ['employeeNoString', 'employeeNo', 'EmployeeNo']);
        $major = (int) $this->value($access, ['majorEventType', 'major'], 0);
        $minor = (int) $this->value($access, ['subEventType', 'minor'], 0);
        $inductive = $this->stringValue($access, ['inductiveEventType', 'inductiveEvent']);
        $attendanceStatus = $this->stringValue($access, ['attendanceStatus']);

        $eventTime = $this->eventTime($payload, $access);
        if ($eventTime === null) {
            $this->reportSkip($device, 'no_event_time', $rawLogId, $major, $minor, $employeeNo);

            return null;
        }

        // Same receive-time clamp ZKTeco applies: a terminal clock ahead of the
        // receive day is shifted back (keeping HH:MM) instead of being dropped.
        $eventTime = $this->clampToReceiveDay($eventTime, $recordedAt, $payload);

        $cardNo = $this->stringValue($access, ['cardNo', 'cardNoString']);
        $serialNo = $this->value($access, ['serialNo', 'serial'], null);
        $doorNo = $this->value($access, ['doorNo', 'door'], null);

        $category = $this->category($major, $inductive, $attendanceStatus, $employeeNo);
        $inOut = $this->inOutStatus($attendanceStatus);
        [$employeeId, $mappingSource] = $this->resolveEmployee($employeeNo, $device);

        $hash = hash('sha256', implode('|', [
            $device->device_id,
            $eventTime->toIso8601String(),
            $employeeNo,
            (string) $major,
            (string) $minor,
            (string) ($serialNo ?? ''),
            (string) ($doorNo ?? ''),
            $cardNo,
        ]));

        try {
            $event = HikvisionAccessEvent::query()->firstOrCreate(
                ['event_hash' => $hash],
                [
                    'raw_log_id' => $rawLogId,
                    'device_id' => $device->device_id,
                    'employee_no' => $employeeNo !== '' ? $employeeNo : null,
                    'employee_id' => $employeeId,
                    'mapping_source' => $mappingSource,
                    'event_time' => $eventTime,
                    'major_type' => $major,
                    'minor_type' => $minor,
                    'event_label' => $inductive !== '' ? $inductive : ($major.':'.$minor),
                    'event_category' => $category,
                    'door_no' => is_numeric($doorNo) ? (int) $doorNo : null,
                    'card_no' => $cardNo !== '' ? $cardNo : null,
                    'verify_mode' => $inductive !== '' ? $inductive : $attendanceStatus,
                    'in_out_status' => $inOut,
                    'serial_no' => is_numeric($serialNo) ? (int) $serialNo : null,
                    'payload' => $payload,
                    'recorded_at' => Carbon::now(),
                ]
            );
        } catch (QueryException $e) {
            $event = HikvisionAccessEvent::query()->where('event_hash', $hash)->first();

            if ($event === null) {
                throw $e;
            }
        }

        // A duplicate is normally acknowledged and forgotten. The exception is an
        // event that was previously skipped: the gate may have changed since (the
        // device got approved, or the employee was mapped), and that punch would
        // otherwise be lost forever because the device never resends it.
        if (! $event->wasRecentlyCreated && $event->skip_reason === null) {
            return $event;
        }

        $approved = $this->registry->approvedWithSector($device);

        // Report the most actionable reason first: an access-type event that is
        // missing its employee number is a mapping problem, not a classification
        // problem, and the operator needs to see that distinction.
        $accessMajors = array_map('intval', (array) config('hikvision.events.access_major_types', [1, 5]));
        $isAccessMajor = in_array($major, $accessMajors, true);

        $reason = match (true) {
            $isAccessMajor && $employeeId === null => 'no_employee',
            $category !== 'access' => 'not_access',
            $employeeId === null => 'no_employee',
            ! $approved => 'device_not_approved',
            default => null,
        };

        if ($reason !== null) {
            if ($event->skip_reason !== $reason) {
                $event->forceFill(['skip_reason' => $reason])->save();
            }

            $this->reportSkip($device, $reason, $rawLogId, $major, $minor, $employeeNo, $employeeId, $category, $approved);

            return $event;
        }

        if ($event->skip_reason !== null) {
            $event->forceFill(['skip_reason' => null])->save();
        }

        // A punch can pass every gate above and still fail to reach the day row:
        // the writer rejects an implausible stamp, or the write itself throws. That
        // used to be invisible (the event looked "recorded") and unrecoverable (the
        // duplicate was acknowledged and ignored). Record the outcome instead.
        try {
            $status = $this->workflow->recordVendorAccessEvent(
                $device->device_id,
                $employeeId,
                $eventTime,
                $inOut,
                'hikvision_push',
                'hikvision',
                $recordedAt
            );
        } catch (\Throwable $e) {
            Log::error('hikvision.attendance_write_failed', [
                'device_id' => $device->device_id,
                'employee_id' => $employeeId,
                'employee_no' => $employeeNo,
                'event_time' => $eventTime->toDateTimeString(),
                'error' => $e->getMessage(),
            ]);

            $status = 'write_failed';
        }

        if ($status !== 'recorded') {
            $event->forceFill(['skip_reason' => $status])->save();
        }

        return $event;
    }

    /**
     * A rejected punch must be distinguishable from a punch that never arrived.
     * Reasons match explainEventItems() so the diagnostics panel and the log agree.
     */
    private function reportSkip(
        HikvisionDevice $device,
        string $reason,
        ?int $rawLogId = null,
        int $major = 0,
        int $minor = 0,
        string $employeeNo = '',
        ?int $employeeId = null,
        ?string $category = null,
        ?bool $approved = null,
    ): void {
        Log::warning('hikvision.event_skipped', [
            'reason' => $reason,
            'device_id' => $device->device_id,
            'raw_log_id' => $rawLogId,
            'major' => $major,
            'minor' => $minor,
            'employee_no' => $employeeNo,
            'employee_id' => $employeeId,
            'category' => $category,
            'device_approved' => $approved,
        ]);
    }

    /**
     * Device clock ahead of the receive day is shifted back by the delta days while
     * keeping the device's HH:MM (industry ADMS practice). The original stamp is
     * preserved in the event payload for audit, matching the ZKTeco convention.
     *
     * @param  array<string, mixed>  $payload
     */
    private function clampToReceiveDay(Carbon $eventTime, ?Carbon $recordedAt, array &$payload): Carbon
    {
        if ($recordedAt === null || ! (bool) config('hikvision.attendance_repair.clamp_receive_time', true)) {
            return $eventTime;
        }

        $tz = (string) config('app.timezone');
        $eventDay = $eventTime->copy()->timezone($tz)->startOfDay();
        $receiveDay = $recordedAt->copy()->timezone($tz)->startOfDay();

        if ($eventDay->lessThanOrEqualTo($receiveDay)) {
            return $eventTime;
        }

        $days = (int) $receiveDay->diffInDays($eventDay);
        if ($days <= 0) {
            return $eventTime;
        }

        $original = $eventTime->copy()->timezone($tz)->toDateTimeString();

        Log::info('Hikvision: clamped event_time to recorded_at day', [
            'device_id' => $payload['deviceID'] ?? null,
            'shifted_days' => $days,
            'device_time_raw' => $original,
        ]);

        $payload['device_time_raw'] = $original;

        return $eventTime->copy()->subDays($days);
    }

    /**
     * Read-only counterpart of ingestEventItem(): decodes each item and reports the
     * exact gate that would stop it from reaching attendance. Writes nothing, so it
     * is safe to call from a diagnostics view on every poll.
     *
     * @param  array<int, array<string, mixed>>  $items
     * @return array<int, array<string, mixed>>
     */
    public function explainEventItems(HikvisionDevice $device, array $items): array
    {
        $approved = $this->registry->approvedWithSector($device);
        $verdicts = [];

        foreach ($items as $item) {
            if (! is_array($item)) {
                continue;
            }

            $uuid = (string) ($item['UUID'] ?? '');
            $payload = $this->decoder->decodeData($item['dataFormat'] ?? null, $item['data'] ?? null);

            if ($payload === null) {
                $verdicts[] = $this->verdict($uuid, null, null, '', null, null, 0, 0, '', '', $approved, 'undecodable');

                continue;
            }

            $access = $payload['AccessControllerEvent'] ?? $payload['AcsEvent'] ?? $payload;
            if (! is_array($access)) {
                $verdicts[] = $this->verdict($uuid, null, null, '', null, null, 0, 0, '', '', $approved, 'not_an_access_event');

                continue;
            }

            $employeeNo = $this->stringValue($access, ['employeeNoString', 'employeeNo', 'EmployeeNo']);
            $eventTime = $this->eventTime($payload, $access);
            $major = (int) $this->value($access, ['majorEventType', 'major'], 0);
            $minor = (int) $this->value($access, ['subEventType', 'minor'], 0);
            $inductive = $this->stringValue($access, ['inductiveEventType', 'inductiveEvent']);
            $attendanceStatus = $this->stringValue($access, ['attendanceStatus']);

            if ($eventTime === null) {
                $verdicts[] = $this->verdict($uuid, $payload, null, $employeeNo, null, null, $major, $minor, $inductive, $attendanceStatus, $approved, 'no_event_time');

                continue;
            }

            $category = $this->category($major, $inductive, $attendanceStatus, $employeeNo);
            [$employeeId, $mappingSource] = $this->resolveEmployee($employeeNo, $device);

            $accessMajors = array_map('intval', (array) config('hikvision.events.access_major_types', [1, 5]));
            $isAccessMajor = in_array($major, $accessMajors, true);

            $reason = match (true) {
                $isAccessMajor && $employeeId === null => 'no_employee',
                $category !== 'access' => 'not_access',
                $employeeId === null => 'no_employee',
                ! $approved => 'device_not_approved',
                default => 'would_record',
            };

            $verdicts[] = $this->verdict($uuid, $payload, $eventTime, $employeeNo, $employeeId, $mappingSource, $major, $minor, $inductive, $attendanceStatus, $approved, $reason);
        }

        return $verdicts;
    }

    /**
     * @param  array<string, mixed>|null  $payload
     * @return array<string, mixed>
     */
    private function verdict(
        string $uuid,
        ?array $payload,
        ?Carbon $eventTime,
        string $employeeNo,
        ?int $employeeId,
        ?string $mappingSource,
        int $major,
        int $minor,
        string $inductive,
        string $attendanceStatus,
        bool $approved,
        string $reason,
    ): array {
        return [
            'uuid' => $uuid,
            'event_time' => $eventTime?->format('Y-m-d H:i:s'),
            'employee_no' => $employeeNo,
            'employee_id' => $employeeId,
            'mapping_source' => $mappingSource,
            'major' => $major,
            'minor' => $minor,
            'inductive' => $inductive,
            'attendance_status' => $attendanceStatus,
            'device_approved' => $approved,
            'category' => $payload === null
                ? null
                : $this->category(
                    $major,
                    $inductive,
                    $attendanceStatus,
                    $employeeNo
                ),
            'reason' => $reason,
        ];
    }

    private function category(int $major, string $inductive, string $attendanceStatus, string $employeeNo): string
    {
        if ($inductive === 'authenticationFailed') {
            return 'alarm';
        }

        $accessMajors = (array) config('hikvision.events.access_major_types', [1, 5]);
        $isAccessMajor = in_array($major, array_map('intval', $accessMajors), true);

        $accessStatuses = ['checkin', 'checkout', 'breakin', 'breakout', 'overtimein', 'overtimeout'];
        $hasAccessSignal = $inductive === 'authenticated'
            || in_array(strtolower($attendanceStatus), $accessStatuses, true);

        if ($employeeNo !== '' && ($isAccessMajor || $hasAccessSignal)) {
            return 'access';
        }

        $map = (array) config('hikvision.events.categories', []);

        return (string) ($map[$inductive] ?? config('hikvision.events.default_category', 'system'));
    }

    private function inOutStatus(string $attendanceStatus): int
    {
        if (is_numeric($attendanceStatus)) {
            return match ((int) $attendanceStatus) {
                0 => 0,
                1 => 1,
                default => 2,
            };
        }

        $map = (array) config('hikvision.events.attendance_status_map', []);

        return (int) ($map[$attendanceStatus] ?? 2);
    }

    /**
     * A terminal number becomes an ERP employee id only when that employee
     * actually exists. A free-form number typed into the terminal's own UI must
     * never be trusted as an id, otherwise one user's punch is written against
     * an unrelated employee who shares the number.
     *
     * @return array{0: ?int, 1: ?string}  [erp_employee_id, mapping source]
     */
    private function resolveEmployee(string $employeeNo, ?HikvisionDevice $device = null): array
    {
        $employeeNo = trim($employeeNo);
        if ($employeeNo === '') {
            return [null, null];
        }

        $cacheKey = ($device?->device_id ?? '').'|'.$employeeNo;
        if (isset($this->employeeResolutionCache[$cacheKey])) {
            return $this->employeeResolutionCache[$cacheKey];
        }

        $result = [null, null];

        if (ctype_digit($employeeNo)) {
            $id = (int) $employeeNo;
            if ($id > 0 && ErpEmployee::query()->where('erp_employee_id', $id)->exists()) {
                $result = [$id, 'erp_id'];
            }
        }

        if ($result[0] === null) {
            $byPin = ErpEmployee::query()->where('pin', $employeeNo)->value('erp_employee_id');
            if (is_numeric($byPin) && (int) $byPin > 0) {
                $result = [(int) $byPin, 'pin'];
            }
        }

        if ($result[0] === null) {
            $byEmployeeCode = ErpEmployee::query()->where('emp_id', $employeeNo)->value('erp_employee_id');
            if (is_numeric($byEmployeeCode) && (int) $byEmployeeCode > 0) {
                $result = [(int) $byEmployeeCode, 'emp_id'];
            }
        }

        if ($result[0] === null && $device !== null) {
            $byRoster = HikvisionDeviceUser::query()
                ->where('device_id', $device->device_id)
                ->where('employee_no', $employeeNo)
                ->value('employee_id');

            if (is_numeric($byRoster) && (int) $byRoster > 0) {
                $result = [(int) $byRoster, 'device_roster'];
            }
        }

        return $this->employeeResolutionCache[$cacheKey] = $result;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $access
     */
    private function eventTime(array $payload, array $access): ?Carbon
    {
        $raw = $this->value($payload, ['dateTime', 'eventTime', 'time'])
            ?? $this->value($access, ['dateTime', 'eventTime', 'time']);

        if (! is_scalar($raw) || trim((string) $raw) === '') {
            return null;
        }

        try {
            return Carbon::parse(
                (string) $raw,
                (string) config('hikvision.timezone', config('app.timezone'))
            )->timezone(config('app.timezone'));
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @param  array<string, mixed>  $source
     * @param  list<string>  $keys
     */
    private function value(array $source, array $keys, mixed $default = null): mixed
    {
        foreach ($keys as $key) {
            if (array_key_exists($key, $source) && $source[$key] !== null) {
                return $source[$key];
            }
        }

        return $default;
    }

    /**
     * @param  array<string, mixed>  $source
     * @param  list<string>  $keys
     */
    private function stringValue(array $source, array $keys): string
    {
        $value = $this->value($source, $keys);

        return is_scalar($value) ? trim((string) $value) : '';
    }
}
