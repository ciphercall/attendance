<?php

namespace App\Console\Commands;

use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

class ZktecoEnsureSuperAdmin extends Command
{
    protected $signature = 'zkteco:ensure-super-admin {--force-password : Reset password to deployment default}';

    protected $description = 'Ensure default super admin exists and has Super Admin role';

    public function handle(): int
    {
        $email = 'superadmin@gmail.com';
        $password = 'ts@87654321';

        $this->callSilent('db:seed', ['--class' => PermissionSeeder::class, '--force' => true]);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        foreach (['web', 'api'] as $guard) {
            Role::query()->firstOrCreate([
                'name' => 'Super Admin',
                'guard_name' => $guard,
            ]);
        }

        $user = User::query()->where('email', $email)->first();
        if (! $user) {
            $user = User::query()->create([
                'name' => 'Super Admin',
                'email' => $email,
                'password' => Hash::make($password),
                'status' => 1,
                'is_super_admin' => true,
                'is_admin' => true,
            ]);
        } else {
            $updates = [];
            if ($this->option('force-password')) {
                $updates['password'] = Hash::make($password);
            }
            if (! $user->is_super_admin) {
                $updates['is_super_admin'] = true;
            }
            if (! $user->is_admin) {
                $updates['is_admin'] = true;
            }
            if (($user->status ?? 0) !== 1) {
                $updates['status'] = 1;
            }
            if ($updates !== []) {
                $user->forceFill($updates)->save();
            }
        }

        $user->assignRole(Role::findByName('Super Admin', 'web'));

        $this->line('Super admin ensured: superadmin@gmail.com');

        return self::SUCCESS;
    }
}

