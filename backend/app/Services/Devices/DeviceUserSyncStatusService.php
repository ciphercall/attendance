<?php

namespace App\Services\Devices;

use App\Models\AttendanceDevice;
use App\Models\DeviceUserSyncState;
use App\Models\DeviceUserTemplate;
use App\Models\ErpEmployee;
use App\Models\HikvisionDeviceCommand;
use App\Models\HikvisionDeviceUser;
use App\Models\ZktecoDeviceCommand;
use App\Models\ZktecoDeviceUser;
use App\Services\Hikvision\HikvisionDeviceResolver;
use App\Support\Devices\DeviceUserSyncStatus;
use Illuminate\Support\Collection;

/**
 * Computes the real per-employee, per-device sync picture from the device
 * command rows — the only place that records what a terminal actually
 * collected and acknowledged. `device_user_sync_states` is optimistic (written
 * when a command was queued), so it is only a fallback hint here.
 */
class DeviceUserSyncStatusService
{
    /**
     * Command-template fragments that identify which credential a ZKTeco
     * command row carries.
     *
     * @var array<string, list<string>>
     */
    private const ZKTECO_CREDENTIAL_MARKERS = [
        'face' => ['DATA UPDATE biophoto'],
        'fingerprint' => ['DATA UPDATE biodata'],
        'card' => ['CardNo='],
        'password' => ['Password='],
        'pin' => ['DATA UPDATE user', 'DATA DELETE'],
    ];

    /**
     * Hikvision command types per credential.
     *
     * @var array<string, list<string>>
     */
    private const HIKVISION_CREDENTIAL_TYPES = [
        'pin' => ['user_setup', 'user_delete'],
        'card' => ['card_setup'],
        'password' => ['user_setup'],
        'face' => ['face_setup'],
        'fingerprint' => ['fingerprint_setup'],
    ];

    /**
     * The full matrix for the selected employees across the given devices.
     *
     * @param  list<int>  $employeeIds
     * @param  Collection<int, AttendanceDevice>  $devices
     * @return array<int, array{employee_id: int, name: string, devices: array<int, array<string, mixed>>, rollup: string, rollup_label: string, rollup_tone: string, synced_devices: int, total_devices: int, biometrics: array<string, mixed>}>
     */
    public function matrix(array $employeeIds, Collection $devices): array
    {
        $employeeIds = array_values(array_unique(array_filter(array_map('intval', $employeeIds))));
        if ($employeeIds === [] || $devices->isEmpty()) {
            return [];
        }

        $commands = $this->latestCommandsByEmployee($employeeIds, $devices);
        $states = DeviceUserSyncState::query()
            ->whereIn('employee_id', $employeeIds)
            ->get()
            ->keyBy(fn (DeviceUserSyncState $state) => $state->employee_id.'|'.$state->attendance_device_id);
        $names = $this->names($employeeIds);

        $matrix = [];
        foreach ($employeeIds as $employeeId) {
            $deviceRows = [];
            $statuses = [];

            foreach ($devices as $device) {
                $row = $this->deviceRow($employeeId, $device, $commands, $states);
                $deviceRows[] = $row;
                $statuses[] = $row['rollup'];
            }

            $rollup = DeviceUserSyncStatus::rollUp($statuses);

            $matrix[] = [
                'employee_id' => $employeeId,
                'name' => $names[$employeeId] ?? 'Employee #'.$employeeId,
                'devices' => $deviceRows,
                'rollup' => $rollup,
                'rollup_label' => DeviceUserSyncStatus::label($rollup),
                'rollup_tone' => DeviceUserSyncStatus::tone($rollup),
                'synced_devices' => count(array_filter($statuses, fn (string $s) => DeviceUserSyncStatus::isSynced($s))),
                'total_devices' => count($statuses),
                'biometrics' => $this->biometricInventory($employeeId),
            ];
        }

        return $matrix;
    }

