<?php

namespace App\Http\Controllers\Api\Integration;

use App\Http\Controllers\Controller;
use App\Services\MobileAttendanceMirrorService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

class MobileAttendanceDayController extends Controller
{
    public function __construct(private MobileAttendanceMirrorService $mirror) {}

    public function store(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'employeeId' => 'required|integer|min:1',
            'attDate' => 'required|date_format:Y-m-d',
            'inTime' => 'nullable|date_format:Y-m-d H:i:s',
            'outTime' => 'nullable|date_format:Y-m-d H:i:s',
            'requestType' => 'nullable|string|max:50',
            'origin' => 'nullable|string|max:50',
            'lat' => 'nullable|numeric|between:-90,90',
            'lng' => 'nullable|numeric|between:-180,180',
            'address' => 'nullable|string|max:255',
            'inLat' => 'nullable|numeric|between:-90,90',
            'inLng' => 'nullable|numeric|between:-180,180',
            'inAddress' => 'nullable|string|max:255',
            'outLat' => 'nullable|numeric|between:-90,90',
            'outLng' => 'nullable|numeric|between:-180,180',
            'outAddress' => 'nullable|string|max:255',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'errors' => $validator->errors(),
            ], 422);
        }

        $employeeId = (int) $request->input('employeeId');

        if (! $this->mirror->employeeExists($employeeId)) {
            return response()->json([
                'success' => false,
                'errors' => ['employeeId' => ["Unknown employee {$employeeId}."]],
            ], 422);
        }

        return response()->json($this->mirror->merge(
            $employeeId,
            (string) $request->input('attDate'),
            $this->stringOrNull($request->input('inTime')),
            $this->stringOrNull($request->input('outTime')),
            (string) ($this->stringOrNull($request->input('requestType')) ?? 'self_punch'),
            $this->floatOrNull($request->input('lat')),
            $this->floatOrNull($request->input('lng')),
            $this->stringOrNull($request->input('address')),
            $this->floatOrNull($request->input('inLat')),
            $this->floatOrNull($request->input('inLng')),
            $this->stringOrNull($request->input('inAddress')),
            $this->floatOrNull($request->input('outLat')),
            $this->floatOrNull($request->input('outLng')),
            $this->stringOrNull($request->input('outAddress')),
        ), 200);
    }

    private function floatOrNull(mixed $value): ?float
    {
        return is_numeric($value) ? (float) $value : null;
    }

    private function stringOrNull(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}
