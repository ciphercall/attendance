<?php

namespace App\Services\Devices;

use App\Models\AttendanceDevice;
use App\Models\HikvisionDevice;
use App\Services\Hikvision\HikvisionDeviceResolver;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

/**
 * Pushes harvested biometric templates to the other devices that can actually
 * use them.
 *
 * The hard limit is the encoding: a ZKTeco fingerprint template or face photo
 * cannot be converted into a Hikvision one, so propagation is scoped to the
 * same vendor. Within a vendor the template is only valid on the same device
 * model — a template enrolled on one terminal family often fails to load on
 * another — so the model narrows the target set whenever both sides know it.
 */
class BiometricTemplatePropagationService
{
    public function __construct(private DeviceUserSyncService $sync) {}

    /**
     * Public form of the same-model rule.
     *
     * The face-capture screen targets devices directly instead of propagating
     * from a source device, so it must apply the identical rule. Two copies of
     * "same model" is how the panel and the pusher drifted apart before.
     */
    public function modelOfDevice(AttendanceDevice $device): ?string
    {
        return $this->modelOf($device);
    }

    /**
     * The same-model, same-sector peer terminals a template may be sent to, and
     * why the others were left out.
     *
     * Public because the biometric panel must apply exactly this rule. Two
     * copies of it is how "Hikvision never propagates" survived: the panel and
     * the pusher disagreed about what "similar" meant.
     *
     * @return array{targets: Collection<int, AttendanceDevice>, excluded: array<string, int>, source_model: string|null}
     */
    public function peerTargetsFor(string $vendor, ?int $sourceDeviceId = null): array
    {
        $vendor = $vendor === 'hikvision' ? 'hikvision' : 'zkteco';

        $source = $sourceDeviceId !== null ? AttendanceDevice::query()->find($sourceDeviceId) : null;
        // Stored models vary in case/whitespace by origin (registry catalogue
        // vs device-reported), so the same-model filter below must compare
        // normalized values, not the raw strings.
        $sourceModel = $source !== null ? $this->modelOf($source) : null;
        $sourceModel = $sourceModel !== null ? trim($sourceModel) : null;
        if ($sourceModel === '') {
            $sourceModel = null;
        }

        $query = AttendanceDevice::query()
            ->where('device_type', $vendor)
            ->where('status', 'approved');

        if ($source !== null) {
            $query->whereKeyNot($source->id);

            if ((int) $source->sector_id > 0) {
                $query->where(function ($builder) use ($source): void {
                    $builder->where('sector_id', $source->sector_id)->orWhereNull('sector_id');
                });
            }
        }

        if ($sourceModel !== null) {
            // Same-model only. A device that never reported a model is left out
            // rather than guessed at, because a failed template load is silent.
            // TRIM/LOWER exist in both PostgreSQL (prod) and SQLite (tests).
            $normalizedSourceModel = mb_strtolower(trim($sourceModel));
            $query->where(function ($builder) use ($normalizedSourceModel, $sourceModel): void {
                $builder->whereRaw('LOWER(TRIM(model)) = ?', [$normalizedSourceModel])
                    ->orWhereIn('id', $this->hikvisionIdsWithModel($sourceModel));
            });
        }

        return [
            'targets' => $query->orderBy('id')
                ->limit(max(1, (int) config('devices.sync.max_targets', 50)))
                ->get(),
            'excluded' => $this->exclusionsFor($vendor, $sourceDeviceId, $sourceModel),
            'source_model' => $sourceModel,
        ];
    }

    /**
     * Why approved devices of this vendor were not eligible, by reason.
     *
     * @return array<string, int>
     */
    private function exclusionsFor(string $vendor, ?int $sourceDeviceId, ?string $sourceModel): array
    {
        $others = AttendanceDevice::query()
            ->where('status', 'approved')
            ->when($sourceDeviceId !== null, fn ($builder) => $builder->whereKeyNot($sourceDeviceId))
            ->get(['id', 'device_type', 'model']);

        $excluded = ['vendor-mismatch' => 0, 'model-unknown' => 0, 'model-mismatch' => 0];

        foreach ($others as $device) {
            if ($device->device_type !== $vendor) {
                $excluded['vendor-mismatch']++;

                continue;
            }

            $model = $this->modelOf($device);

            if ($model === null || $sourceModel === null) {
                $excluded['model-unknown']++;

                continue;
            }

            if (mb_strtolower(trim($model)) !== mb_strtolower(trim((string) $sourceModel))) {
                $excluded['model-mismatch']++;
            }
        }

        return array_filter($excluded, static fn (int $count): bool => $count > 0);
    }