    /**
     * Devices a given employee has been queued to / acked on, for the KPI strip
     * and for the CSV export.
     *
     * @param  list<int>  $employeeIds
     * @return array<int, array{employee_id: int, name: string, devices: int, synced: int, failed: int}>
     */
    public function summary(array $employeeIds): array
    {
        $employeeIds = array_values(array_unique(array_filter(array_map('intval', $employeeIds))));
        if ($employeeIds === []) {
            return [];
        }

        $names = $this->names($employeeIds);
        $rows = DeviceUserSyncState::query()
            ->whereIn('employee_id', $employeeIds)
            ->selectRaw('employee_id, count(*) as devices, sum(case when last_status = ? then 1 else 0 end) as synced, sum(case when last_status = ? then 1 else 0 end) as failed', ['queued', 'failed'])
            ->groupBy('employee_id')
            ->get()
            ->keyBy('employee_id');

        $summary = [];
        foreach ($employeeIds as $employeeId) {
            $row = $rows->get($employeeId);
            $summary[$employeeId] = [
                'employee_id' => $employeeId,
                'name' => $names[$employeeId] ?? 'Employee #'.$employeeId,
                'devices' => (int) ($row->devices ?? 0),
                'synced' => (int) ($row->synced ?? 0),
                'failed' => (int) ($row->failed ?? 0),
            ];
        }

        return $summary;
    }

    /**
     * Users actually registered on a device, for the right-hand pane. Falls back
     * to an empty list when the vendor has never reported its roster.
     *
     * `name` is the device-reported name (what the terminal last told us); when
     * a terminal has never reported one — most Hikvision rows, whose mirror
     * `name` only fills from a processed ack or a read-back — the pane falls
     * back to the ERP directory name so the row still identifies the person.
     * The fallback is display-only: `name_source` says where the shown name
     * came from, and `name_state` still reflects only the device's own report,
     * so a directory name can never read as "Name applied".
     *
     * @return list<array{pin: string, name: string, directory_name: ?string, name_source: string, employee_id: ?int, status: string, in_erp: bool}>
     */
    public function deviceRoster(AttendanceDevice $device, array $erpIds = []): array
    {
        if ($device->device_type === 'zkteco') {
            $deviceSn = (string) ($device->device_sn ?: $device->device_identifier);
            if ($deviceSn === '') {
                return [];
            }

            $rows = ZktecoDeviceUser::query()
                ->where('device_sn', $deviceSn)
                ->where('status', '!=', 'deleted')
                ->orderBy('pin')
                ->get(['pin', 'name', 'sent_name', 'name_confirmed_at', 'employee_id', 'status']);

            $directory = $this->displayNames($rows
                ->map(fn (ZktecoDeviceUser $user): int => (int) ($user->employee_id ?: $user->pin))
                ->filter(fn (int $id): bool => $id > 0)
                ->unique()
                ->values()
                ->all());

            return $rows
                ->map(function (ZktecoDeviceUser $user) use ($directory, $erpIds): array {
                    $key = (int) ($user->employee_id ?: $user->pin);
                    $reported = trim((string) ($user->name ?? ''));
                    $directoryName = $directory[$key] ?? null;

                    return [
                        'pin' => (string) $user->pin,
                        'name' => $reported !== '' ? $reported : ($directoryName ?? '—'),
                        'directory_name' => $directoryName,
                        'name_source' => $reported !== '' ? 'device' : ($directoryName !== null ? 'directory' : 'none'),
                        'sent_name' => $user->sent_name,
                        'sent_bytes' => filled($user->sent_name) ? strlen((string) $user->sent_name) : null,
                        'name_state' => $this->nameState($user->nameApplied()),
                        'employee_id' => $user->employee_id,
                        'status' => (string) ($user->status ?: 'active'),
                        // The PIN is the employee id; rows imported from the device
                        // can carry no employee_id, and matching only on it would
                        // make an active employee look like a purge candidate.
                        'in_erp' => $erpIds === [] || in_array($key, $erpIds, true),
                    ];
                })
                ->all();
        }

        if ($device->device_type === 'hikvision') {
            $hikvision = app(HikvisionDeviceResolver::class)->forAttendanceDevice($device);
            if ($hikvision === null) {
                return [];
            }

            $rows = HikvisionDeviceUser::query()
                ->where('device_id', $hikvision->device_id)
                // Same rule as ZKTeco: a row we marked deleted is no longer on
                // the terminal, so it must not be counted or offered as an
                // orphan again. Nullable status keeps older imported rows.
                ->where(function ($query): void {
                    $query->whereNull('status')->orWhere('status', '!=', 'deleted');
                })
                ->orderBy('employee_no')
                ->get(['employee_no', 'name', 'sent_name', 'name_confirmed_at', 'employee_id', 'status']);

            $directory = $this->displayNames($rows
                ->map(fn (HikvisionDeviceUser $user): int => (int) ($user->employee_id ?: $user->employee_no))
                ->filter(fn (int $id): bool => $id > 0)
                ->unique()
                ->values()
                ->all());

            return $rows
                ->map(function (HikvisionDeviceUser $user) use ($directory, $erpIds): array {
                    $key = (int) ($user->employee_id ?: $user->employee_no);
                    $reported = trim((string) ($user->name ?? ''));
                    $directoryName = $directory[$key] ?? null;

                    return [
                        'pin' => (string) $user->employee_no,
                        'name' => $reported !== '' ? $reported : ($directoryName ?? '—'),
                        'directory_name' => $directoryName,
                        'name_source' => $reported !== '' ? 'device' : ($directoryName !== null ? 'directory' : 'none'),
                        'sent_name' => $user->sent_name,
                        'sent_bytes' => filled($user->sent_name) ? strlen((string) $user->sent_name) : null,
                        'name_state' => $this->nameState($user->nameApplied()),
                        'employee_id' => $user->employee_id !== null ? (int) $user->employee_id : null,
                        'status' => (string) ($user->status ?: 'pending'),
                        // employeeNo is the PIN (employee id) on Hikvision too.
                        'in_erp' => $erpIds === [] || in_array($key, $erpIds, true),
                    ];
                })
                ->all();
        }

        return [];
    }

