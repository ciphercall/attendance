<?php

namespace Tests\Feature;

use App\Models\AttendanceDevice;
use App\Models\User;
use App\Models\UserManagesSector;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class AccessControlTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
    }

    public function test_super_admin_can_access_dashboard(): void
    {
        $user = User::factory()->create([
            'email' => 'admin@example.com',
            'password' => Hash::make('password'),
            'is_super_admin' => true,
        ]);

        $response = $this->actingAs($user)->get('/dashboard');
        $response->assertRedirect('/zkteco/dashboard');
        $this->actingAs($user)->get('/zkteco/dashboard')->assertOk();
    }

    public function test_user_without_permission_is_blocked_from_dashboard(): void
    {
        $user = User::factory()->create([
            'email' => 'limited@example.com',
            'password' => Hash::make('password'),
        ]);

        $response = $this->actingAs($user)->get('/dashboard');
        $response->assertRedirect('/zkteco/dashboard');
        $this->actingAs($user)->get('/zkteco/dashboard')->assertForbidden();
    }

    public function test_role_permission_grants_dashboard_access(): void
    {
        $user = User::factory()->create([
            'email' => 'viewer@example.com',
            'password' => Hash::make('password'),
        ]);

        $role = Role::query()->where('name', 'Dashboard Viewer')->where('guard_name', 'web')->first()
            ?? Role::query()->create(['name' => 'Dashboard Viewer', 'guard_name' => 'web']);

        $role->givePermissionTo('zkteco.dashboard.view');
        $user->assignRole($role);

        $response = $this->actingAs($user)->get('/dashboard');
        $response->assertRedirect('/zkteco/dashboard');
        $this->actingAs($user)->get('/zkteco/dashboard')->assertOk();
    }

    public function test_sector_scoped_user_only_sees_managed_devices(): void
    {
        $sectorA = 101;
        $sectorB = 102;

        AttendanceDevice::query()->create([
            'device_name' => 'Device A',
            'device_type' => 'android',
            'sector_id' => $sectorA,
            'status' => 'approved',
        ]);

        AttendanceDevice::query()->create([
            'device_name' => 'Device B',
            'device_type' => 'android',
            'sector_id' => $sectorB,
            'status' => 'approved',
        ]);

        $user = User::factory()->create([
            'email' => 'sector-user@example.com',
            'password' => Hash::make('password'),
        ]);

        $role = Role::query()->create(['name' => 'Device Viewer', 'guard_name' => 'web']);
        $role->givePermissionTo('attendance.devices.view');
        $user->assignRole($role);

        UserManagesSector::query()->create([
            'user_id' => $user->id,
            'sector_id' => $sectorA,
        ]);

        $response = $this->actingAs($user)->get('/machines-attendance/attendance-devices');

        $response->assertOk();
        $response->assertSee('Device A');
        $response->assertDontSee('Device B');
    }

    public function test_api_me_returns_permissions_and_managed_sectors(): void
    {
        $user = User::factory()->create([
            'email' => 'api-user@example.com',
            'password' => Hash::make('password'),
            'is_super_admin' => true,
        ]);

        $token = auth('api')->login($user);

        $response = $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/v1/get-my-info');

        $response->assertOk()
            ->assertJsonStructure([
                'user' => ['permissions', 'managed_sector_ids'],
            ]);
    }
}
