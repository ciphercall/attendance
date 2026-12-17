<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\UserActivity;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class UserActivityController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = UserActivity::query()->latest();
        if ($request->filled('userId')) {
            $query->where('user_id', $request->integer('userId'));
        }

        return response()->json($query->paginate((int) $request->input('limit', 20)));
    }

    public function show(string $id): JsonResponse
    {
        return response()->json(UserActivity::query()->findOrFail($id));
    }

    public function destroy(): JsonResponse
    {
        UserActivity::query()->delete();

        return response()->json(['message' => 'Deleted']);
    }
}
