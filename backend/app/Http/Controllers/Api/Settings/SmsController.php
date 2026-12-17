<?php

namespace App\Http\Controllers\Api\Settings;

use App\Http\Controllers\Controller;
use App\Models\SmsConfig;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SmsController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json(SmsConfig::query()->latest()->get());
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'provider' => ['required', 'string'],
            'api_key' => ['nullable', 'string'],
            'sender' => ['nullable', 'string'],
            'is_active' => ['boolean'],
        ]);

        return response()->json(SmsConfig::query()->create($validated), 201);
    }

    public function show(string $id): JsonResponse
    {
        return response()->json(SmsConfig::query()->findOrFail($id));
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $model = SmsConfig::query()->findOrFail($id);
        $validated = $request->validate([
            'provider' => ['sometimes', 'required', 'string'],
            'api_key' => ['nullable', 'string'],
            'sender' => ['nullable', 'string'],
            'is_active' => ['boolean'],
        ]);
        $model->update($validated);

        return response()->json($model->fresh());
    }

    public function destroy(string $id): JsonResponse
    {
        SmsConfig::query()->findOrFail($id)->delete();

        return response()->json(['message' => 'Deleted']);
    }

    public function statusUpdate(string $id, Request $request): JsonResponse
    {
        $request->validate(['status' => ['required', 'boolean']]);
        $model = SmsConfig::query()->findOrFail($id);
        $model->update(['is_active' => $request->boolean('status')]);

        return response()->json(['message' => 'Status updated', 'data' => $model->fresh()]);
    }
}
