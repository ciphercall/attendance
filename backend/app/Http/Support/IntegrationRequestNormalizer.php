<?php

namespace App\Http\Support;

use Illuminate\Http\Request;

class IntegrationRequestNormalizer
{
    public static function normalizeDashboardRequest(Request $request): Request
    {
        $merged = [];

        if ($request->filled('sn') && ! $request->filled('device_sn')) {
            $merged['device_sn'] = $request->input('sn');
        }

        if ($merged === []) {
            return $request;
        }

        $request->merge($merged);

        return $request;
    }

    public static function normalizeEmployeeOptionsRequest(Request $request): Request
    {
        $merged = [];

        if ($request->filled('q') && ! $request->filled('term')) {
            $merged['term'] = $request->input('q');
        }

        if ($merged === []) {
            return $request;
        }

        $request->merge($merged);

        return $request;
    }

    /**
     * @return array<string, mixed>
     */
    public static function normalizeRegistrationPayload(Request $request): array
    {
        return array_filter([
            'device_sn' => $request->input('device_sn') ?? $request->input('deviceSn'),
            'sector_id' => $request->input('sector_id') ?? $request->input('sectorId'),
            'employee_id' => $request->input('employee_id') ?? $request->input('employeeId'),
            'name' => $request->input('name'),
            'privilege' => $request->input('privilege'),
            'card_no' => $request->input('card_no') ?? $request->input('cardNo'),
            'group_id' => $request->input('group_id') ?? $request->input('groupId'),
            'disabled' => $request->has('disabled') ? $request->boolean('disabled') : null,
            'device_password' => $request->input('device_password') ?? $request->input('devicePassword'),
        ], fn ($value) => $value !== null);
    }

    /**
     * @return array<string, mixed>
     */
    public static function normalizeDeviceUserUpdatePayload(Request $request): array
    {
        return array_filter([
            'name' => $request->input('name'),
            'status' => $request->input('status'),
            'privilege' => $request->input('privilege'),
            'card_no' => $request->input('card_no') ?? $request->input('cardNo'),
            'group_id' => $request->input('group_id') ?? $request->input('groupId'),
            'disabled' => $request->has('disabled') ? $request->boolean('disabled') : null,
            'device_password' => $request->input('device_password') ?? $request->input('devicePassword'),
            'sector_id' => $request->input('sector_id') ?? $request->input('sectorId'),
            'employee_id' => $request->input('employee_id') ?? $request->input('employeeId'),
        ], fn ($value) => $value !== null);
    }

}
