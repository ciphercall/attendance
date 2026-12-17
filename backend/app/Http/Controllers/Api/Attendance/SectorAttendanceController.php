<?php

namespace App\Http\Controllers\Api\Attendance;

use App\Http\Controllers\Controller;
use App\Services\Attendance\SectorAttendanceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

class SectorAttendanceController extends Controller
{
    public function __construct(private SectorAttendanceService $service)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $startDate = $request->input('start_date', $request->input('from'));
        $endDate = $request->input('end_date', $request->input('to'));

        $validator = Validator::make([
            'start_date' => $startDate,
            'end_date' => $endDate,
            'sector_id' => $request->input('sector_id'),
        ], [
            'start_date' => 'required|date',
            'end_date' => 'required|date|after_or_equal:start_date',
            'sector_id' => 'required|integer|exists:erp_sectors,id',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid sector attendance query parameters.',
                'errors' => $validator->errors(),
            ], 422);
        }

        $result = $this->service->getSectorAttendance(
            (int) $request->input('sector_id'),
            (string) $startDate,
            (string) $endDate,
        );

        return response()->json(array_merge([
            'success' => true,
            'message' => 'Sector attendance retrieved successfully.',
        ], $result), 200);
    }
}
