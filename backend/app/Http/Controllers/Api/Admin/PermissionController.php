<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Spatie\Permission\Models\Permission;

class PermissionController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json(Permission::query()->orderBy('name')->paginate(50));
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255', 'unique:permissions,name'],
        ]);

        $permission = Permission::query()->create([
            'name' => $validated['name'],
            'guard_name' => 'api',
        ]);

        return response()->json($permission, 201);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $permission = Permission::query()->findOrFail($id);
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255', 'unique:permissions,name,'.$permission->id],
        ]);
        $permission->update(['name' => $validated['name']]);

        return response()->json($permission->fresh());
    }

    public function destroy(string $id): JsonResponse
    {
        Permission::query()->findOrFail($id)->delete();

        return response()->json(['message' => 'Deleted']);
    }
}
