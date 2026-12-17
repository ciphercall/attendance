<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

class PermissionSeeder extends Seeder
{
    public function run(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $permissionNames = config('permissions.all', []);
        $guards = ['web', 'api'];

        foreach ($guards as $guard) {
            foreach ($permissionNames as $name) {
                Permission::query()->firstOrCreate([
                    'name' => $name,
                    'guard_name' => $guard,
                ]);
            }

            $superAdmin = Role::query()->firstOrCreate([
                'name' => 'Super Admin',
                'guard_name' => $guard,
            ]);

            $superAdmin->syncPermissions(
                Permission::query()->where('guard_name', $guard)->get()
            );
        }
    }
}
