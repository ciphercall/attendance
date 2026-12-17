<?php

namespace App\Http\Controllers\Api\Integration;

use App\Http\Controllers\Controller;
use App\Services\Devices\DeviceUserChangeService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

/**
 * HRM tells this app that one employee was approved or terminated. This app owns
 * the devices, so it fans the change out, reports per-device outcomes back (the
 * HRM toast) and keeps the offline ones for the retry cron.
 */
class EmployeeDeviceSyncController extends Controller
{
    public function __construct(private DeviceUserChangeService $service) {}

    public function store(Request $request): JsonResponse
    {
        $secret = (string) config('integration.service_token', '');

        if ($secret === '' || ! hash_equals($secret, (string) $request->bearerToken())) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid integration token.',
            ], 401);
        }

        $validator = Validator::make($request->all(), [
            'event' => 'required|string|in:approved,terminated',
            'request_id' => 'required|string|max:80',
            'occurred_at' => 'nullable|date',
            'employee' => 'required|array',
            'employee.id' => 'required|integer|min:1',
            'employee.emp_id' => 'nullable|string|max:60',
            'employee.pin' => 'nullable|integer|min:0',
            'employee.name' => 'nullable|string|max:150',
            'sector_id' => 'nullable|integer|min:0',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'errors' => $validator->errors(),
            ], 422);
        }

        $employee = [
            'id' => (int) $request->input('employee.id'),
            'emp_id' => $request->input('employee.emp_id'),
            'pin' => $request->input('employee.pin'),
            'name' => $request->input('employee.name'),
            'sector_id' => $request->input('sector_id'),
        ];

        $event = (string) $request->input('event');
        $requestId = (string) $request->input('request_id');

        $report = $this->service->applyEmployeeEvent(
            $employee,
            $event,
            'hrm_'.($event === 'terminated' ? 'termination' : 'approval'),
            $requestId,
        );

        Log::info('employee_device_sync.received', [
            'request_id' => $requestId,
            'employee_id' => $employee['id'],
            'event' => $event,
            'summary' => $report['summary'] ?? [],
        ]);

        $pending = (int) (($report['summary'] ?? [])['pending'] ?? 0);

        // 200 "success" while devices are still pending made HRM toast success
        // for an employee who is not on the terminal yet. Report a partial.
        if ($pending > 0) {
            return response()->json([
                'success' => false,
                'code' => 'PARTIAL_FAILURE',
                'request_id' => $requestId,
                'employee_id' => $employee['id'],
                'action' => $event === 'terminated' ? 'delete' : 'add',
                'devices' => $report['devices'] ?? [],
                'summary' => $report['summary'] ?? [],
                'reason' => $report['reason'] ?? null,
                'message' => "{$pending} device(s) still pending — the user is not on the terminal yet.",
            ], 207);
        }

        return response()->json([
            'success' => true,
            'request_id' => $requestId,
            'employee_id' => $employee['id'],
            'action' => $event === 'terminated' ? 'delete' : 'add',
            'devices' => $report['devices'] ?? [],
            'summary' => $report['summary'] ?? [],
            'reason' => $report['reason'] ?? null,
        ], 200);
    }
}
