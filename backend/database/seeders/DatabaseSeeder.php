<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\Models\Role;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Seeders every deployment needs.
     *
     * `MarketingCompanySeeder` is here because the company master is
     * reference data this application owns, not something an admin curates
     * through the UI. Leaving it out meant `db:seed --force` — which every
     * deploy script runs — left `mkt_companies` empty, so the mobile pickers
     * offered only the Sales org master even though the curated 93-company
     * list was committed and tested here.
     */
    public function run(): void
    {
        $this->call(PermissionSeeder::class);
        $this->call(DeviceModelSeeder::class);
        $this->call(MobileAppEndpointConfigSeeder::class);
        $this->call(MarketingCompanySeeder::class);

        $admin = User::query()->updateOrCreate([
            'email' => 'superadmin@gmail.com',
        ], [
            'name' => 'Super Admin',
            'password' => Hash::make('ts@87654321'),
            'status' => true,
            'is_admin' => true,
            'is_super_admin' => true,
        ]);

        foreach (['web', 'api'] as $guard) {
            $role = Role::query()->where('name', 'Super Admin')->where('guard_name', $guard)->first();
            if ($role) {
                $admin->assignRole($role);
            }
        }
    }
}