    /**
     * Turn the tri-state into a label the panel can render.
     *
     * `name` is what the terminal reports, `sent_name` is what we asked for, so
     * a mismatch means the device is still holding an older name.
     */
    private function nameState(?bool $applied): string
    {
        return match ($applied) {
            true => 'applied',
            false => 'not_applied',
            default => 'unknown',
        };
    }

    /**
     * Registered users whose ERP employee no longer exists (or was never
     * matched): the "clean up the device" list.
     *
     * @return list<array{pin: string, name: string}>
     */
    public function orphans(AttendanceDevice $device, array $erpIds): array
    {
        $roster = $this->deviceRoster($device, $erpIds);

        return array_values(array_map(
            fn (array $row): array => ['pin' => $row['pin'], 'name' => $row['name']],
            array_filter($roster, fn (array $row) => ! $row['in_erp'])
        ));
    }

    /**
     * What we mirror, and the largest roster we have ever observed.
     *
     * These are deliberately not compared. The high-water mark is the most
     * distinct PINs ever parsed from one reply, so it is a lower bound on what
     * the terminal holds — never its true size, which this protocol cannot
     * report. A delta against a lower bound is what produced a "-489 on device"
     * reading for a terminal actually holding 1200+ users, so no delta exists.
     *
     * @param  int|null  $mirrorCount  pass the already-computed roster size to
     *                                 avoid a second query, or null to read it
     * @return array{mirror: int, high_water: ?int, at: ?string}
     */
    public function rosterObservation(AttendanceDevice $device, ?int $mirrorCount = null): array
    {
        $highWater = $device->observed_user_high_water;

        return [
            'mirror' => $mirrorCount ?? count($this->deviceRoster($device)),
            'high_water' => $highWater === null ? null : (int) $highWater,
            'at' => $device->observed_user_high_water_at?->toDateTimeString(),
        ];
    }

