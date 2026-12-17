<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\ZKTeco\ZktecoReclaimProgress;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class ZktecoVrTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->seed(PermissionSeeder::class);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function test_guest_get_to_vr_redirects_to_login(): void
    {
        $this->get('/zkteco-vr.php')->assertRedirect('/login');
    }

    public function test_user_without_maintenance_permission_cannot_open_vr(): void
    {
        $user = User::factory()->create();
        $role = Role::query()->create(['name' => 'Dashboard Viewer Only Vr', 'guard_name' => 'web']);
        $role->givePermissionTo('zkteco.dashboard.view');
        $user->assignRole($role);

        $this->actingAs($user)
            ->get('/zkteco-vr.php')
            ->assertForbidden();
    }

    public function test_super_admin_post_starts_vr_spawn_and_stays_on_vr(): void
    {
        $user = User::factory()->create([
            'is_super_admin' => true,
            'is_admin' => true,
        ]);
        $user->assignRole(Role::findByName('Super Admin', 'web'));

        $called = false;
        $this->app->instance('zkteco.vr.spawn', function () use (&$called) {
            $called = true;

            return true;
        });

        $response = $this->actingAs($user)
            ->from('/zkteco-vr.php')
            ->post('/zkteco-vr.php', [
                'reclaim_acknowledged' => '1',
            ]);

        $response->assertRedirect('/zkteco-vr.php')
            ->assertSessionHas('status');
        $location = (string) $response->headers->get('Location');
        $this->assertStringNotContainsString('zkteco-vr.php/zkteco-vr.php', $location);
        $this->assertTrue($called);
    }

    public function test_reclaim_force_on_sqlite_writes_done_snapshot_without_vacuum(): void
    {
        $this->assertSame(0, Artisan::call('zkteco:reclaim-raw-log-disk', ['--force' => true]));
        $this->assertStringContainsString('PostgreSQL-only', Artisan::output());

        $snap = app(ZktecoReclaimProgress::class)->snapshot();
        $this->assertSame('done', $snap['stage']);
        $this->assertStringContainsString('PostgreSQL-only', (string) $snap['message']);
    }
}
