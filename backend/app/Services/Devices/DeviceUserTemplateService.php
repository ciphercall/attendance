<?php

namespace App\Services\Devices;

use App\Models\DeviceUserTemplate;

class DeviceUserTemplateService
{
    public function store(
        int $employeeId,
        string $vendor,
        string $credentialType,
        ?string $template,
        ?string $format = null,
        int $fingerId = 0,
        ?int $sourceDeviceId = null
    ): ?DeviceUserTemplate {
        if ($employeeId <= 0 || $template === null || trim($template) === '') {
            return null;
        }

        return DeviceUserTemplate::query()->updateOrCreate(
            [
                'employee_id' => $employeeId,
                'vendor' => $vendor,
                'credential_type' => $credentialType,
                'finger_id' => max(0, $fingerId),
            ],
            [
                'template' => $template,
                'template_format' => $format,
                'template_hash' => hash('sha256', $template),
                'source_device_id' => $sourceDeviceId,
                'captured_at' => now(),
            ]
        );
    }

    public function latest(int $employeeId, string $vendor, string $credentialType, int $fingerId = 0): ?DeviceUserTemplate
    {
        return DeviceUserTemplate::query()
            ->where('employee_id', $employeeId)
            ->where('vendor', $vendor)
            ->where('credential_type', $credentialType)
            ->where('finger_id', $fingerId)
            ->first();
    }

    /**
     * Portable credentials (card/password) may come from either vendor.
     *
     * @param  list<string>  $vendors  Preferred vendors in order.
     */
    public function latestAnyVendor(int $employeeId, string $credentialType, array $vendors): ?DeviceUserTemplate
    {
        foreach ($vendors as $vendor) {
            $template = $this->latest($employeeId, $vendor, $credentialType);
            if ($template !== null) {
                return $template;
            }
        }

        return null;
    }

    /**
     * @return array<int, DeviceUserTemplate>
     */
    public function fingerprints(int $employeeId, string $vendor): array
    {
        return DeviceUserTemplate::query()
            ->where('employee_id', $employeeId)
            ->where('vendor', $vendor)
            ->where('credential_type', 'fingerprint')
            ->orderBy('finger_id')
            ->get()
            ->all();
    }
}
