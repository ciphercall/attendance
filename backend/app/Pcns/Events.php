<?php

namespace App\Pcns;

use App\Services\ZKTeco\ZktecoDevicePresence;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The PCNS event catalog for this instance.
 *
 * Two events, both detector-driven (nothing in the app emitted a notification
 * before, so `pcns:scan` walks the two real data sources):
 *
 *  1. `{app}.device.offline`  — approved ZKTeco/Hikvision terminals that stopped
 *     checking in (ZKTeco: no `/iclock` raw log inside the presence window;
 *     Hikvision: `hikvision_devices.last_seen_at` older than the presence window).
 *  2. `{app}.employee.absent` — approved HRM employees with no attendance day
 *     (`new_attendance_requests`) for today, scanned after the day has closed.
 *
 * Event and route keys are prefixed with `config('pcns.app')` at runtime; the
 * permissions (`device.offline.notify`, `employee.absent.notify`) are not.
 */
final class Events
{
    public static function deviceRoute(): string
    {
        return self::prefix('device.view');
    }

    public static function employeeRoute(): string
    {
        return self::prefix('employee.view');
    }

    public static function deviceEvent(): string
    {
        return self::prefix('device.offline');
    }

    public static function absentEvent(): string
    {
        return self::prefix('employee.absent');
    }

    private static function prefix(string $suffix): string
    {
        return ((string) config('pcns.app')).'.'.$suffix;
    }

    public static function routes(): array
    {
        return [
            self::deviceRoute() => [
                'url_pattern' => '/machines-attendance/attendance-devices/{id}',
                'label' => 'Attendance device',
            ],
            self::employeeRoute() => [
                'url_pattern' => '/machines-attendance/employee-attendance/{id}',
                'label' => 'Employee attendance',
            ],
        ];
    }

    public static function all(): array
    {
        $device = ['{id}', '{device_name}', '{device_sn}', '{device_type}'];
        $employee = ['{id}', '{employee_name}', '{emp_id}', '{date}'];

        $base = static fn (string $permission, array $opts = []) => $opts + [
            'schema_version' => 1,
            'default_priority' => 'high',
            'mandatory' => false,
            'permission' => $permission,
            'condition_fields' => [],
            // These records have no creator user, so `requester` resolves to
            // nobody; the editor offers role/user/approver.
            'recipient_kinds' => ['role', 'user', 'approver'],
            'reminder_allowed' => false,
            'escalate_event' => null,
            'approver_permission' => $permission,
            'record_status' => null,
            'placeholders' => [],
        ];

        return [
            self::deviceEvent() => $base('device.offline.notify', [
                'label' => 'Device offline',
                'record_type' => 'device',
                'route_key' => self::deviceRoute(),
                'default_priority' => 'critical',
                'placeholders' => $device,
                'condition_fields' => [
                    'min_offline_minutes' => [
                        'label' => 'Minimum offline minutes',
                        'record_field' => 'offline_minutes',
                        'type' => 'number',
                    ],
                ],
                'reminder_allowed' => true,
            ]),
            self::absentEvent() => $base('employee.absent.notify', [
                'label' => 'Employee absent',
                'record_type' => 'employee',
                'route_key' => self::employeeRoute(),
                'default_priority' => 'normal',
                'placeholders' => $employee,
                'reminder_allowed' => true,
            ]),
        ];
    }

    public static function get(string $key): ?array
    {
        return self::all()[$key] ?? null;
    }

    public static function routeKeys(): array
    {
        return array_keys(self::routes());
    }

    public static function meta(): array
    {
        $out = [];
        foreach (self::all() as $key => $def) {
            $out[] = [
                'event_key' => $key,
                'label' => $def['label'],
                'default_priority' => $def['default_priority'],
                'placeholders' => $def['placeholders'],
                'condition_fields' => $def['condition_fields'],
                'recipient_kinds' => $def['recipient_kinds'],
                'reminder_allowed' => $def['reminder_allowed'],
                'record_type' => $def['record_type'],
                'route_key' => $def['route_key'],
            ];
        }

        return $out;
    }

    public static function routeRecord(string $routeKey, $id): ?object
    {
        return match ($routeKey) {
            self::deviceRoute() => self::device($id),
            self::employeeRoute() => self::employee($id),
            default => null,
        };
    }