    /**
     * @return array{queued: int, skipped: int, targets: int, reasons: list<string>}
     */
    public function propagate(int $employeeId, string $vendor, ?int $sourceDeviceId = null): array
    {
        if (! config('devices.sync.enabled', true) || $employeeId <= 0) {
            return ['queued' => 0, 'skipped' => 0, 'targets' => 0, 'reasons' => ['sync-disabled']];
        }

        // A source id that does not resolve must not read as "no source": that
        // path fans out to every approved device of the vendor, which is how a
        // wrong id turns one push into a fleet-wide write. (The Hikvision tests
        // were passing a registry id here, which is exactly this mistake.)
        if ($sourceDeviceId !== null && AttendanceDevice::query()->find($sourceDeviceId) === null) {
            Log::warning('device_sync.source_device_not_found', [
                'employee_id' => $employeeId,
                'vendor' => $vendor,
                'source_device_id' => $sourceDeviceId,
            ]);

            return ['queued' => 0, 'skipped' => 0, 'targets' => 0, 'reasons' => ['source-device-not-found']];
        }

        $vendor = $vendor === 'hikvision' ? 'hikvision' : 'zkteco';
        $reasons = [];

        $peers = $this->peerTargetsFor($vendor, $sourceDeviceId);
        $targets = $peers['targets'];
        $sourceModel = $peers['source_model'];

        if ($sourceDeviceId !== null && $sourceModel === null) {
            // Not fatal: the fallback still propagates to the same vendor.
            $reasons[] = 'source-model-unknown';
        }

        if ($targets->isEmpty()) {
            $reasons[] = $sourceModel !== null ? 'no-same-model-peer' : 'no-peer';
        }

        $queued = 0;
        $skipped = 0;

        foreach ($targets as $target) {
            try {
                if ($this->sync->syncEmployeeToDevice($employeeId, $target)) {
                    $queued++;
                } else {
                    $skipped++;
                }
            } catch (\Throwable $e) {
                $skipped++;
                Log::warning('device_sync.biometric_propagation_failed', [
                    'employee_id' => $employeeId,
                    'vendor' => $vendor,
                    'target_device_id' => $target->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return [
            'queued' => $queued,
            'skipped' => $skipped,
            'targets' => $targets->count(),
            'reasons' => $reasons,
        ];
    }

    /**
     * Attendance-device ids whose Hikvision registry row carries this model.
     * Hikvision recorded the model on `hikvision_devices` long before the
     * attendance row's `model` was ever written, so the filter must look there
     * too or same-model propagation matches nothing for that vendor.
     *
     * @return list<int>
     */
    private function hikvisionIdsWithModel(string $model): array
    {
        // Same normalization as the attendance-row filter: the registry
        // model may differ in case/whitespace from the source device's.
        $normalized = mb_strtolower(trim($model));

        return HikvisionDevice::query()
            ->whereRaw('LOWER(TRIM(model)) = ?', [$normalized])
            ->whereNotNull('attendance_device_id')
            ->pluck('attendance_device_id')
            ->map(static fn ($id): int => (int) $id)
            ->filter(static fn (int $id): bool => $id > 0)
            ->values()
            ->all();
    }

    /**
     * The model a device reports. `new_attendance_devices.model` is the field
     * the same-model filter reads, but Hikvision only ever recorded the model on
     * its own registry row, so fall back to that rather than skipping the device
     * entirely (which is what left Hikvision propagation dead).
     */
    private function modelOf(AttendanceDevice $device): ?string
    {
        $model = is_string($device->model) ? trim($device->model) : '';
        if ($model !== '') {
            return $model;
        }

        if ($device->device_type === 'hikvision') {
            $hikvision = app(HikvisionDeviceResolver::class)->forAttendanceDevice($device);
            $fallback = is_string($hikvision?->model) ? trim((string) $hikvision->model) : '';

            return $fallback !== '' ? $fallback : null;
        }

        return null;
    }
}
