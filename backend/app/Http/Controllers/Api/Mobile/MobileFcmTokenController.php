<?php

namespace App\Http\Controllers\Api\Mobile;

use App\Http\Controllers\Controller;
use App\Models\MobileFcmToken;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

class MobileFcmTokenController extends Controller
{
    public function store(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'employee_id' => 'required|integer|min:1',
            'fcm_token' => 'required|string|max:500',
            'device_id' => 'nullable|string|max:150',
            'geo_tracking_enabled' => 'nullable|boolean',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'errors' => $validator->errors(),
            ], 422);
        }

        $employeeId = (int) $request->input('employee_id');
        $token = (string) $request->input('fcm_token');

        $row = MobileFcmToken::query()->updateOrCreate(
            [
                'employee_id' => $employeeId,
                'fcm_token' => $token,
            ],
            [
                'device_id' => $request->input('device_id'),
                'geo_tracking_enabled' => (bool) $request->input('geo_tracking_enabled', false),
                'last_seen_at' => now(),
            ],
        );

        return response()->json([
            'success' => true,
            'message' => 'FCM token registered successfully.',
            'token' => [
                'id' => $row->id,
                'employeeId' => $row->employee_id,
                'geoTrackingEnabled' => $row->geo_tracking_enabled,
            ],
        ], 201);
    }
}