    /**
     * Counts for the page's top KPI strip.
     *
     * @param  Collection<int, AttendanceDevice>  $devices
     * @return array<string, int>
     */
    public function kpis(Collection $devices): array
    {
        $zktecoCount = $devices->where('device_type', 'zkteco')->count();
        $hikvisionCount = $devices->where('device_type', 'hikvision')->count();

        $registered = 0;
        foreach ($devices as $device) {
            $registered += count($this->deviceRoster($device));
        }

        return [
            'devices' => $devices->count(),
            'zkteco' => $zktecoCount,
            'hikvision' => $hikvisionCount,
            'registered_users' => $registered,
            // Live backlog: rows the terminals still have to collect.
            'pending_commands' => ZktecoDeviceCommand::query()->whereIn('status', ['pending', 'sent'])->count()
                + HikvisionDeviceCommand::query()->whereIn('status', ['pending', 'sent'])->count(),
            // Failures are an ever-growing ledger, so only the last day is shown.
            'failed_commands' => ZktecoDeviceCommand::query()
                ->where('status', 'failed')
                ->where('updated_at', '>=', now()->subDay())
                ->count()
                + HikvisionDeviceCommand::query()
                    ->where('status', 'failed')
                    ->where('updated_at', '>=', now()->subDay())
                    ->count(),
        ];
    }

    /**
     * Latest command per (employee, device) so the matrix shows the newest
     * state rather than every historical attempt.
     *
     * @param  list<int>  $employeeIds
     * @param  Collection<int, AttendanceDevice>  $devices
     * @return array<string, list<array{credential: string, status: string, at: ?string, error: ?string}>>
     */
    private function latestCommandsByEmployee(array $employeeIds, Collection $devices): array
    {
        $zktecoSns = $devices->where('device_type', 'zkteco')
            ->map(fn (AttendanceDevice $d) => (string) ($d->device_sn ?: $d->device_identifier))
            ->filter()
            ->values()
            ->all();

        $resolver = app(HikvisionDeviceResolver::class);
        $hikvisionDeviceIds = [];
        foreach ($devices->where('device_type', 'hikvision') as $hikvisionDevice) {
            $profile = $resolver->forAttendanceDevice($hikvisionDevice);
            if ($profile !== null) {
                $hikvisionDeviceIds[(int) $hikvisionDevice->id] = $profile->device_id;
            }
        }

        $byEmployeeDevice = [];

        if ($zktecoSns !== []) {
            $rows = ZktecoDeviceCommand::query()
                ->whereIn('device_sn', $zktecoSns)
                ->whereIn('pin', $employeeIds)
                ->orderByDesc('id')
                ->get(['device_sn', 'pin', 'command_template', 'status', 'sent_at', 'acknowledged_at']);

            foreach ($rows as $row) {
                $key = (int) $row->pin.'|zkteco:'.$row->device_sn;
                $credential = $this->zktecoCredential((string) $row->command_template);
                if ($credential === null) {
                    continue;
                }
                $byEmployeeDevice[$key][$credential] ??= $this->commandState(
                    (string) $row->status,
                    $row->acknowledged_at?->toDateTimeString() ?? $row->sent_at?->toDateTimeString(),
                    null,
                );
            }
        }

        if ($hikvisionDeviceIds !== []) {
            $rows = HikvisionDeviceCommand::query()
                ->whereIn('device_id', array_values($hikvisionDeviceIds))
                ->whereIn('employee_no', array_map('strval', $employeeIds))
                ->orderByDesc('id')
                ->get(['device_id', 'employee_no', 'command_type', 'status', 'acked_at', 'error']);

            $attendanceByDeviceId = array_flip($hikvisionDeviceIds);

            foreach ($rows as $row) {
                $attendanceId = (int) ($attendanceByDeviceId[$row->device_id] ?? 0);
                if ($attendanceId <= 0) {
                    continue;
                }

                $key = (int) $row->employee_no.'|hikvision:'.$attendanceId;
                $credential = $this->hikvisionCredential((string) $row->command_type);
                if ($credential === null) {
                    continue;
                }
                $byEmployeeDevice[$key][$credential] ??= $this->commandState(
                    (string) $row->status,
                    $row->acked_at?->toDateTimeString(),
                    $row->error !== null && $row->error !== '' ? (string) $row->error : null,
                );
            }
        }

        return $byEmployeeDevice;
    }

