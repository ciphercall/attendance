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
use App\Services\Devices\Adapters\HikvisionUserSyncAdapter;
use App\Services\Devices\Adapters\ZktecoUserSyncAdapter;
use App\Services\Hikvision\HikvisionDeviceResolver;
use App\Services\ZKTeco\DeviceCommandQueue;
use App\Support\Devices\DeviceSafeName;
use Illuminate\Support\Facades\Log;

class DeviceUserSyncService
{
    /** @var array<string, true> */
    private array $fanOutCache = [];

    /** @var array<int, AttendanceDevice|null> */
    private array $deviceCache = [];

    /** @var array<int, bool> */
    private array $terminatedCache = [];

    public function __construct(
        private ZktecoUserSyncAdapter $zkteco,
        private HikvisionUserSyncAdapter $hikvision,
        private DeviceUserTemplateService $templates,
    ) {}

    /**
     * @param  list<int>  $deviceIds
     * @return array{queued: int, failed: int}
     */
    public function syncEmployee(int $employeeId, array $deviceIds): array
    {
        if (! config('devices.sync.enabled', true) || $employeeId <= 0) {
            return ['queued' => 0, 'failed' => 0];
        }

        $devices = AttendanceDevice::query()
            ->whereIn('id', array_map('intval', $deviceIds))
            ->where('status', 'approved')
            ->whereIn('device_type', ['zkteco', 'hikvision'])
            ->get();

        $queued = 0;
        $failed = 0;

        foreach ($devices as $device) {
            if ($this->syncEmployeeToDevice($employeeId, $device)) {
                $queued++;
            } else {
                $failed++;
            }
        }

        return ['queued' => $queued, 'failed' => $failed];
    }

