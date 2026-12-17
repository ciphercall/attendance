<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

class UserController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = User::query()->with('roles')->latest();
        if ($request->filled('search')) {
            $search = $request->string('search');
            $query->where(fn ($q) => $q
                ->where('name', 'like', "%{$search}%")
                ->orWhere('email', 'like', "%{$search}%"));
        }

        return response()->json($query->paginate((int) $request->input('limit', 20)));
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'unique:users,email'],
            'password' => ['required', 'string', 'min:6'],
            'role_ids' => ['array'],
            'role_ids.*' => ['integer'],
        ]);

        $validated['password'] = Hash::make($validated['password']);
        $user = User::query()->create($validated);
        if (! empty($validated['role_ids'])) {
            $user->syncRoles($validated['role_ids']);
        }

        return response()->json($user->load('roles'), 201);
    }

    public function show(User $user): JsonResponse
    {
        return response()->json($user->load('roles'));
    }

    public function update(Request $request, User $user): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'email' => ['sometimes', 'required', 'email', 'unique:users,email,'.$user->id],
            'password' => ['nullable', 'string', 'min:6'],
            'role_ids' => ['sometimes', 'array'],
            'role_ids.*' => ['integer'],
            'status' => ['sometimes', 'boolean'],
        ]);

        if (! empty($validated['password'])) {
            $validated['password'] = Hash::make($validated['password']);
        } else {
            unset($validated['password']);
        }

        if (array_key_exists('role_ids', $validated)) {
            $user->syncRoles($validated['role_ids'] ?? []);
            unset($validated['role_ids']);
        }
        $user->update($validated);

        return response()->json($user->fresh()->load('roles'));
    }

    public function destroy(User $user): JsonResponse
    {
        $user->delete();

        return response()->json(['message' => 'Deleted']);
    }

    public function list(Request $request): JsonResponse
    {
        return $this->index($request);
    }

    public function single(string $id): JsonResponse
    {
        return $this->show(User::query()->findOrFail($id));
    }

    public function updateStatus(Request $request, string $id): JsonResponse
    {
        $request->validate(['status' => ['required', 'boolean']]);
        $user = User::query()->findOrFail($id);
        $user->update(['status' => $request->boolean('status')]);

        return response()->json(['message' => 'Status updated', 'data' => $user->fresh()]);
    }
}
