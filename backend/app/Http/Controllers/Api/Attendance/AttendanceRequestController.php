<?php

namespace App\Http\Controllers\Api\Attendance;

use App\Http\Controllers\Controller;
use App\Services\Integration\AttendanceRequestIntegrationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AttendanceRequestController extends Controller
{
    public function __construct(
        private AttendanceRequestIntegrationService $integration,
    ) {}

    public function index(Request $request): JsonResponse
    {
        return response()->json($this->integration->list($request));
    }

    public function show(int $id): JsonResponse
    {
        return response()->json($this->integration->show($id, request()));
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'employee_id' => ['required', 'integer'],
            'sector_id' => ['nullable', 'integer'],
            'device_type' => ['required', 'string'],
            'request_date' => ['required', 'date'],
            'requested_in_time' => ['nullable', 'date'],
            'requested_out_time' => ['nullable', 'date'],
            'reason' => ['nullable', 'string'],
            'status' => ['nullable', 'string'],
        ]);

        $payload = $this->integration->store($validated, $request);

        return response()->json($payload, 201);
    }

    public function supervisorDecision(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'decision' => ['required', 'in:approved,rejected'],
            'remarks' => ['nullable', 'string', 'max:500'],
        ]);

        return response()->json(
            $this->integration->supervisorDecision($id, $validated['decision'], $validated['remarks'] ?? null, $request)
        );
    }

    public function hrDecision(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'decision' => ['required', 'in:approved,rejected'],
            'remarks' => ['nullable', 'string', 'max:500'],
        ]);

        return response()->json(
            $this->integration->hrDecision($id, $validated['decision'], $validated['remarks'] ?? null, $request)
        );
    }
}
