<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\LogActivity;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class LogActivityController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = LogActivity::query()->latest();
        if ($request->filled('level')) {
            $query->where('level', $request->string('level'));
        }

        return response()->json($query->paginate((int) $request->input('limit', 20)));
    }

    public function destroy(): JsonResponse
    {
        LogActivity::query()->delete();

        return response()->json(['message' => 'Deleted']);
    }
}
