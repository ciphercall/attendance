<?php

namespace App\Http\Controllers\Api\Mobile;

use App\Http\Controllers\Controller;
use App\Models\MobileLocationPing;
use App\Services\Geo\AddressNormalizer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

class MobileGeoLocationController extends Controller
{
    public function __construct(private readonly AddressNormalizer $normalizer) {}

    public function index(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'employee_id' => 'required|integer|min:1',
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
        $query = MobileLocationPing::query()
            ->where('employee_id', $employeeId)
            ->orderByDesc('captured_at');

        if ($request->filled('from') && $request->filled('to')) {
            $query->whereBetween('captured_at', [
                $request->input('from'),
                $request->input('to'),
            ]);
        }

        $records = $query
            ->limit((int) $request->input('limit', 100))
            ->get()
            ->map(fn (MobileLocationPing $row) => $this->transform($row));

        return response()->json([
            'success' => true,
            'message' => 'Geo location history fetched successfully.',
            'records' => $records,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'employee_id' => 'required|integer|min:1',
            'lat' => 'required|numeric|between:-90,90',
            'lng' => 'required|numeric|between:-180,180',
            'address' => 'nullable|string|max:500',
            'accuracy_m' => 'nullable|numeric|min:0',
            'captured_at' => 'nullable|date',
            'device_id' => 'nullable|string|max:150',
            'source' => 'nullable|string|in:foreground,background,fcm_wake,manual',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'errors' => $validator->errors(),
            ], 422);
        }

        $ping = MobileLocationPing::query()->create([
            'employee_id' => (int) $request->input('employee_id'),
            'lat' => (float) $request->input('lat'),
            'lng' => (float) $request->input('lng'),
            'address' => $request->input('address'),
            'accuracy_m' => $request->input('accuracy_m'),
            'captured_at' => $request->input('captured_at') ?? now(),
            'device_id' => $request->input('device_id'),
            'source' => $request->input('source', 'foreground'),
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Geo location recorded successfully.',
            'ping' => $this->transform($ping),
        ], 201);
    }

    /**
     * Mobile API payload. The raw `address` column stays exactly as the device
     * sent it; `addressDisplay` and `coords` are additive, display-only fields
     * so older clients keep working unchanged.
     *
     * @return array<string, mixed>
     */
    private function transform(MobileLocationPing $row): array
    {
        return [
            'id' => $row->id,
            'employeeId' => $row->employee_id,
            'lat' => $row->lat,
            'lng' => $row->lng,
            'address' => $row->address,
            'addressDisplay' => $this->normalizer->clean($row->address),
            'coords' => $this->normalizer->formatCoords($row->lat, $row->lng),
            'accuracyM' => $row->accuracy_m,
            'capturedAt' => $row->captured_at?->format('Y-m-d H:i:s'),
            'deviceId' => $row->device_id,
            'source' => $row->source,
        ];
    }
}
