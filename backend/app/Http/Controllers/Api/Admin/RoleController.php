<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

class RoleController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json(Role::query()->with('permissions')->latest()->paginate(20));
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255', 'unique:roles,name'],
            'permission_ids' => ['array'],
            'permission_ids.*' => ['integer'],
        ]);

        $role = Role::query()->create(['name' => $validated['name'], 'guard_name' => 'api']);
        if (! empty($validated['permission_ids'])) {
            $role->syncPermissions(Permission::query()->whereIn('id', $validated['permission_ids'])->pluck('name'));
        }

        return response()->json($role->load('permissions'), 201);
    }

    public function show(Role $role): JsonResponse
    {
        return response()->json($role->load('permissions'));
    }

    public function update(Request $request, Role $role): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255', 'unique:roles,name,'.$role->id],
            'permission_ids' => ['sometimes', 'array'],
            'permission_ids.*' => ['integer'],
        ]);
        $role->update(['name' => $validated['name']]);
        if (array_key_exists('permission_ids', $validated)) {
            $role->syncPermissions(Permission::query()->whereIn('id', $validated['permission_ids'])->pluck('name'));
        }

        return response()->json($role->fresh()->load('permissions'));
    }

    public function destroy(Role $role): JsonResponse
    {
        $role->delete();

        return response()->json(['message' => 'Deleted']);
    }

    public function getRoles(): JsonResponse
    {
        return response()->json(Role::query()->with('permissions')->orderBy('name')->get());
    }

    public function singleRole(string $id): JsonResponse
    {
        return response()->json(Role::query()->with('permissions')->findOrFail($id));
    }
}