    /**
     * @param  array{credential: string, status: string, at: ?string, error: ?string}  $state
     * @return array{credential: string, status: string, at: ?string, error: ?string}
     */
    private function commandState(string $rawStatus, ?string $at, ?string $error): array
    {
        $status = match ($rawStatus) {
            'acked', 'confirmed', 'success' => DeviceUserSyncStatus::ACKED,
            'sent', 'delivered' => DeviceUserSyncStatus::SENT,
            'pending', 'queued' => DeviceUserSyncStatus::PENDING,
            'failed', 'expired' => DeviceUserSyncStatus::FAILED,
            default => DeviceUserSyncStatus::PENDING,
        };

        return ['credential' => '', 'status' => $status, 'at' => $at, 'error' => $error];
    }

    private function zktecoCredential(string $template): ?string
    {
        foreach (self::ZKTECO_CREDENTIAL_MARKERS as $credential => $markers) {
            foreach ($markers as $marker) {
                if (str_contains($template, $marker)) {
                    return $credential;
                }
            }
        }

        return null;
    }

    private function hikvisionCredential(string $commandType): ?string
    {
        foreach (self::HIKVISION_CREDENTIAL_TYPES as $credential => $types) {
            if (in_array($commandType, $types, true)) {
                return $credential;
            }
        }

        return null;
    }

    /**
     * @param  array<string, list<array{credential: string, status: string, at: ?string, error: ?string}>>  $commands
     * @param  Collection<string, DeviceUserSyncState>  $states
     * @return array<string, mixed>
     */
    private function deviceRow(int $employeeId, AttendanceDevice $device, array $commands, Collection $states): array
    {
        $key = $employeeId.'|'.$device->device_type.':'.($device->device_type === 'zkteco'
            ? (string) ($device->device_sn ?: $device->device_identifier)
            : $device->id);

        $found = $commands[$key] ?? [];
        $state = $states->get($employeeId.'|'.$device->id);

        $credentials = [];
        $statuses = [];

        foreach (DeviceUserSyncStatus::CREDENTIALS as $credential => $label) {
            $entry = $found[$credential] ?? null;

            if ($entry === null) {
                // No command row: fall back to the optimistic state so a device
                // enrolled before command tracking still shows something.
                $legacyAt = $state?->{$credential.'_synced_at'};
                $status = $legacyAt !== null ? DeviceUserSyncStatus::ACKED : DeviceUserSyncStatus::NOT_SYNCED;
                $credentials[$credential] = [
                    'label' => $label,
                    'status' => $status,
                    'status_label' => DeviceUserSyncStatus::label($status),
                    'tone' => DeviceUserSyncStatus::tone($status),
                    'at' => $legacyAt?->toDateTimeString(),
                    'error' => null,
                    'source' => $legacyAt !== null ? 'state' : 'none',
                ];
            } else {
                $credentials[$credential] = [
                    'label' => $label,
                    'status' => $entry['status'],
                    'status_label' => DeviceUserSyncStatus::label($entry['status']),
                    'tone' => DeviceUserSyncStatus::tone($entry['status']),
                    'at' => $entry['at'],
                    'error' => $entry['error'],
                    'source' => 'command',
                ];
            }

            $statuses[] = $credentials[$credential]['status'];
        }

        $rollup = DeviceUserSyncStatus::rollUp($statuses);

        return [
            'device_id' => (int) $device->id,
            'device_name' => (string) ($device->device_name ?: $device->device_identifier ?: $device->device_sn),
            'vendor' => (string) $device->device_type,
            'model' => (string) ($device->model ?? ''),
            'sector_id' => (int) $device->sector_id,
            'credentials' => $credentials,
            'rollup' => $rollup,
            'rollup_label' => DeviceUserSyncStatus::label($rollup),
            'rollup_tone' => DeviceUserSyncStatus::tone($rollup),
            'last_error' => $state?->last_error,
        ];
    }

