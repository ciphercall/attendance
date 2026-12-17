<?php

namespace App\Services\Devices;

use App\Models\AttendanceDevice;
use App\Models\DeviceModel;
use App\Models\HikvisionDevice;
use Illuminate\Support\Collection;
use InvalidArgumentException;

/**
 * The terminal-model catalogue, and the only supported way to put a model on a
 * device by hand.
 *
 * Two invariants matter here, because biometric fan-out depends on them:
 *
 * 1. A model is **vendor-scoped**. A Hikvision JPEG can never be grouped with a
 *    ZKTeco terminal, so a model must never cross vendors.
 * 2. Assignment writes **both** rows — `new_attendance_devices.model` (which the
 *    same-model rule reads first) and the `hikvision_devices` registry row. One
 *    without the other is how the propagation filter silently matched nothing.
 */
class DeviceModelRegistryService
{
    public const VENDORS = ['hikvision', 'zkteco'];

    /** The grouping key: case- and whitespace-insensitive. */
    public function key(string $name): string
    {
        $collapsed = preg_replace('/\s+/', ' ', trim($name)) ?? '';

        return mb_strtoupper($collapsed);
    }

    /**
     * @return Collection<int, DeviceModel>
     */
    public function catalogue(string $vendor): Collection
    {
        return DeviceModel::query()
            ->where('vendor', $this->normaliseVendor($vendor))
            ->orderBy('name')
            ->get();
    }

    /**
     * Idempotent: registering an existing model returns the existing row, so a
     * duplicate key can never split a group.
     */
    public function register(string $vendor, string $name, ?string $notes = null, ?int $userId = null): DeviceModel
    {
        $vendor = $this->normaliseVendor($vendor);
        $name = preg_replace('/\s+/', ' ', trim($name)) ?? '';

        if ($name === '') {
            throw new InvalidArgumentException('A model name is required.');
        }

        if (mb_strlen($name) > 100) {
            throw new InvalidArgumentException('A model name may not exceed 100 characters.');
        }

        return DeviceModel::query()->firstOrCreate(
            ['vendor' => $vendor, 'name_key' => $this->key($name)],
            ['name' => $name, 'notes' => $notes, 'created_by' => $userId],
        );
    }

    /**
     * Put a catalogue model on one or more devices.
     *
     * Reported per device, never as a blanket success: a mixed-vendor selection
     * or a deleted row must be visible in the result.
     *
     * @param  array<int, int|string>  $deviceIds
     * @return array{updated: int, unchanged: int, wrong_vendor: int, missing: int, wrong_vendor_names: array<int, string>}
     */
    public function assign(array $deviceIds, int $modelId, ?int $userId = null): array
    {
        $model = DeviceModel::query()->find($modelId);

        if (! $model instanceof DeviceModel) {
            throw new InvalidArgumentException('That model is not in the catalogue.');
        }

        $outcomes = [
            'updated' => 0,
            'unchanged' => 0,
            'wrong_vendor' => 0,
            'missing' => 0,
            'wrong_vendor_names' => [],
        ];

        $ids = array_values(array_unique(array_map('intval', $deviceIds)));

        foreach ($ids as $id) {
            $device = AttendanceDevice::query()->find($id);

            if (! $device instanceof AttendanceDevice) {
                $outcomes['missing']++;

                continue;
            }

            if (strtolower((string) $device->device_type) !== $model->vendor) {
                $outcomes['wrong_vendor']++;
                $outcomes['wrong_vendor_names'][] = (string) ($device->device_name ?: $device->device_identifier);

                continue;
            }

            $alreadyAssigned = $this->key((string) $device->model) === $model->name_key
                && trim((string) $device->model) === $model->name;

            if ($alreadyAssigned) {
                $outcomes['unchanged']++;

                continue;
            }

            $device->forceFill([
                'model' => $model->name,
                'model_source' => 'manual',
                'model_registered_at' => now(),
                'model_registered_by' => $userId,
            ])->save();

            if ($model->vendor === 'hikvision') {
                HikvisionDevice::query()
                    ->where('attendance_device_id', $device->id)
                    ->update(['model' => $model->name]);
            }

            $outcomes['updated']++;
        }

        return $outcomes;
    }

    private function normaliseVendor(string $vendor): string
    {
        $vendor = strtolower(trim($vendor));

        if (! in_array($vendor, self::VENDORS, true)) {
            throw new InvalidArgumentException('Unknown device vendor: '.$vendor);
        }

        return $vendor;
    }
}
