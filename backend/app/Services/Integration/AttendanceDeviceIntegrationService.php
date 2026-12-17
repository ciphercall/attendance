<?php

namespace App\Services\Integration;

use App\Models\AttendanceDevice;
use App\Models\AttendanceRequest;
use App\Models\ZktecoDeviceUser;
use App\Services\AttendanceDeviceRegistryService;
use App\Services\Erp\ErpApiClient;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

class AttendanceDeviceIntegrationService
{
    public function __construct(
        private AttendanceDeviceRegistryService $deviceRegistry,
        private ErpApiClient $erpApi,
    ) {}

    public function list(Request $request): array
    {
        $query = AttendanceDevice::query()
            ->where('status', '!=', 'ignored')
            ->latest();

        if ($request->filled('status')) {
            $query->where('status', strtolower((string) $request->input('status')));
        }

        if ($request->filled('deviceType')) {
            $query->where('device_type', strtolower((string) $request->input('deviceType')));
        }

        $rows = $query->paginate((int) ($request->input('limit') ?? 25));
        $sectorNames = $this->resolveSectorNames($rows);

        return [
            'message' => 'Attendance devices fetched successfully.',
            'data' => collect($rows->items())
                ->map(fn (AttendanceDevice $device) => $this->transformDevice($device, $sectorNames))
                ->values()
                ->all(),
            'meta' => [
                'total' => $rows->total(),
                'current_page' => $rows->currentPage(),
                'last_page' => $rows->lastPage(),
                'per_page' => $rows->perPage(),
            ],
        ];
    }

    public function approve(int $id, int $sectorId): array
    {
        $device = AttendanceDevice::query()->findOrFail($id);
        $erpToken = $this->erpServiceToken();
        $device = $this->deviceRegistry->approve($device, null, $sectorId, $erpToken);
        $sectorNames = $this->resolveSectorNames($this->wrapSingle($device));

        return [
            'message' => 'Attendance device approved successfully.',
            'data' => $this->transformDevice($device, $sectorNames),
        ];
    }

    public function reject(int $id): array
    {
        $device = AttendanceDevice::query()->findOrFail($id);
        $device->update(['status' => 'rejected']);
        $device = $device->fresh();
        $sectorNames = $this->resolveSectorNames($this->wrapSingle($device));

        return [
            'message' => 'Attendance device rejected successfully.',
            'data' => $this->transformDevice($device, $sectorNames),
        ];
    }

    public function remove(int $id): array
    {
        $device = AttendanceDevice::query()->findOrFail($id);
        $device->update(['status' => 'ignored']);
        $device = $device->fresh();
        $sectorNames = $this->resolveSectorNames($this->wrapSingle($device));

        return [
            'message' => 'Attendance device removed from the registry successfully.',
            'data' => $this->transformDevice($device, $sectorNames),
        ];
    }

    /**
     * @param  array<int, string>  $sectorNames
     * @return array<string, mixed>
     */
    private function transformDevice(AttendanceDevice $device, array $sectorNames): array
    {
        $identifier = trim((string) ($device->device_identifier ?: $device->device_sn));
        $deviceType = strtolower((string) $device->device_type);
        $sectorId = $device->sector_id ? (int) $device->sector_id : null;

        $registeredUsers = $deviceType === 'zkteco'
            ? ZktecoDeviceUser::query()->where('device_sn', $identifier)->count()
            : (int) ($device->registered_users_count ?? 0);

        return [
            'id' => $device->id,
            'deviceType' => $device->device_type,
            'deviceCode' => $device->device_sn,
            'deviceIdentifier' => $identifier,
            'deviceName' => $device->device_name ?: $identifier,
            'sector' => $sectorId ? [
                'id' => $sectorId,
                'name' => $sectorNames[$sectorId] ?? "Sector #{$sectorId}",
            ] : null,
            'ipAddress' => null,
            'model' => null,
            'vendor' => null,
            'status' => $device->status,
            'active' => $device->status === 'approved',
            'lastSeen' => $device->updated_at?->format('Y-m-d H:i:s'),
            'requestCount' => $this->countDeviceRequests($deviceType, $identifier),
            'faceCount' => $deviceType === 'android' ? $registeredUsers : 0,
            'registeredUsers' => $registeredUsers,
            'ownerEmployee' => $deviceType === 'zkteco'
                ? null
                : null,
            'approvedAt' => $device->status === 'approved' ? $device->updated_at?->format('Y-m-d H:i:s') : null,
            'approvedBy' => null,
            'canApprove' => strtolower((string) $device->status) !== 'approved' || ! $sectorId,
            'canReject' => strtolower((string) $device->status) !== 'rejected',
            'canRemove' => strtolower((string) $device->status) !== 'ignored',
            'approvalRequirement' => [
                'requiresSector' => ! $sectorId,
                'singleZktecoPerSector' => $deviceType === 'zkteco',
                'message' => $sectorId
                    ? null
                    : 'A sector must be assigned before this device can be used for attendance approval.',
            ],
        ];
    }

    private function countDeviceRequests(string $deviceType, string $identifier): int
    {
        if ($identifier === '') {
            return 0;
        }

        return AttendanceRequest::query()
            ->where('device_identifier', $identifier)
            ->count();
    }

    /**
     * @return array<int, string>
     */
    private function resolveSectorNames(LengthAwarePaginator $rows): array
    {
        if (! $this->erpApi->isEnabled()) {
            return [];
        }

        $token = $this->erpServiceToken();
        $resolvedToken = $token;

        $names = [];
        if ($this->erpApi->isEnabled()) {
            foreach ($this->erpApi->getApprovedSectorsWithTokenCached($resolvedToken) as $sector) {
                $names[(int) $sector['id']] = (string) $sector['name'];
            }
        }

        foreach ($rows->getCollection()->pluck('sector_id')->filter()->unique() as $sectorId) {
            $sectorId = (int) $sectorId;
            if ($sectorId > 0 && ! isset($names[$sectorId])) {
                $fallback = $this->erpApi->sectorName($sectorId);
                if (! str_starts_with($fallback, 'Sector #')) {
                    $names[$sectorId] = $fallback;
                }
            }
        }

        return $names;
    }

    private function wrapSingle(AttendanceDevice $device): LengthAwarePaginator
    {
        return new LengthAwarePaginator([$device], 1, 1, 1, ['path' => request()->url()]);
    }

    private function erpServiceToken(): ?string
    {
        $token = (string) config('erp.token');

        return $token !== '' ? $token : null;
    }
}