    /**
     * The biometric panel: what was captured, where, and what each same-model
     * peer has done with it.
     *
     * Deliberately reports only what is recorded. "The peer's stored template
     * matches the source" cannot be known — nothing records it — so per-peer
     * rows carry the delivery state and the roster presence, and the template
     * match is left unknown rather than assumed.
     *
     * @param  list<int>  $employeeIds
     * @param  Collection<int, AttendanceDevice>  $devices
     * @return array{rows: list<array<string, mixed>>, totals: array<string, int>, excluded: array<string, int>, limitations: list<string>}
     */
    public function biometricPanel(array $employeeIds, Collection $devices): array
    {
        $employeeIds = array_values(array_unique(array_filter(array_map('intval', $employeeIds))));
        if ($employeeIds === [] || $devices->isEmpty()) {
            return ['rows' => [], 'totals' => [], 'excluded' => [], 'limitations' => []];
        }

        // One query for every template in scope, one for every delivery state.
        $templates = DeviceUserTemplate::query()
            ->whereIn('employee_id', $employeeIds)
            ->whereIn('credential_type', ['face', 'fingerprint'])
            ->orderByDesc('captured_at')
            ->get(['employee_id', 'vendor', 'credential_type', 'finger_id', 'source_device_id', 'captured_at'])
            ->groupBy('employee_id');

        $states = DeviceUserSyncState::query()
            ->whereIn('employee_id', $employeeIds)
            ->get()
            ->keyBy(fn (DeviceUserSyncState $state) => $state->employee_id.'|'.$state->attendance_device_id);

        $names = $this->names($employeeIds);
        $deviceNames = $devices->mapWithKeys(fn (AttendanceDevice $d): array => [(int) $d->id => $d->deviceLabel()]);
        $rosterPresence = $this->rosterPresence($devices, $employeeIds);

        // The device's own rejection text, not just our state row. `last_error`
        // is generic; result_message is what the terminal actually said.
        $peerErrors = $this->latestPeerErrors($devices, $employeeIds);

        $propagation = app(\App\Services\Devices\BiometricTemplatePropagationService::class);

        $rows = [];
        $excludedAll = [];
        $faceTotal = 0;
        $fingerTotal = 0;

        foreach ($employeeIds as $employeeId) {
            $rowsForEmployee = $templates->get($employeeId, collect());
            $faces = $rowsForEmployee->where('credential_type', 'face');
            $fingers = $rowsForEmployee->where('credential_type', 'fingerprint');

            $faceTotal += $faces->count();
            $fingerTotal += $fingers->count();

            // Whichever credential was captured decides the vendor and source:
            // a fingerprint-only employee has no face row to read them from.
            $capturedVendor = (string) ($faces->first()?->vendor ?? $fingers->first()?->vendor ?? '');
            $sourceDeviceId = (int) ($faces->first()?->source_device_id
                ?? $fingers->first()?->source_device_id
                ?? 0);
            $sourceDeviceId = $sourceDeviceId > 0 ? $sourceDeviceId : null;

            $peers = [];
            $excluded = [];

            if ($capturedVendor !== '') {
                $eligible = $propagation->peerTargetsFor($capturedVendor, $sourceDeviceId);
                $excluded = $eligible['excluded'];
                foreach ($excluded as $reason => $count) {
                    $excludedAll[$reason] = ($excludedAll[$reason] ?? 0) + $count;
                }

                foreach ($eligible['targets'] as $target) {
                    $state = $states->get($employeeId.'|'.$target->id);
                    $holdsUser = $rosterPresence[(int) $target->id][$employeeId] ?? null;

                    $peers[] = [
                        'device_id' => (int) $target->id,
                        'device' => $deviceNames[$target->id] ?? 'Device #'.$target->id,
                        'state' => $this->peerState($state, $holdsUser),
                        // Prefer what the terminal reported over our own state text.
                        'error' => $peerErrors[(int) $target->id.'|'.$employeeId] ?? $state?->last_error,
                    ];
                }
            }

            $rows[] = [
                'employee_id' => $employeeId,
                'name' => $names[$employeeId] ?? 'Employee #'.$employeeId,
                'face_count' => $faces->count(),
                'finger_count' => $fingers->count(),
                'finger_ids' => $fingers->pluck('finger_id')->unique()->sort()->values()->all(),
                'captured_vendor' => $capturedVendor !== '' ? $capturedVendor : null,
                'captured_at' => $rowsForEmployee->max('captured_at')?->toDateTimeString(),
                // No source device but a captured vendor means the image came from
                // the operator's camera, not off a terminal. Saying so stops it
                // being mistaken for something harvested.
                'source_device' => $sourceDeviceId !== null
                    ? ($deviceNames[$sourceDeviceId] ?? 'Device #'.$sourceDeviceId)
                    : ($capturedVendor !== '' ? 'captured in app' : null),
                'peers' => $peers,
                'excluded' => $excluded,
                'note' => $this->biometricNote($capturedVendor, $faces->count(), $fingers->count()),
            ];
        }

        return [
            'rows' => $rows,
            'totals' => [
                'face' => $faceTotal,
                'fingerprint' => $fingerTotal,
                'employees' => count($rows),
                'peers' => $devices->count(),
            ],
            'excluded' => $excludedAll,
            'limitations' => [
                'Faces copy between same-model Hikvision terminals. ZKTeco and Hikvision never share biometrics.',
                'Fingerprint portability between units depends on the firmware and is not guaranteed.',
                'A URL-only harvest reply cannot be stored by this push-only app.',
                'What a peer stores is not confirmed: the badges show delivery state and roster presence only.',
            ],
        ];
    }