    public static function eventRecord(string $eventKey, $id): ?object
    {
        $def = self::get($eventKey);

        return $def ? self::routeRecord($def['route_key'], $id) : null;
    }

    /**
     * Attendance device (ZKTeco or Hikvision) as a notification record.
     */
    public static function device($id): ?object
    {
        if (! Schema::hasTable('new_attendance_devices')) {
            return null;
        }
        $row = DB::table('new_attendance_devices')
            ->whereNull('deleted_at')
            ->where('id', $id)
            ->first([
                'id',
                'device_sn',
                'device_identifier',
                'device_name',
                'device_type',
                'model',
                'sector_id',
                'status',
                'registered_users_count',
                'created_at',
            ]);

        return $row ? self::deviceRecord($row) : null;
    }

    private static function deviceRecord(object $row): object
    {
        $lastSeen = self::lastSeenFor($row);
        $since = $lastSeen ?? (empty($row->created_at) ? null : Carbon::parse($row->created_at));
        $label = trim((string) ($row->device_name ?? ''));
        if ($label === '') {
            $label = trim((string) ($row->device_identifier ?? $row->device_sn ?? ''));
        }

        return (object) [
            'id' => (int) $row->id,
            'device_name' => $label !== '' ? $label : 'Device #'.$row->id,
            'device_sn' => (string) ($row->device_sn ?? ($row->device_identifier ?? '')),
            'device_type' => (string) ($row->device_type ?? ''),
            'model' => $row->model ?? null,
            'sector_id' => isset($row->sector_id) ? (int) $row->sector_id : null,
            'status' => (string) ($row->status ?? ''),
            'last_seen_at' => $lastSeen?->toIso8601String(),
            'offline_minutes' => $since ? max(0, (int) $since->diffInMinutes(now())) : 0,
            'created_at' => $row->created_at,
        ];
    }

    /**
     * Approved employee as a notification record. The absent date is "today"
     * because the detector runs for the day that just closed.
     */
    public static function employee($id): ?object
    {
        if (! Schema::hasTable('erp_employees')) {
            return null;
        }
        $row = DB::table('erp_employees')
            ->where('erp_employee_id', $id)
            ->first([
                'erp_employee_id',
                'emp_id',
                'pin',
                'name',
                'employment_status',
                'sector_id',
                'department_name',
                'designation_name',
                'created_at',
            ]);

        return $row ? self::employeeRecord($row) : null;
    }

    private static function employeeRecord(object $row): object
    {
        $name = trim((string) ($row->name ?? ''));

        return (object) [
            'id' => (int) $row->erp_employee_id,
            'employee_name' => $name !== '' ? $name : 'Employee #'.$row->erp_employee_id,
            'name' => $name,
            'emp_id' => (string) ($row->emp_id ?? ''),
            'employment_status' => (string) ($row->employment_status ?? 'approved'),
            'sector_id' => isset($row->sector_id) ? (int) $row->sector_id : null,
            'department_name' => $row->department_name ?? null,
            'designation_name' => $row->designation_name ?? null,
            'absent_date' => now()->toDateString(),
            'created_at' => $row->created_at,
        ];
    }

    /**
     * Single-company app: every record belongs to the configured company ref.
     */
    public static function companyRef(?object $record = null): string
    {
        return (string) config('pcns.company_ref', '1');
    }

    public static function matches(string $eventKey, object $record, array $conditions): bool
    {
        $def = self::get($eventKey);
        if (! $def) {
            return false;
        }
        foreach (($def['condition_fields'] ?? []) as $key => $meta) {
            $threshold = $conditions[$key] ?? null;
            if ($threshold === null || $threshold === '') {
                continue;
            }
            $field = $meta['record_field'] ?? null;
            if ($field && (float) ($record->$field ?? 0) < (float) $threshold) {
                return false;
            }
        }

        return true;
    }

    public static function statusMatches(string $eventKey, object $record): bool
    {
        $def = self::get($eventKey);
        $expected = $def['record_status'] ?? null;
        if ($expected === null) {
            return true;
        }

        return strtolower((string) ($record->status ?? '')) === $expected;
    }

