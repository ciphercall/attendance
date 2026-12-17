<?php

namespace Database\Seeders;

use App\Services\Devices\DeviceModelRegistryService;
use Illuminate\Database\Seeder;

/**
 * A starter catalogue. Operators can add more from the UI; these are only the
 * models this deployment is known to run, so the dropdown is useful on day one
 * instead of empty.
 */
class DeviceModelSeeder extends Seeder
{
    public function run(): void
    {
        $catalogue = [
            'hikvision' => ['DS-K1T343EFWX', 'DS-K1T341'],
            'zkteco' => ['F18', 'SenseFace 3A'],
        ];

        $registry = app(DeviceModelRegistryService::class);

        foreach ($catalogue as $vendor => $names) {
            foreach ($names as $name) {
                $registry->register($vendor, $name);
            }
        }
    }
}