    /**
     * The latest device-reported rejection per (device, employee).
     *
     * `device_user_sync_states.last_error` is our own aggregation and can be
     * blank or generic, so a failed fingerprint push showed a bare badge with no
     * reason. The command row carries what the terminal actually answered.
     *
     * One query regardless of selection size.
     *
     * @param  Collection<int, AttendanceDevice>  $devices
     * @param  list<int>  $employeeIds
     * @return array<string, string>
     */
    private function latestPeerErrors(Collection $devices, array $employeeIds): array
    {
        $hikvisionIds = $devices->where('device_type', 'hikvision')
            ->map(fn (AttendanceDevice $d): string => (string) ($d->device_identifier ?: $d->device_sn ?: ''))
            ->filter()
            ->values()
            ->all();

        if ($hikvisionIds === [] || $employeeIds === []) {
            return [];
        }

        $rows = HikvisionDeviceCommand::query()
            ->whereIn('device_id', $hikvisionIds)
            ->whereIn('employee_no', array_map('strval', $employeeIds))
            ->whereIn('status', ['failed'])
            ->orderByDesc('id')
            ->get(['device_id', 'employee_no', 'result_message', 'error']);

        $attendanceByDeviceId = $devices->where('device_type', 'hikvision')
            ->mapWithKeys(fn (AttendanceDevice $d): array => [
                (string) ($d->device_identifier ?: $d->device_sn ?: '') => (int) $d->id,
            ])
            ->all();

        $errors = [];
        foreach ($rows as $row) {
            $attendanceId = $attendanceByDeviceId[(string) $row->device_id] ?? 0;
            $employeeId = (int) $row->employee_no;
            if ($attendanceId <= 0 || $employeeId <= 0) {
                continue;
            }

            $key = $attendanceId.'|'.$employeeId;
            if (isset($errors[$key])) {
                continue;
            }

            $message = trim((string) ($row->result_message ?: $row->error));
            if ($message !== '') {
                $errors[$key] = $message;
            }
        }

        return $errors;
    }

