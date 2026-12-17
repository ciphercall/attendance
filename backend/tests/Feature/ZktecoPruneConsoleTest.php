<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\ZKTeco\ZktecoPruneProgress;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class ZktecoPruneConsoleTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->seed(PermissionSeeder::class);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function test_guest_get_to_prune_console_redirects_to_login(): void
    {
        $this->get('/zkteco-prune-console.php')->assertRedirect(route('login'));
    }

    public function test_guest_post_to_prune_console_redirects_to_login(): void
    {
        $this->post('/zkteco-prune-console.php', [
            'maintenance_acknowledged' => '1',
        ])->assertRedirect(route('login'));
    }

    public function test_user_without_maintenance_permission_cannot_open_console(): void
    {
        $user = User::factory()->create();
        $role = Role::query()->create(['name' => 'Dashboard Viewer Only Console', 'guard_name' => 'web']);
        $role->givePermissionTo('zkteco.dashboard.view');
        $user->assignRole($role);

        $this->actingAs($user)
            ->get('/zkteco-prune-console.php')
            ->assertForbidden();
    }

    public function test_super_admin_get_shows_fallback_rose_when_abort_reason_missing(): void
    {
        Carbon::setTestNow('2026-08-18 18:00:00');
        Cache::put('zkteco.prune.progress', [
            'stage' => 'aborted',
            'current' => 1,
            'total' => 1,
            'message' => 'Daily prune aborted',
            'started_at' => now()->toIso8601String(),
            'updated_at' => now()->toIso8601String(),
        ], ZktecoPruneProgress::TTL_SECONDS);

        $user = User::factory()->create([
            'is_super_admin' => true,
            'is_admin' => true,
        ]);
        $user->assignRole(Role::findByName('Super Admin', 'web'));

        $this->actingAs($user)
            ->get('/zkteco-prune-console.php')
            ->assertOk()
            ->assertSee('Daily prune aborted')
            ->assertSee('No abort reason recorded (stale worker or killed job).')
            ->assertSee('Started ')
            ->assertSee('class="rose"', false);

        $json = $this->actingAs($user)
            ->getJson('/zkteco-prune-console.php?format=json')
            ->assertOk()
            ->json();

        $this->assertSame('aborted', $json['stage']);
        $this->assertSame(
            'No abort reason recorded (stale worker or killed job).',
            $json['abort_reason_label']
        );
        $this->assertNotNull($json['started_at_label']);
    }

    public function test_super_admin_post_starts_spawn_helper_and_sets_queued(): void
    {
        $user = User::factory()->create([
            'is_super_admin' => true,
            'is_admin' => true,
        ]);
        $user->assignRole(Role::findByName('Super Admin', 'web'));

        $called = false;
        $this->app->instance('zkteco.prune.console.spawn', function () use (&$called) {
            $called = true;

            return true;
        });

        $this->actingAs($user)
            ->from('/zkteco-prune-console.php')
            ->post('/zkteco-prune-console.php', [
                'maintenance_acknowledged' => '1',
            ])
            ->assertRedirect(route('zkteco.dashboard'))
            ->assertSessionHas('status');

        $this->assertTrue($called);
        $raw = Cache::get('zkteco.prune.progress');
        $this->assertIsArray($raw);
        $this->assertSame('queued', $raw['stage']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        Cache::flush();
        parent::tearDown();
    }
}
