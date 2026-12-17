<?php

namespace App\Http\Controllers\Api\Attendance;

use App\Http\Controllers\Concerns\AuthorizesApiAccess;
use App\Http\Controllers\Controller;
use App\Models\AttendanceSupervisorAssignment;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AttendanceSupervisorAssignmentController extends Controller
{
    use AuthorizesApiAccess;

    public function index(): JsonResponse
    {
        $this->authorizeApi('attendance.supervisors.view');

        $query = $this->accessControl()->applySectorScope(AttendanceSupervisorAssignment::query());

        return response()->json($query->latest()->paginate(25));
    }

    public function store(Request $request): JsonResponse
    {
        $this->authorizeApi('attendance.supervisors.manage');

        $validated = $request->validate([
            'sector_id' => ['required', 'integer'],
            'leader_employee_id' => ['required', 'integer'],
            'subordinate_employee_id' => ['required', 'integer'],
        ]);

        $this->accessControl()->assertSectorAccess((int) $validated['sector_id']);

        $row = AttendanceSupervisorAssignment::query()->create($validated);

        return response()->json($row, 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $this->authorizeApi('attendance.supervisors.manage');

        $validated = $request->validate([
            'sector_id' => ['sometimes', 'required', 'integer'],
            'leader_employee_id' => ['sometimes', 'required', 'integer'],
            'subordinate_employee_id' => ['sometimes', 'required', 'integer'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        if (! empty($validated['sector_id'])) {
            $this->accessControl()->assertSectorAccess((int) $validated['sector_id']);
        }

        $row = $this->accessControl()->applySectorScope(
            AttendanceSupervisorAssignment::query()->whereKey($id)
        )->firstOrFail();

        $row->update($validated);

        return response()->json($row->fresh());
    }

    public function destroy(int $id): JsonResponse
    {
        $this->authorizeApi('attendance.supervisors.manage');

        $this->accessControl()->applySectorScope(
            AttendanceSupervisorAssignment::query()->whereKey($id)
        )->firstOrFail()->delete();

        return response()->json(['message' => 'Deleted']);
    }

    public function options(Request $request): JsonResponse
    {
        $this->authorizeApi('attendance.supervisors.view');

        $sectorId = $request->integer('sectorId');
        $this->accessControl()->assertSectorAccess($sectorId);

        return response()->json([
            'sectorId' => $sectorId,
            'leaders' => [],
            'subordinates' => [],
        ]);
    }
}
