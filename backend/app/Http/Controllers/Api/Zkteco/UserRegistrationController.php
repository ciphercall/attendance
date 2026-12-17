<?php

namespace App\Http\Controllers\Api\Zkteco;

use App\Http\Controllers\Controller;
use App\Http\Presenters\Integration\ZktecoIntegrationPresenter;
use App\Http\Support\IntegrationRequestNormalizer;
use App\Models\AttendanceDevice;
use App\Models\ZktecoDeviceUser;
use App\Services\Erp\ErpApiClient;
use App\Services\Erp\ErpAuthBridge;
use App\Services\ZKTeco\DeviceCommandQueue;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class UserRegistrationController extends Controller
{
    public function __construct(
        private DeviceCommandQueue $commandQueue,
        private ErpApiClient $erpApi,
        private ErpAuthBridge $erpAuthBridge,
        private ZktecoIntegrationPresenter $presenter,
    ) {}

    public function knownDevices(): JsonResponse
    {
        $devices = AttendanceDevice::query()
            ->where('device_type', 'zkteco')
            ->where('status', 'approved')
            ->get(['id', 'device_sn', 'device_identifier', 'device_name', 'sector_id']);

        return response()->json([
            'devices' => $devices->map(fn (AttendanceDevice $device) => [
                'id' => $device->id,
                'device_sn' => $device->device_sn,
                'deviceIdentifier' => $device->device_identifier ?: $device->device_sn,
                'deviceName' => $device->device_name,
                'sectorId' => $device->sector_id,
            ])->values(),
        ]);
    }

    public function registrationOptions(Request $request): JsonResponse
    {
        $erpToken = $this->resolveErpToken($request);
        $resolvedToken = is_string($erpToken) && trim($erpToken) !== '' ? trim($erpToken) : null;
        $sectors = $this->erpApi->isEnabled()
            ? $this->erpApi->getApprovedSectorsWithToken($resolvedToken)
            : collect();

        $devices = AttendanceDevice::query()
            ->where('device_type', 'zkteco')
            ->where('status', 'approved')
            ->get();

        return response()->json(
            $this->presenter->registrationOptions(
                $sectors,
                $devices,
                $this->erpApi->isEnabled(),
                $erpToken !== null && $erpToken !== '',
            )
        );
    }

    public function employeeOptions(Request $request): JsonResponse
    {
        $request = IntegrationRequestNormalizer::normalizeEmployeeOptionsRequest($request);

        $sectorId = $request->integer('sectorId') ?: null;
        $term = (string) $request->string('term', '');
        $erpToken = $this->resolveErpToken($request);
        $resolvedToken = is_string($erpToken) && trim($erpToken) !== '' ? trim($erpToken) : null;

        $employees = collect();
        if ($this->erpApi->isEnabled()) {
            $employees = $term === ''
                ? $this->erpApi->employeesForFilter($resolvedToken, $sectorId, 500)
                : $this->erpApi->searchEmployeesWithToken($resolvedToken, $term, $sectorId);

            if ($term === '' && $employees->isEmpty()) {
                $employees = $this->erpApi->searchEmployeesWithToken($resolvedToken, '', $sectorId, 500);
            }
        }

        return response()->json(
            $this->presenter->employeeOptions(
                $sectorId,
                $employees,
                $this->erpApi->lastEmployeeSearchUsedFallback(),
            )
        );
    }

    public function registerUser(Request $request): JsonResponse
    {
        $payload = IntegrationRequestNormalizer::normalizeRegistrationPayload($request);
        $request->merge($payload);

        $validated = $request->validate([
            'device_sn' => ['required', 'string'],
            'sector_id' => ['required', 'integer'],
            'employee_id' => ['required', 'integer'],
            'name' => ['nullable', 'string'],
            'privilege' => ['nullable', 'integer'],
            'card_no' => ['nullable', 'string'],
            'group_id' => ['nullable', 'integer'],
            'disabled' => ['nullable', 'boolean'],
            'device_password' => ['nullable', 'string'],
        ]);

        $device = AttendanceDevice::query()
            ->where('device_type', 'zkteco')
            ->where('status', 'approved')
            ->where('sector_id', $validated['sector_id'])
            ->where(function ($q) use ($validated) {
                $q->where('device_sn', $validated['device_sn'])
                    ->orWhere('device_identifier', $validated['device_sn']);
            })
            ->firstOrFail();

        $erpToken = $this->resolveErpToken($request);
        $resolvedToken = is_string($erpToken) && trim($erpToken) !== '' ? trim($erpToken) : null;
        $employee = $this->erpApi->isEnabled()
            ? $this->erpApi->findEmployeeWithToken($resolvedToken, (int) $validated['employee_id'], (int) $validated['sector_id'])
            : null;

        $name = $validated['name'] ?? ($employee['name'] ?? 'Employee #'.$validated['employee_id']);
        $pin = (int) $validated['employee_id'];

        $user = $this->commandQueue->queueUserRegistration([
            'device_sn' => $device->device_sn,
            'sector_id' => $validated['sector_id'],
            'employeeId' => $validated['employee_id'],
            'pin' => $pin,
            'name' => $name,
            'privilege' => $validated['privilege'] ?? 0,
            'card_no' => $validated['card_no'] ?? null,
            'group_id' => $validated['group_id'] ?? 1,
            'disabled' => (bool) ($validated['disabled'] ?? false),
            'device_password' => $validated['device_password'] ?? null,
        ]);

        return response()->json($this->presenter->registeredUser($user), 201);
    }

    public function updateDeviceUser(Request $request, int $id): JsonResponse
    {
        $user = ZktecoDeviceUser::query()->withTrashed()->find($id);
        if (! $user || $user->trashed()) {
            return response()->json([
                'message' => 'User not found or already removed from the local cache.',
                'already_absent' => true,
            ], 404);
        }

        $payload = IntegrationRequestNormalizer::normalizeDeviceUserUpdatePayload($request);

        $validated = validator($payload, [
            'name' => ['sometimes', 'string'],
            'status' => ['sometimes', 'string'],
            'privilege' => ['sometimes', 'integer'],
            'card_no' => ['nullable', 'string'],
            'group_id' => ['sometimes', 'integer'],
            'disabled' => ['sometimes', 'boolean'],
            'device_password' => ['nullable', 'string'],
        ])->validate();

        $user->update($validated);

        $this->commandQueue->queueUserRegistration(array_filter([
            'device_sn' => $user->device_sn,
            'sector_id' => $user->sector_id,
            'employeeId' => $user->employee_id,
            'pin' => (int) $user->pin,
            'name' => $user->name,
            'privilege' => $user->privilege,
            'card_no' => $user->card_no,
            'group_id' => $user->group_id,
            'disabled' => (bool) $user->disabled,
            'device_password' => $user->device_password,
        ], fn ($value) => $value !== null));

        return response()->json($this->presenter->registeredUser($user->fresh()));
    }

    public function deleteDeviceUser(int $id): JsonResponse
    {
        $user = ZktecoDeviceUser::query()->withTrashed()->find($id);
        if (! $user) {
            return response()->json([
                'message' => 'User already absent in local cache. Sync from device to confirm current machine users.',
                'already_absent' => true,
            ]);
        }

        if ($user->trashed()) {
            return response()->json([
                'message' => 'User already removed from the local database.',
                'already_absent' => true,
            ]);
        }

        $deletedUser = [
            'id' => $user->id,
            'device_sn' => $user->device_sn,
            'pin' => $user->pin,
            'name' => $user->name,
        ];

        $this->commandQueue->queueUserDeletionAndRemoveFromDatabase($user);

        return response()->json([
            'message' => 'User removed from the local database and queued for device deletion.',
            'user' => $deletedUser,
        ]);
    }

    public function deviceUsers(Request $request): JsonResponse
    {
        $query = ZktecoDeviceUser::query()->latest();
        if ($request->filled('device_sn')) {
            $query->where('device_sn', $request->string('device_sn'));
        }

        return response()->json(
            $this->presenter->deviceUsersList(
                $query->paginate((int) ($request->input('per_page') ?? 25))
            )
        );
    }

    public function syncDeviceUsers(Request $request): JsonResponse
    {
        $validated = $request->validate(['device_sn' => ['required', 'string']]);

        $device = AttendanceDevice::query()
            ->where('device_type', 'zkteco')
            ->where('status', 'approved')
            ->where(function ($q) use ($validated) {
                $q->where('device_sn', $validated['device_sn'])
                    ->orWhere('device_identifier', $validated['device_sn']);
            })
            ->firstOrFail();

        $queued = $this->commandQueue->forceQueueUsersQuery($device->device_sn);

        // A failed queue used to return HTTP 200 with `queued:false`, so any
        // status-based client recorded success. Say it failed.
        if (! $queued) {
            return \App\Support\ApiError::conflict(
                'COMMAND_NOT_QUEUED',
                "The device {$device->device_sn} is approved but has no free command slot, or the queue write failed. Nothing was queued."
            );
        }

        return response()->json([
            'success' => true,
            'queued' => true,
            'device_sn' => $device->device_sn,
            'message' => 'Device user query queued. Waiting for device response.',
        ]);
    }

    public function commandStatus(string $device_sn, int $pin): JsonResponse
    {
        return response()->json(
            $this->presenter->commandStatus($device_sn, $pin)
        );
    }

    public function registrationStats(): JsonResponse
    {
        return response()->json($this->presenter->registrationStats());
    }

    private function resolveErpToken(Request $request): ?string
    {
        $sessionToken = $this->erpAuthBridge->getTokenFromSession($request);
        if (is_string($sessionToken) && $sessionToken !== '') {
            return $sessionToken;
        }

        $serviceToken = (string) config('erp.token');

        return $serviceToken !== '' ? $serviceToken : null;
    }
}
