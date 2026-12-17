<?php

namespace App\Http\Controllers\Api\Attendance;

use App\Http\Controllers\Controller;
use App\Models\AttendanceDevice;
use App\Services\Integration\AttendanceDeviceIntegrationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AttendanceDeviceController extends Controller
{
    public function __construct(
        private AttendanceDeviceIntegrationService $integration,
    ) {}

    public function index(Request $request): JsonResponse
    {
        return response()->json($this->integration->list($request));
    }

    public function registeredFaces(): JsonResponse
    {
        $query = AttendanceDevice::query()->where('device_type', 'android');

        return response()->json([
            'message' => 'Registered Android faces fetched successfully.',
            'data' => $query->latest()->paginate(25),
        ]);
    }

    public function approve(Request $request, int $id): JsonResponse
    {
        $request->validate([
            'sectorId' => ['nullable', 'integer', 'min:1'],
            'sector_id' => ['nullable', 'integer', 'min:1'],
        ]);

        $resolvedSectorId = (int) ($request->input('sectorId') ?? $request->input('sector_id') ?? 0);
        if ($resolvedSectorId <= 0) {
            return response()->json(['message' => 'The sector id field is required.'], 422);
        }

        return response()->json($this->integration->approve($id, $resolvedSectorId));
    }

    public function reject(int $id): JsonResponse
    {
        return response()->json($this->integration->reject($id));
    }

    public function destroy(int $id): JsonResponse
    {
        return response()->json($this->integration->remove($id));
    }
}