    public static function placeholderValues(object $record): array
    {
        return [
            '{id}' => (string) ($record->id ?? ''),
            '{device_name}' => (string) ($record->device_name ?? ''),
            '{device_sn}' => (string) ($record->device_sn ?? ''),
            '{device_type}' => (string) ($record->device_type ?? ''),
            '{employee_name}' => (string) ($record->employee_name ?? ''),
            '{emp_id}' => (string) ($record->emp_id ?? ''),
            '{date}' => (string) ($record->absent_date ?? ''),
        ];
    }

    /* ---------------------------------------------------------------------
     |  Detectors
     | ------------------------------------------------------------------- */

    /**
     * The most recent proof of life for one device row, or null when it has
     * never been seen. Both vendors are polled, never dialled: ZKTeco liveness
     * is the newest `/iclock` raw log, Hikvision liveness is `last_seen_at`.
     */
    public static function lastSeenFor(object $row): ?Carbon
    {
        $type = (string) ($row->device_type ?? '');

        if ($type === 'hikvision') {
            if (! Schema::hasTable('hikvision_devices')) {
                return null;
            }
            $value = DB::table('hikvision_devices')
                ->where('attendance_device_id', $row->id)
                ->value('last_seen_at');

            return $value ? Carbon::parse($value) : null;
        }

        if ($type !== 'zkteco') {
            return null;
        }
        $sn = trim((string) ($row->device_sn ?? ''));
        if ($sn === '') {
            return null;
        }

        return app(ZktecoDevicePresence::class)->lastSeen($sn);
    }

    /**
     * Same liveness answer the dashboard gives: ZKTeco through
     * `ZktecoDevicePresence::isOnline()`, Hikvision through `last_seen_at`
     * against `devices.presence.hikvision_online_minutes`.
     */
    public static function deviceOnline(object $row, ?Carbon $lastSeen = null): bool
    {
        $type = (string) ($row->device_type ?? '');

        if ($type === 'zkteco') {
            $sn = trim((string) ($row->device_sn ?? ''));

            return $sn !== '' && app(ZktecoDevicePresence::class)->isOnline($sn);
        }

        if ($type === 'hikvision') {
            $lastSeen ??= self::lastSeenFor($row);
            $minutes = max(1, (int) config('devices.presence.hikvision_online_minutes', 10));

            return $lastSeen !== null && $lastSeen->gt(now()->subMinutes($minutes));
        }

        return false;
    }

    /**
     * Approved terminals that are currently offline (and have been silent for
     * at least `pcns.offline.grace_minutes`).
     *
     * @return Collection<int, object>
     */
    public static function offlineDevices(): Collection
    {
        if (! Schema::hasTable('new_attendance_devices')) {
            return collect();
        }
        $grace = max(1, (int) config('pcns.offline.grace_minutes', 15));

        return DB::table('new_attendance_devices')
            ->whereNull('deleted_at')
            ->where('status', 'approved')
            ->whereIn('device_type', ['zkteco', 'hikvision'])
            ->orderBy('id')
            ->get([
                'id',
                'device_sn',
                'device_identifier',
                'device_name',
                'device_type',
                'model',
                'sector_id',
                'status',
                'created_at',
            ])
            ->filter(static function ($row) use ($grace) {
                $lastSeen = self::lastSeenFor($row);
                if (self::deviceOnline($row, $lastSeen)) {
                    return false;
                }
                $since = $lastSeen ?? (empty($row->created_at) ? null : Carbon::parse($row->created_at));

                return $since !== null && $since->lte(now()->subMinutes($grace));
            })
            ->values();
    }

    /**
     * Dedupe window for a device-offline episode: one notification while the
     * last sign of life stays the same, a fresh one only when the terminal
     * comes back and drops again (or, for a never-seen device, once a day).
     */
    public static function offlineSuffix(object $record): string
    {
        $lastSeen = $record->last_seen_at ?? null;
        if ($lastSeen) {
            return 'offline:'.Carbon::parse($lastSeen)->format('Y-m-d\TH:i');
        }

        return 'offline:never:'.now()->toDateString();
    }