    /**
     * Per-device set of employee ids present in the roster, in one pass.
     *
     * @param  Collection<int, AttendanceDevice>  $devices
     * @param  list<int>  $employeeIds
     * @return array<int, array<int, true>>
     */
    private function rosterPresence(Collection $devices, array $employeeIds): array
    {
        $presence = [];

        foreach ($devices as $device) {
            foreach ($this->deviceRoster($device, []) as $row) {
                $id = (int) ($row['employee_id'] ?? 0);
                if ($id <= 0) {
                    $id = (int) ($row['pin'] ?? 0);
                }
                if ($id > 0) {
                    $presence[(int) $device->id][$id] = true;
                }
            }
        }

        return $presence;
    }

    private function peerState(?DeviceUserSyncState $state, ?bool $holdsUser): string
    {
        if ($state === null) {
            return $holdsUser === true ? 'present-no-push' : 'no-user';
        }

        return match (strtolower((string) $state->last_status)) {
            'failed' => 'failed',
            'queued', 'pending', 'sent' => 'queued',
            default => $holdsUser === true ? 'delivered' : 'queued',
        };
    }

    private function biometricNote(string $vendor, int $faces, int $fingers): ?string
    {
        if ($vendor === '') {
            return $faces + $fingers === 0 ? 'no-biometrics' : null;
        }

        // ZKTeco fingerprints only mean something on compatible firmware.
        if ($vendor === 'zkteco' && $fingers > 0) {
            return 'zkteco-fingerprint-firmware-dependent';
        }

        return null;
    }

    /**
     * Face / fingerprint inventory held for one employee, per vendor.
     *
     * @return array<string, mixed>
     */
    private function biometricInventory(int $employeeId): array
    {
        $templates = DeviceUserTemplate::query()
            ->where('employee_id', $employeeId)
            ->whereIn('credential_type', ['face', 'fingerprint'])
            ->orderByDesc('captured_at')
            ->get(['vendor', 'credential_type', 'finger_id', 'captured_at', 'source_device_id']);

        $faces = $templates->where('credential_type', 'face');
        $fingers = $templates->where('credential_type', 'fingerprint');

        return [
            'face_count' => $faces->count(),
            'face_vendors' => $faces->pluck('vendor')->unique()->values()->all(),
            'fingerprint_count' => $fingers->count(),
            'finger_ids' => $fingers->pluck('finger_id')->unique()->sort()->values()->all(),
            'fingerprint_vendors' => $fingers->pluck('vendor')->unique()->values()->all(),
            'captured_at' => $templates->max('captured_at')?->toDateTimeString(),
        ];
    }

    /**
     * @param  list<int>  $employeeIds
     * @return array<int, string>
     */
    private function names(array $employeeIds): array
    {
        return ErpEmployee::query()
            ->whereIn('erp_employee_id', $employeeIds)
            ->pluck('name', 'erp_employee_id')
            ->map(fn ($name) => (string) $name)
            ->all();
    }

    /**
     * Directory display names for the roster fallback: the same
     * `deviceDisplayName()` the employee list shows, so a fallback row reads
     * exactly like the left-hand list instead of a bare ERP name.
     *
     * @param  list<int>  $employeeIds
     * @return array<int, string>
     */
    private function displayNames(array $employeeIds): array
    {
        if ($employeeIds === []) {
            return [];
        }

        return ErpEmployee::query()
            ->whereIn('erp_employee_id', $employeeIds)
            ->get(['erp_employee_id', 'name', 'emp_id'])
            ->mapWithKeys(static fn (ErpEmployee $employee): array => [
                (int) $employee->erp_employee_id => $employee->deviceDisplayName(),
            ])
            ->all();
    }
}
