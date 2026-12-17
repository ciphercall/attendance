<?php

namespace App\Http\Controllers\Api\Attendance;

use App\Http\Controllers\Controller;
use App\Jobs\MirrorMobileDayToHrm;
use App\Models\AttendanceRequest;
use App\Services\AttendanceDeviceRegistryService;
use App\Services\AttendanceRequestWorkflowService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

class MobileAttendanceController extends Controller
{
    public function __construct(
        private AttendanceRequestWorkflowService $workflowService,
        private AttendanceDeviceRegistryService $deviceRegistryService,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'employee_id' => 'required|integer|min:1',
            'status' => 'nullable|string',
            'attDate' => 'nullable|date',
            'from' => 'nullable|date',
            'to' => 'nullable|date',
            'limit' => 'nullable|integer|min:1|max:500',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'errors' => $validator->errors(),
            ], 422);
        }

        $employeeId = (int) $request->input('employee_id');
        $statusFilter = strtolower(trim((string) $request->input('status', '')));

        $query = $this->workflowService->baseQuery()
            ->where('employee_id', $employeeId)
            ->latest('id');

        if ($statusFilter === 'requested' || $statusFilter === 'pending') {
            $query->where('status', 'pending');
        } elseif (in_array($statusFilter, ['approved', 'rejected'], true)) {
            $query->where('status', $statusFilter);
        }

        if ($request->filled('from') && $request->filled('to')) {
            $query->whereBetween('request_date', [$request->input('from'), $request->input('to')]);
        } elseif ($request->filled('attDate')) {
            $query->whereDate('request_date', $request->input('attDate'));
        }

        $records = $query->limit((int) $request->input('limit', 100))->get();
        $records = $this->mergeByRequestDateSpan($records);

        return response()->json([
            'message' => 'Attendance requests fetched successfully.',
            'records' => $records->map(fn (AttendanceRequest $row) => $this->transformRecord($row)),
        ], 200);
    }

    /**
     * Collapse duplicate same-day rows: earliest in, latest out, best status.
     *
     * @param  Collection<int, AttendanceRequest>  $records
     * @return Collection<int, AttendanceRequest>
     */
    private function mergeByRequestDateSpan(Collection $records): Collection
    {
        return $records
            ->groupBy(function (AttendanceRequest $row) {
                return $row->request_date?->format('Y-m-d') ?? ('unknown-'.$row->id);
            })
            ->map(function (Collection $group) {
                if ($group->count() === 1) {
                    return $group->first();
                }

                /** @var AttendanceRequest $primary */
                $primary = $group->sortByDesc('id')->first();
                $earliestIn = null;
                $latestOut = null;

                foreach ($group as $row) {
                    if ($row->requested_in_time !== null) {
                        $in = Carbon::parse($row->requested_in_time);
                        if ($earliestIn === null || $in->lt($earliestIn)) {
                            $earliestIn = $in;
                            $primary->requested_in_time = $row->requested_in_time;
                        }
                    }

                    if ($row->requested_out_time !== null) {
                        $out = Carbon::parse($row->requested_out_time);
                        if ($latestOut === null || $out->gt($latestOut)) {
                            $latestOut = $out;
                            $primary->requested_out_time = $row->requested_out_time;
                        }
                    }

                    $primary->status = $this->bestStatus($primary->status, $row->status);

                    $existingType = strtolower((string) ($primary->device_type ?? ''));
                    $incomingType = strtolower((string) ($row->device_type ?? ''));
                    if ($existingType !== '' && $incomingType !== '' && $existingType !== $incomingType) {
                        $primary->device_type = 'mixed';
                    }
                }

                return $primary;
            })
            ->sortByDesc(fn (AttendanceRequest $row) => $row->id)
            ->values();
    }

    private function bestStatus(?string $current, ?string $incoming): string
    {
        $rank = static fn (?string $status): int => match (strtolower((string) $status)) {
            'approved' => 2,
            'pending', 'requested' => 1,
            default => 0,
        };

        $currentRank = $rank($current);
        $incomingRank = $rank($incoming);

        if ($incomingRank > $currentRank) {
            return strtolower((string) $incoming) === 'pending' ? 'pending' : (string) $incoming;
        }

        return (string) ($current ?: 'pending');
    }

    public function store(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'employee_id' => 'required|integer|min:1',
            'direction' => 'required|in:in,out',
            'requestType' => 'nullable|in:self_punch,manual_attendance,punch_correction',
            'attDate' => 'nullable|date',
            'requestedInTime' => 'nullable|date',
            'requestedOutTime' => 'nullable|date',
            'lat' => 'nullable|numeric',
            'lng' => 'nullable|numeric',
            'address' => 'nullable|string|max:255',
            'reason' => 'nullable|string',
            'deviceIdentifier' => 'nullable|string|max:150',
            'deviceName' => 'nullable|string|max:150',
            'deviceModel' => 'nullable|string|max:150',
            'deviceVendor' => 'nullable|string|max:100',
            'face_verified' => 'nullable|boolean',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'errors' => $validator->errors(),
            ], 422);
        }

        $employeeId = (int) $request->input('employee_id');
        $deviceIdentifier = trim((string) ($request->input('deviceIdentifier') ?: ('android-employee-'.$employeeId)));

        $this->deviceRegistryService->registerAndroidDevice([
            'employeeId' => $employeeId,
            'deviceIdentifier' => $deviceIdentifier,
            'deviceName' => $request->input('deviceName'),
            'deviceModel' => $request->input('deviceModel'),
            'deviceVendor' => $request->input('deviceVendor'),
            'address' => $request->input('address'),
        ]);

        $result = $this->workflowService->submitOrUpdate([
            'employeeId' => $employeeId,
            'direction' => $request->input('direction'),
            'requestType' => $request->input('requestType', 'self_punch'),
            'attDate' => $request->input('attDate'),
            'requestedInTime' => $request->input('requestedInTime'),
            'requestedOutTime' => $request->input('requestedOutTime'),
            'lat' => $request->input('lat'),
            'lng' => $request->input('lng'),
            'address' => $request->input('address'),
            'face_verified' => $request->input('face_verified'),
            'reason' => $request->input('reason'),
            'deviceType' => 'android',
            'deviceIdentifier' => $deviceIdentifier,
        ]);

        $attendanceRequest = $result['request'];

        if ($this->shouldMirrorToHrm($attendanceRequest)) {
            try {
                MirrorMobileDayToHrm::dispatch((int) $attendanceRequest->id);
            } catch (\Throwable $e) {
                // The punch is already stored; a queue hiccup must not fail the app.
                Log::warning('mobile_mirror.dispatch_failed', [
                    'attendance_request_id' => $attendanceRequest->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return response()->json([
            'success' => true,
            'message' => 'Attendance request submitted successfully.',
            'request' => [
                'id' => $attendanceRequest->id,
                'attDate' => $attendanceRequest->request_date?->format('Y-m-d'),
                'requestType' => $attendanceRequest->request_type,
                'deviceType' => $attendanceRequest->device_type,
                'requestedInTime' => $attendanceRequest->requested_in_time?->format('Y-m-d H:i:s'),
                'requestedOutTime' => $attendanceRequest->requested_out_time?->format('Y-m-d H:i:s'),
                'status' => $attendanceRequest->status === 'pending' ? 'requested' : $attendanceRequest->status,
                'workflowStage' => $this->workflowService->workflowStageLabel($attendanceRequest),
            ],
            'effective' => $result['effective'],
        ], 201);
    }

    private function shouldMirrorToHrm(AttendanceRequest $row): bool
    {
        // Same mirrorable set as the job guard: a mobile punch on a machine day
        // (device_type 'mixed'/'zkteco', daily-span requestType) must mirror too.
        return in_array(strtolower((string) $row->device_type), ['android', 'mixed', 'zkteco', 'hikvision'], true)
            && in_array(strtolower((string) $row->request_type), ['self_punch', 'zkteco_daily_span', 'hikvision_daily_span'], true);
    }

    /**
     * @return array<string, mixed>
     */
    private function transformRecord(AttendanceRequest $row): array
    {
        return [
            'id' => $row->id,
            'attDate' => $row->request_date?->format('Y-m-d'),
            'requestType' => $row->request_type,
            'deviceType' => $row->device_type,
            'requestedInTime' => $row->requested_in_time?->format('Y-m-d H:i:s'),
            'requestedOutTime' => $row->requested_out_time?->format('Y-m-d H:i:s'),
            'lat' => $row->lat,
            'lng' => $row->lng,
            'address' => $row->address,
            'faceVerified' => $row->face_verified,
            'reason' => $row->reason,
            'status' => $row->status === 'pending' ? 'requested' : $row->status,
            'workflowStage' => $this->workflowService->workflowStageLabel($row),
            'supervisorStatus' => $row->supervisor_status,
            'hrStatus' => $row->hr_status,
            'createdAt' => $row->created_at?->format('Y-m-d H:i:s'),
        ];
    }
}
