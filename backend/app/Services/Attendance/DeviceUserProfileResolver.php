<?php

namespace App\Services\Attendance;

use App\Models\ZktecoDeviceUser;
use Illuminate\Support\Collection;

class DeviceUserProfileResolver
{
    /**
     * Resolve display names from locally synced device users.
     *
     * @param  array<int, int>  $pins
     * @param  array<int, string|null>  $deviceSnByPin  PIN => device_sn from attendance row
     * @return array<int, array{name: string, designation: null, department: null, erp_employee_id: int|null}>
     */
    public function resolveByPins(array $pins, array $deviceSnByPin = []): array
    {
        $pins = collect($pins)
            ->map(fn ($pin) => (int) $pin)
            ->filter(fn (int $pin) => $pin > 0)
            ->unique()
            ->values()
            ->all();

        if ($pins === []) {
            return [];
        }

        $pinValues = collect($pins)
            ->flatMap(fn (int $pin) => [(string) $pin, $pin])
            ->unique()
            ->values()
            ->all();

        /** @var Collection<int, ZktecoDeviceUser> $users */
        $users = ZktecoDeviceUser::query()
            ->whereIn('pin', $pinValues)
            ->where(function ($query): void {
                $query->whereNull('status')
                    ->orWhere('status', '!=', 'deleted');
            })
            ->get(['device_sn', 'pin', 'name', 'employee_id']);

        $byPin = [];
        foreach ($users as $user) {
            $pin = (int) $user->pin;
            if ($pin <= 0) {
                continue;
            }

            $preferredSn = trim((string) ($deviceSnByPin[$pin] ?? ''));
            $existing = $byPin[$pin] ?? null;

            if ($existing === null) {
                $byPin[$pin] = $user;

                continue;
            }

            if ($preferredSn !== '' && (string) $user->device_sn === $preferredSn) {
                $byPin[$pin] = $user;
            }
        }

        $profiles = [];
        foreach ($byPin as $pin => $user) {
            $name = trim((string) $user->name);
            if ($name === '') {
                continue;
            }

            $erpEmployeeId = $user->employee_id;
            if ($erpEmployeeId !== null && (int) $erpEmployeeId === $pin) {
                $erpEmployeeId = null;
            }

            $profiles[$pin] = [
                'name' => $name,
                'designation' => null,
                'department' => null,
                'erp_employee_id' => $erpEmployeeId !== null ? (int) $erpEmployeeId : null,
            ];
        }

        return $profiles;
    }
}