    public static function absentScanAllowed(): bool
    {
        if (! Schema::hasTable('erp_employees') || ! Schema::hasTable('new_attendance_requests')) {
            return false;
        }

        $cutoff = trim((string) config('pcns.absent.cutoff', '18:00'));
        if ($cutoff !== '' && $cutoff !== '00:00') {
            try {
                if (now()->lt(Carbon::parse(now()->toDateString().' '.$cutoff))) {
                    return false;
                }
            } catch (\Throwable) {
                // A malformed cutoff never blocks the detector.
            }
        }

        // Friday/Saturday is the weekend everywhere else in this app.
        if (config('pcns.absent.skip_weekend', true) && in_array(now()->dayOfWeekIso, [5, 6], true)) {
            return false;
        }

        return true;
    }

    /**
     * Approved employees with no attendance day for today.
     *
     * `new_attendance_requests` is the attendance-day table (one row per
     * employee and date; a rejected row means the day was refused, not worked).
     *
     * @return Collection<int, object>
     */
    public static function absentEmployees(): Collection
    {
        if (! Schema::hasTable('erp_employees') || ! Schema::hasTable('new_attendance_requests')) {
            return collect();
        }

        $date = now()->toDateString();
        $present = DB::table('new_attendance_requests')
            ->whereDate('request_date', $date)
            ->whereRaw('LOWER(status) <> ?', ['rejected'])
            ->distinct()
            ->pluck('employee_id');

        if ($present->isEmpty()) {
            // Nobody has an attendance day at all, so the punch feed is almost
            // certainly down. Flagging the whole roster absent is pure noise.
            logger()->warning('pcns.absent.skipped', ['reason' => 'no attendance rows', 'date' => $date]);

            return collect();
        }

        return DB::table('erp_employees')
            ->where('employment_status', 'approved')
            ->whereNotIn('erp_employee_id', $present->all())
            ->orderBy('erp_employee_id')
            ->limit(max(1, (int) config('pcns.absent.max_per_scan', 500)))
            ->get([
                'erp_employee_id',
                'emp_id',
                'pin',
                'name',
                'employment_status',
                'sector_id',
                'department_name',
                'designation_name',
                'created_at',
            ]);
    }

    public static function reminderCandidates(string $eventKey): iterable
    {
        if ($eventKey === self::deviceEvent()) {
            return self::offlineDevices()->map(static fn ($row) => (object) ['id' => (int) $row->id]);
        }
        if ($eventKey === self::absentEvent()) {
            if (! self::absentScanAllowed()) {
                return [];
            }

            return self::absentEmployees()->map(static fn ($row) => (object) ['id' => (int) $row->erp_employee_id]);
        }

        return [];
    }

    public static function scan(): void
    {
        $emit = static function (string $eventKey, ?object $record, array $context = []) {
            if (! $record) {
                return;
            }
            DB::transaction(static function () use ($eventKey, $record, $context) {
                Outbox::emit($eventKey, $record, $context);
            });
        };

        foreach (self::offlineDevices() as $row) {
            $record = self::deviceRecord($row);
            $emit(self::deviceEvent(), $record, ['dedupe_suffix' => self::offlineSuffix($record)]);
        }

        if (! self::absentScanAllowed()) {
            return;
        }

        $date = now()->toDateString();
        foreach (self::absentEmployees() as $row) {
            $emit(self::absentEvent(), self::employeeRecord($row), ['dedupe_suffix' => 'absent:'.$date]);
        }
    }

    public static function defaultRules(): array
    {
        return [
            self::deviceEvent() => [
                'enabled' => false,
                'priority' => 'critical',
                'recipients' => [['kind' => 'approver', 'ref' => null]],
                'messages' => [
                    'bn' => ['ডিভাইস অফলাইন', 'ডিভাইস {device_name} ({device_sn}) অফলাইন রয়েছে।'],
                    'en' => ['Device offline', 'Device {device_name} ({device_sn}) is offline.'],
                ],
            ],
            self::absentEvent() => [
                'enabled' => false,
                'priority' => 'normal',
                'recipients' => [['kind' => 'approver', 'ref' => null]],
                'messages' => [
                    'bn' => ['কর্মী অনুপস্থিত', 'কর্মী {employee_name} ({emp_id}) {date} তারিখে কোনো হাজিরা দেননি।'],
                    'en' => ['Employee absent', 'Employee {employee_name} ({emp_id}) has no attendance record for {date}.'],
                ],
            ],
        ];
    }
}