    public function syncEmployeeToDevice(int $employeeId, AttendanceDevice $device): bool
    {
        if (! config('devices.sync.enabled', true) || $employeeId <= 0) {
            return false;
        }

        // A terminated employee must never be pushed back onto a terminal, even
        // when an id was captured before the status changed. An id this app does
        // not know (biometric propagation for a user the terminal already holds)
        // is not blocked here — bulk runs scope to approved rows separately.
        if ($this->employeeIsTerminated($employeeId)) {
            Log::info('device_sync.skip_inactive_employee', [
                'employee_id' => $employeeId,
                'device_id' => $device->id,
            ]);

            return false;
        }

        try {
            $name = $this->nameFor($employeeId);

            $queued = match ($device->device_type) {
                'zkteco' => $this->zkteco->push($device, $employeeId, $name),
                'hikvision' => $this->hikvision->push($device, $employeeId, $name),
                default => false,
            };

            // A false here is a real failure, not an unsupported device: the
            // adapters only return false when they cannot resolve the terminal
            // to its registry row, so nothing was queued. Recording it as
            // "unsupported" hid exactly that: it was invisible in the run, it
            // never appeared under "Retry failed", and the roster stayed at 0.
            $this->markSyncState(
                $employeeId,
                $device,
                $queued ? 'queued' : 'failed',
                $queued ? null : 'The device could not be resolved to its registry row, so no command was queued.'
            );

            return $queued;
        } catch (\Throwable $e) {
            $this->markSyncState($employeeId, $device, 'failed', $e->getMessage());
            Log::warning('device_sync.push_failed', [
                'employee_id' => $employeeId,
                'device_id' => $device->id,
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }

    /**
     * Fan out to every approved device in the source sector; adapters filter
     * biometrics to their own vendor. The source device is excluded.
     */
    public function fanOutFromDevice(int $employeeId, string $vendor, int $sourceAttendanceDeviceId): int
    {
        if (! config('devices.sync.enabled', true) || ! config('devices.sync.fanout_enabled', true)) {
            return 0;
        }

        $cacheKey = $employeeId.'|'.$vendor.'|'.$sourceAttendanceDeviceId;
        if (isset($this->fanOutCache[$cacheKey])) {
            return 0;
        }
        $this->fanOutCache[$cacheKey] = true;

        $source = AttendanceDevice::query()->find($sourceAttendanceDeviceId);
        if ($source === null || (int) $source->sector_id <= 0) {
            return 0;
        }

        // Portable credentials (PIN/card/password) go to every approved device
        // in the sector; each adapter still filters biometrics to its own vendor.
        $targets = AttendanceDevice::query()
            ->whereIn('device_type', ['zkteco', 'hikvision'])
            ->where('status', 'approved')
            ->where('sector_id', $source->sector_id)
            ->whereKeyNot($source->id)
            ->orderBy('id')
            ->limit(max(1, (int) config('devices.sync.max_targets', 50)))
            ->get();

        $queued = 0;
        foreach ($targets as $target) {
            if ($this->syncEmployeeToDevice($employeeId, $target)) {
                $queued++;
            }
        }

        return $queued;
    }

    /**
     * Capture templates from a ZKTeco device import and fan them out to the
     * other ZKTeco terminals. Hikvision never receives these templates.
     */
    public function recordZktecoImport(ZktecoDeviceUser $user): void
    {
        if (! config('devices.sync.enabled', true)) {
            return;
        }

        $employeeId = (int) ($user->employee_id ?: $user->pin);
        if ($employeeId <= 0) {
            return;
        }

        $deviceSn = (string) $user->device_sn;
        if (! array_key_exists($deviceSn, $this->deviceCache)) {
            $this->deviceCache[$deviceSn] = AttendanceDevice::query()
                ->where('device_type', 'zkteco')
                ->where(function ($query) use ($deviceSn): void {
                    $query->where('device_sn', $deviceSn)
                        ->orWhere('device_identifier', $deviceSn);
                })
                ->first();
        }

        $device = $this->deviceCache[$deviceSn];
        $sourceId = (int) ($device?->id ?? 0);
        $changed = false;

        foreach ([
            ['card', $user->card_no, 'digits'],
            ['password', $user->device_password, 'plain'],
            ['face', $user->face_template, 'zkteco-template'],
            ['fingerprint', $user->fingerprint_template, 'zkteco-template'],
        ] as [$type, $value, $format]) {
            if (! is_string($value) || trim($value) === '') {
                continue;
            }

            $template = $this->templates->store($employeeId, 'zkteco', $type, $value, $format, 0, $sourceId ?: null);
            if ($template !== null && ($template->wasRecentlyCreated || $template->wasChanged('template_hash'))) {
                $changed = true;
            }
        }

        if ($changed && $sourceId > 0) {
            $this->fanOutFromDevice($employeeId, 'zkteco', $sourceId);
        }
    }

    /**
     * Bulk sync: every selected employee against every selected device.
     * Chunked so one very large selection does not hold a single transaction.
     *
     * @param  list<int>  $employeeIds
     * @param  list<int>  $deviceIds
     * @param  callable(int $employeeId, AttendanceDevice $device, bool $queued): void|null  $onPair
     * @return array{queued: int, failed: int, skipped: int, employees: int, devices: int, unreachable_devices: list<string>}
     */
    public function syncEmployees(array $employeeIds, array $deviceIds, ?callable $onPair = null, array $options = []): array
    {
        $employeeIds = array_values(array_unique(array_filter(array_map('intval', $employeeIds))));
        $deviceIds = array_values(array_unique(array_filter(array_map('intval', $deviceIds))));

        // Only active employees are allowed on a terminal; a stale selection or
        // a queued job can still carry an id that was terminated meanwhile.
        $employeeIds = $this->activeEmployeeIds($employeeIds);

        if (! config('devices.sync.enabled', true) || $employeeIds === [] || $deviceIds === []) {
            return [
                'queued' => 0,
                'failed' => 0,
                'skipped' => 0,
                'employees' => 0,
                'devices' => 0,
                'unreachable_devices' => [],
            ];
        }

        $devices = AttendanceDevice::query()
            ->whereIn('id', $deviceIds)
            ->where('status', 'approved')
            ->whereIn('device_type', ['zkteco', 'hikvision'])
            ->orderBy('id')
            ->get();

        // Resolve each Hikvision terminal once, up front. The resolver also heals
        // a stale registry pointer, and a terminal it still cannot resolve would
        // otherwise fail one pair per employee: 938 rows all saying "unresolved".
        $resolver = app(HikvisionDeviceResolver::class);
        $unreachable = [];
        $reachable = [];
        foreach ($devices as $device) {
            if ($device->device_type === 'hikvision' && $resolver->forAttendanceDevice($device) === null) {
                $unreachable[] = $device->deviceLabel();
                continue;
            }

            $reachable[] = $device;
        }
        $devices = collect($reachable);

        // A bulk run only queues what is missing. Users a terminal already holds
        // are left alone unless the caller explicitly forces a re-push, which is
        // what "Sync ALL employees → ALL devices" means.
        $force = (bool) ($options['force'] ?? false);
        $allowedByDevice = [];
        foreach ($devices as $device) {
            $allowedByDevice[$device->id] = $force
                ? null
                : $this->employeesToQueueForDevice($device, $employeeIds);
        }

        $queued = 0;
        $failed = 0;
        $skipped = count($employeeIds) * count($unreachable);

        foreach (array_chunk($employeeIds, 50) as $chunk) {
            foreach ($chunk as $employeeId) {
                foreach ($devices as $device) {
                    $missing = $allowedByDevice[$device->id] ?? null;
                    if ($missing !== null && ! isset($missing[$employeeId])) {
                        // Already on the terminal: counted, so the run can say
                        // "already in sync" instead of looking like it did nothing.
                        $skipped++;
                        continue;
                    }

                    $ok = $this->syncEmployeeToDevice($employeeId, $device);
                    $ok ? $queued++ : $failed++;

                    if ($onPair !== null) {
                        $onPair($employeeId, $device, $ok);
                    }
                }
            }
        }

        return [
            'queued' => $queued,
            'failed' => $failed,
            'skipped' => $skipped,
            'employees' => count($employeeIds),
            'devices' => $devices->count(),
            'unreachable_devices' => $unreachable,
        ];
    }

    /**
     * Employees this terminal does not already hold. Both vendors report a
     * roster, so an incremental run only queues what is missing on either —
     * plus anyone whose stored device name no longer matches the ERP display
     * name, so a rename propagates without forcing a full re-push — plus
     * anyone the terminal holds but was never delivered the face template we
     * now hold (see faceOwingEmployees()).
     *
     * @param  list<int>  $employeeIds
     * @return array<int, true>|null  null = queue every id
     */
    private function employeesToQueueForDevice(AttendanceDevice $device, array $employeeIds): ?array
    {
        $pins = array_map(static fn (int $id): string => (string) $id, $employeeIds);

        // Would-be name per employee, used to detect a stale name on the roster.
        // It must be the name the terminal is able to store, not the rich ERP
        // display name: firmware truncates the latter, so comparing against it
        // would re-queue the same rename on every single sync.
        $normalize = $device->device_type === 'hikvision'
            ? static fn (string $name): string => DeviceSafeName::forHikvision($name)
            : static fn (string $name): string => DeviceSafeName::forZkteco($name);

        $displayNames = ErpEmployee::query()
            ->whereIn('erp_employee_id', $employeeIds)
            ->get()
            ->mapWithKeys(static fn (ErpEmployee $employee): array => [
                (int) $employee->erp_employee_id => $normalize($employee->deviceDisplayName()),
            ])
            ->all();

        $hikvision = null;
        $sn = '';

        if ($device->device_type === 'hikvision') {
            $hikvision = app(HikvisionDeviceResolver::class)->forAttendanceDevice($device);
            if ($hikvision === null) {
                return null;
            }

            $present = HikvisionDeviceUser::query()
                ->where('device_id', $hikvision->device_id)
                ->where('status', 'active')
                ->whereIn('employee_no', $pins)
                ->get(['employee_no', 'name'])
                ->mapWithKeys(static function (HikvisionDeviceUser $user): array {
                    return [(int) $user->employee_no => (string) ($user->name ?? '')];
                })
                ->all();
        } elseif ($device->device_type === 'zkteco') {
            $sn = trim((string) ($device->device_sn ?: $device->device_identifier));
            if ($sn === '') {
                return null;
            }

            $present = ZktecoDeviceUser::query()
                ->where('device_sn', $sn)
                ->whereIn('pin', $pins)
                ->get(['pin', 'name', 'status'])
                ->filter(static fn (ZktecoDeviceUser $user): bool => strtolower((string) ($user->status ?? '')) !== 'deleted')
                ->mapWithKeys(static function (ZktecoDeviceUser $user): array {
                    return [(int) $user->pin => (string) ($user->name ?? '')];
                })
                ->all();
        } else {
            return null;
        }

        $missing = [];
        $renamed = [];
        foreach ($employeeIds as $employeeId) {
            if (! array_key_exists($employeeId, $present)) {
                $missing[$employeeId] = true;

                continue;
            }

            // Held, but under the old name: a rename must still reach the
            // terminal, otherwise an incremental sync leaves it stale forever.
            $expected = $displayNames[$employeeId] ?? null;
            if ($expected !== null && trim($present[$employeeId]) !== trim($expected)) {
                $missing[$employeeId] = true;
                $renamed[$employeeId] = true;
            }
        }

        // Roster presence is not credential presence: a user pushed PIN-only
        // before their face was enrolled (or whose face write later expired)
        // would never be re-sent the face by an incremental run. Anyone held
        // but owed the current face template joins the queue as well.
        $faceOwing = $this->faceOwingEmployees($device, $hikvision?->device_id, $sn, $present, $employeeIds);
        foreach (array_keys($faceOwing) as $employeeId) {
            $missing[$employeeId] = true;
        }

        if ($renamed === []) {
            return $missing;
        }

        // Last resort against a terminal that accepts a rename but keeps
        // reporting the old name: stop re-queueing once this exact name has
        // been asked for the configured number of times.
        //
        // The guard is scoped to the name being pushed, never to the number of
        // name writes the pin has ever received. Counting all of them disabled
        // every rename on a terminal with history, because months of earlier
        // writes already exceeded the cap.
        $expectedNames = [];
        foreach (array_keys($renamed) as $employeeId) {
            if (isset($displayNames[$employeeId])) {
                $expectedNames[$employeeId] = (string) $displayNames[$employeeId];
            }
        }

        $attempts = $this->renameAttemptsForName($device, $expectedNames);
        $maxAttempts = (int) config('zkteco.rename_requeue_max_attempts', 3);

        foreach (array_keys($renamed) as $employeeId) {
            if (($attempts[$employeeId] ?? 0) < $maxAttempts) {
                continue;
            }

            // Face first: the cap exists to stop a futile rename loop, not to
            // refuse a credential the terminal is actually missing. An
            // employee owed their face stays queued — the adapter re-sends
            // the name along with it, so the rename rides along.
            if (isset($faceOwing[$employeeId])) {
                continue;
            }

            unset($missing[$employeeId]);

            Log::warning('Device rename skipped: this name has already been pushed repeatedly', [
                'device' => $device->deviceLabel(),
                'employee_id' => $employeeId,
                'expected_name' => $expectedNames[$employeeId] ?? null,
                'terminal_reports' => $present[$employeeId] ?? null,
                'attempts' => $attempts[$employeeId],
                'max_attempts' => $maxAttempts,
            ]);
        }

        return $missing;
    }

    /**
     * Employees this terminal holds but has not been delivered the face
     * template we hold for them. Roster presence says nothing about the face:
     * a user pushed PIN-only before enrolment, or whose face write failed or
     * expired (ZKTeco settles expiry as 'failed', Hikvision as 'failed' too —
     * neither vendor has an 'expired' status), is owed a re-send.
     *
     * "Delivered" per vendor, from the signals that actually exist:
     *
     * Hikvision: the most recent face_setup/face_modify command for this
     * device+employee is 'acked' AND its acked_at is not before the current
     * template's captured_at. No template hash is stored per command
     * (command_data is an opaque base64 multipart body), so the timestamps
     * are the proof: an ack recorded before the current template existed
     * delivered an older photo and does not count.
     *
     * ZKTeco: either the mirrored face_template on the device-user row
     * hashes to the current template (queueUserRegistration mirrors the raw
     * payload at queue time; buildFaceCommand sanitizes tabs/newlines only
     * when the command is built — so the same normalization is applied
     * before hashing the mirror), or the most recent 'DATA UPDATE biophoto'
     * command is acked with acknowledged_at not before captured_at. The
     * mirror survives even when the terminal silently ignored the write, so
     * the command ack is the stronger proof of what the terminal actually
     * stored; the mirror additionally covers templates the terminal itself
     * reported back (harvested biophoto rows are mirrored onto the user row
     * by the import service).
     *
     * An employee with no vendor face template at all is never owed here —
     * behaviour for them is unchanged. A template whose captured_at is null
     * cannot be ordered against an ack: a missing ack still owes one resend,
     * but an ack that exists is accepted as covering it, otherwise such a
     * legacy row would be requeued on every incremental run forever.
     *
     * Batched: one templates query for the whole set and one command query
     * per vendor path.
     *
     * @param  array<int, string>  $present  held employee ids => stored name
     * @param  list<int>  $employeeIds
     * @return array<int, true>  employee ids owed their face template
     */
    private function faceOwingEmployees(AttendanceDevice $device, ?string $hikvisionDeviceId, string $sn, array $present, array $employeeIds): array
    {
        $heldIds = array_values(array_intersect($employeeIds, array_keys($present)));
        if ($heldIds === []) {
            return [];
        }

        $vendor = (string) $device->device_type;

        // A present employee with a non-empty vendor face template — the
        // exact template the adapter would send. Employees without one are
        // never in the map and keep today's behaviour.
        $templates = DeviceUserTemplate::query()
            ->whereIn('employee_id', $heldIds)
            ->where('vendor', $vendor)
            ->where('credential_type', 'face')
            ->where('finger_id', 0)
            ->get(['employee_id', 'template', 'template_hash', 'captured_at'])
            ->filter(static fn (DeviceUserTemplate $template): bool => is_string($template->template) && trim($template->template) !== '')
            ->mapWithKeys(static fn (DeviceUserTemplate $template): array => [(int) $template->employee_id => $template])
            ->all();

        if ($templates === []) {
            return [];
        }

        // Rows captured before template_hash existed (or written without it):
        // derive it once, exactly as DeviceUserTemplateService::store does.
        foreach ($templates as $template) {
            if (trim((string) $template->template_hash) === '') {
                $template->template_hash = hash('sha256', (string) $template->template);
            }
        }

        $owing = [];

        if ($vendor === 'hikvision' && $hikvisionDeviceId !== null && $hikvisionDeviceId !== '') {
            $latestFace = [];

            HikvisionDeviceCommand::query()
                ->where('device_id', $hikvisionDeviceId)
                ->whereIn('command_type', ['face_setup', 'face_modify'])
                ->whereIn('employee_no', array_map('strval', array_keys($templates)))
                ->orderByDesc('id')
                ->get(['id', 'employee_no', 'status', 'acked_at'])
                ->each(static function (HikvisionDeviceCommand $command) use (&$latestFace): void {
                    $employeeId = (int) $command->employee_no;
                    // Ordered newest first: the first row seen per employee is
                    // their most recent face command.
                    if (! isset($latestFace[$employeeId])) {
                        $latestFace[$employeeId] = $command;
                    }
                });

            foreach ($templates as $employeeId => $template) {
                $latest = $latestFace[$employeeId] ?? null;

                if ($latest === null || (string) $latest->status !== 'acked' || ! $this->ackCoversTemplate($latest->acked_at, $template->captured_at)) {
                    $owing[$employeeId] = true;

                    continue;
                }
                // Delivered: latest face command acked after capture.
            }
        } elseif ($vendor === 'zkteco' && $sn !== '') {
            // Queue-time mirror on the device-user row: how the mirror is
            // maintained is queueUserRegistration, which stores the template
            // after its tab/newline sanitization. Hash the stored value the
            // same way and compare against the stored template_hash.
            $mirrored = ZktecoDeviceUser::query()
                ->where('device_sn', $sn)
                ->whereIn('pin', array_keys($templates))
                ->get(['pin', 'face_template'])
                ->mapWithKeys(static fn (ZktecoDeviceUser $user): array => [(int) $user->pin => (string) ($user->face_template ?? '')])
                ->all();

            $latestFace = [];

            ZktecoDeviceCommand::query()
                ->where('device_sn', $sn)
                ->where('command_template', 'like', '%DATA UPDATE biophoto%')
                ->whereIn('pin', array_keys($templates))
                ->orderByDesc('id')
                ->get(['id', 'pin', 'status', 'acknowledged_at'])
                ->each(static function (ZktecoDeviceCommand $command) use (&$latestFace): void {
                    $employeeId = (int) $command->pin;
                    if (! isset($latestFace[$employeeId])) {
                        $latestFace[$employeeId] = $command;
                    }
                });

            foreach ($templates as $employeeId => $template) {
                $expectedHash = (string) $template->template_hash;

                $mirrorMatches = isset($mirrored[$employeeId])
                    && $mirrored[$employeeId] !== ''
                    && hash_equals($expectedHash, hash('sha256', $this->sanitizeFaceTemplate($mirrored[$employeeId])));

                $latest = $latestFace[$employeeId] ?? null;
                $commandDelivered = $latest !== null
                    && (string) $latest->status === 'acked'
                    && $this->ackCoversTemplate($latest->acknowledged_at, $template->captured_at);

                if ($mirrorMatches || $commandDelivered) {
                    continue;
                }

                $owing[$employeeId] = true;
            }
        } else {
            // No recognizable command channel for this device (unresolved
            // registry row, missing serial): holding a face template we
            // cannot prove delivered counts as owed.
            foreach (array_keys($templates) as $employeeId) {
                $owing[$employeeId] = true;
            }
        }

        return $owing;
    }

    /**
     * An ack proves delivery of the CURRENT template only when it was
     * recorded at or after the template was captured. Two null cases differ:
     * no ack at all never covers (the face is owed); an ack exists but the
     * template has no capture time to order against — legacy rows only,
     * store() always stamps captured_at — so the ack is accepted as covering,
     * otherwise the employee would be requeued on every run forever.
     *
     * @param  mixed  $ackedAt  CarbonImmutable|\DateTimeInterface|null
     * @param  mixed  $capturedAt  CarbonImmutable|\DateTimeInterface|null
     */
    private function ackCoversTemplate($ackedAt, $capturedAt): bool
    {
        if ($ackedAt === null) {
            return false;
        }

        if ($capturedAt === null) {
            return true;
        }

        return $ackedAt >= $capturedAt;
    }

    /**
     * The same normalization DeviceCommandQueue applies to a face template
     * before it goes on the wire (buildFaceCommand), so a mirror stored at
     * queue time hashes to the template it was written from.
     */
    private function sanitizeFaceTemplate(string $value): string
    {
        return trim(str_replace(["\t", "\r", "\n"], ' ', $value));
    }

    /**
     * How many times this device has already been asked to use each expected
     * name, counted on the primary command channel only so the paired fallback
     * channel does not double the figure.
     *
     * Scoped by the name in the command template: a write carrying an older
     * name is history, not an attempt at this rename. Counting every name write
     * for a pin (the previous behaviour) meant a terminal with a long command
     * history could never be renamed again.
     *
     * @param  array<int, string>  $expectedNames  employee id => normalised name
     * @return array<int, int>
     */
    private function renameAttemptsForName(AttendanceDevice $device, array $expectedNames): array
    {
        if ($device->device_type !== 'zkteco' || $expectedNames === []) {
            return [];
        }

        $sn = trim((string) ($device->device_sn ?: $device->device_identifier));
        if ($sn === '') {
            return [];
        }

        $attempts = array_fill_keys(array_map('intval', array_keys($expectedNames)), 0);

        $templates = ZktecoDeviceCommand::query()
            ->where('device_sn', $sn)
            ->where('channel', 'getrequest')
            ->whereIn('pin', array_keys($expectedNames))
            ->where('command_template', 'like', 'C:{CMDID}:DATA UPDATE user%')
            ->get(['pin', 'command_template']);

        foreach ($templates as $command) {
            $pin = (int) $command->pin;
            $expected = $expectedNames[$pin] ?? null;

            if ($expected === null) {
                continue;
            }

            // Exact match rather than a LIKE on the name: a name containing
            // "%" or "_" would otherwise match unrelated rows and wrongly trip
            // the cap. The trailing tab keeps "Name=A" from matching "Name=AB".
            if (str_contains((string) $command->command_template, 'Name='.$expected."\t")) {
                $attempts[$pin]++;
            }
        }

        return $attempts;
    }

    /**
     * Re-push names that are still stored in a legacy format.
     *
     * A row written before the `Name (233)` format carries something like
     * `Abu Hanif (#94 · emp-193)`. The incremental sync skips it once the
     * rename attempt cap is reached, so it would stay in the old shape
     * indefinitely. This is the operator's deliberate second decision: it
     * pushes the current name and deliberately ignores the cap, because the cap
     * exists to stop an automatic loop, not to refuse a human.
     *
     * @param  list<int>  $deviceIds
     * @return array{queued: int, skipped: int}
     */
    public function requeueLegacyNames(array $deviceIds, bool $dryRun = false): array
    {
        $devices = AttendanceDevice::query()
            ->whereIn('id', array_map('intval', $deviceIds))
            ->where('status', 'approved')
            ->where('device_type', 'zkteco')
            ->orderBy('id')
            ->get();

        $queued = 0;
        $skipped = 0;

        foreach ($devices as $device) {
            $sn = trim((string) ($device->device_sn ?: $device->device_identifier));
            if ($sn === '') {
                continue;
            }

            $legacy = ZktecoDeviceUser::query()
                ->where('device_sn', $sn)
                ->where('status', '!=', 'deleted')
                ->get(['pin', 'employee_id', 'name']);

            foreach ($legacy as $user) {
                if (! DeviceSafeName::isLegacyFormat((string) $user->name)) {
                    $skipped++;
                    continue;
                }

                $employeeId = (int) ($user->employee_id ?: $user->pin);
                $employee = ErpEmployee::query()->find($employeeId);

                if ($employee === null) {
                    // An orphan: no ERP name to converge to, so leave it for the
                    // orphan review rather than inventing a name.
                    $skipped++;
                    continue;
                }

                if ($dryRun) {
                    $queued++;
                    continue;
                }

                $ok = $this->zkteco->push($device, $employeeId, DeviceSafeName::forZkteco($employee->deviceDisplayName()));
                $ok ? $queued++ : $skipped++;

                if ($ok) {
                    Log::info('device_sync.legacy_name_requeued', [
                        'device' => $device->deviceLabel(),
                        'employee_id' => $employeeId,
                        'previous' => (string) $user->name,
                        'restart' => true,
                    ]);
                }
            }
        }

        return ['queued' => $queued, 'skipped' => $skipped];
    }

    /**
     *
     * @param  list<int>  $employeeIds
     * @param  callable(int $employeeId, AttendanceDevice $device, bool $queued): void|null  $onPair
     * @return array{queued: int, failed: int, employees: int, devices: int}
     */
    public function syncAll(?callable $onPair = null, array $employeeIds = []): array
    {
        $deviceIds = AttendanceDevice::query()
            ->where('status', 'approved')
            ->whereIn('device_type', ['zkteco', 'hikvision'])
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->all();

        if ($employeeIds === []) {
            $employeeIds = ErpEmployee::query()
                ->active()
                ->orderBy('erp_employee_id')
                ->pluck('erp_employee_id')
                ->map(fn ($id): int => (int) $id)
                ->all();
        }

        return $this->syncEmployees($employeeIds, $deviceIds, $onPair);
    }

    /**
     * Ask each given device to report its user list and biometric templates.
     * The result lands asynchronously through the normal ingestion path.
     *
     * @param  list<int>  $deviceIds
     * @return array{queried: int, failed: int}
     */
    public function harvestBiometrics(array $deviceIds, ?int $employeeId = null): array
    {
        $devices = AttendanceDevice::query()
            ->whereIn('id', array_map('intval', $deviceIds))
            ->where('status', 'approved')
            ->whereIn('device_type', ['zkteco', 'hikvision'])
            ->get();

        $queried = 0;
        $failed = 0;

        foreach ($devices as $device) {
            try {
                $adapter = match ($device->device_type) {
                    'zkteco' => $this->zkteco,
                    'hikvision' => $this->hikvision,
                    default => null,
                };

                if ($adapter !== null && $adapter->requestBiometrics($device, $employeeId)) {
                    $queried++;
                } else {
                    $failed++;
                }
            } catch (\Throwable $e) {
                $failed++;
                Log::warning('device_sync.biometric_query_failed', [
                    'device_id' => $device->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return ['queried' => $queried, 'failed' => $failed];
    }

    /**
     * Ask each given device to report its user list (no biometrics).
     *
     * @param  list<int>  $deviceIds
     * @return array{queried: int, failed: int}
     */
    public function verifyOnDevices(array $deviceIds): array
    {
        $devices = AttendanceDevice::query()
            ->whereIn('id', array_map('intval', $deviceIds))
            ->where('status', 'approved')
            ->whereIn('device_type', ['zkteco', 'hikvision'])
            ->get();

        $queried = 0;
        $failed = 0;

        foreach ($devices as $device) {
            try {
                $adapter = match ($device->device_type) {
                    'zkteco' => $this->zkteco,
                    'hikvision' => $this->hikvision,
                    default => null,
                };

                if ($adapter !== null && $adapter->query($device)) {
                    $queried++;
                } else {
                    $failed++;
                }
            } catch (\Throwable $e) {
                $failed++;
                Log::warning('device_sync.verify_query_failed', [
                    'device_id' => $device->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return ['queried' => $queried, 'failed' => $failed];
    }

    /**
     * Force a full roster re-read from the terminal.
     *
     * Rebuild differs from a plain verify in two ways: it supersedes an active
     * user query (a recent one would otherwise suppress the request), and it
     * queues nothing destructive. The 1200-vs-617 gap was people who exist on
     * the device but not in our mirror — reading the terminal is how that
     * becomes visible; deleting from the terminal is never part of this path.
     *
     * @return array{queued: int, failed: int}
     */
    public function rebuildRoster(array $deviceIds): array
    {
        $devices = AttendanceDevice::query()
            ->whereIn('id', array_map('intval', $deviceIds))
            ->where('status', 'approved')
            ->whereIn('device_type', ['zkteco', 'hikvision'])
            ->get();

        $queued = 0;
        $failed = 0;

        foreach ($devices as $device) {
            try {
                $ok = $device->device_type === 'zkteco'
                    ? app(DeviceCommandQueue::class)->forceQueueUsersQuery((string) ($device->device_sn ?: $device->device_identifier))
                    : $this->hikvision->queryForced($device);

                $ok ? $queued++ : $failed++;
            } catch (\Throwable $e) {
                $failed++;
                Log::warning('device_sync.roster_rebuild_failed', [
                    'device_id' => $device->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return ['queued' => $queued, 'failed' => $failed];
    }

    /**
     * Capability matrix used by the sync screen and the docs.
     *
     * @return array<int, array{credential: string, cross_vendor: bool, same_vendor: bool, note: string}>
     */
    public function capabilities(): array
    {
        return [
            ['credential' => 'pin', 'cross_vendor' => true, 'same_vendor' => true, 'note' => 'ERP employee id is used as the device PIN/employeeNo.'],
            ['credential' => 'card', 'cross_vendor' => true, 'same_vendor' => true, 'note' => 'Card numbers are passed through; verify Wiegand/Mifare compatibility.'],
            ['credential' => 'password', 'cross_vendor' => true, 'same_vendor' => true, 'note' => 'Only synced when a keypad password exists.'],
            ['credential' => 'face', 'cross_vendor' => false, 'same_vendor' => true, 'note' => 'Vendor-specific encodings; Hikvision uses a JPEG.'],
            ['credential' => 'fingerprint', 'cross_vendor' => false, 'same_vendor' => true, 'note' => 'Proprietary templates; physical re-enrollment per vendor.'],
            ['credential' => 'access_levels', 'cross_vendor' => false, 'same_vendor' => false, 'note' => 'No zone/access-level model exists in either integration.'],
        ];
    }

    public function nameFor(int $employeeId): string
    {
        $employee = ErpEmployee::query()->find($employeeId);

        return $employee?->deviceDisplayName() ?? 'Employee ('.$employeeId.')';
    }

    /**
     * @param  list<int>  $employeeIds
     * @return list<int>
     */
    private function activeEmployeeIds(array $employeeIds): array
    {
        $employeeIds = array_values(array_unique(array_filter($employeeIds)));
        if ($employeeIds === []) {
            return [];
        }

        return ErpEmployee::query()
            ->active()
            ->whereIn('erp_employee_id', $employeeIds)
            ->pluck('erp_employee_id')
            ->map(static fn ($id): int => (int) $id)
            ->all();
    }

    private function employeeIsTerminated(int $employeeId): bool
    {
        if (array_key_exists($employeeId, $this->terminatedCache)) {
            return $this->terminatedCache[$employeeId];
        }

        return $this->terminatedCache[$employeeId] = ErpEmployee::query()
            ->whereKey($employeeId)
            ->where('employment_status', ErpEmployee::STATUS_TERMINATED)
            ->exists();
    }

    private function markSyncState(int $employeeId, AttendanceDevice $device, string $status, ?string $error): void
    {
        $state = DeviceUserSyncState::query()->firstOrNew([
            'employee_id' => $employeeId,
            'attendance_device_id' => $device->id,
        ]);

        $state->vendor = (string) $device->device_type;

        if ($status === 'queued') {
            $now = now();
            $state->pin_synced_at = $now;

            if ($this->templates->latestAnyVendor($employeeId, 'card', [(string) $device->device_type, 'zkteco', 'hikvision']) !== null) {
                $state->card_synced_at = $now;
            }

            if ($this->templates->latestAnyVendor($employeeId, 'password', [(string) $device->device_type, 'zkteco', 'hikvision']) !== null) {
                $state->password_synced_at = $now;
            }

            if ($this->templates->latest($employeeId, (string) $device->device_type, 'face') !== null) {
                $state->face_synced_at = $now;
            }

            if ($this->templates->fingerprints($employeeId, (string) $device->device_type) !== []) {
                $state->fingerprint_synced_at = $now;
            }

            $state->last_synced_at = $now;
        }

        $state->last_status = $status;
        $state->last_error = $error;
        $state->save();
    }
}
