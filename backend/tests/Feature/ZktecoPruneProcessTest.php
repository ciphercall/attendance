<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\ZKTeco\ZktecoPruneProcess;
use App\Services\ZKTeco\ZktecoPruneProgress;
use Database\Seeders\PermissionSeeder;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class ZktecoPruneProcessTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->seed(PermissionSeeder::class);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function test_guest_post_to_start_prune_redirects_to_login(): void
    {
        $this->post('/zkteco-start-prune.php', [
            'maintenance_acknowledged' => '1',
        ])->assertRedirect(route('login'));
    }

    public function test_user_without_maintenance_permission_cannot_start_prune(): void
    {
        $user = User::factory()->create();
        $role = Role::query()->create(['name' => 'Dashboard Viewer Only Process', 'guard_name' => 'web']);
        $role->givePermissionTo('zkteco.dashboard.view');
        $user->assignRole($role);

        $this->actingAs($user)
            ->post('/zkteco-start-prune.php', [
                'maintenance_acknowledged' => '1',
            ])
            ->assertForbidden();
    }

    public function test_super_admin_post_starts_detached_process_and_sets_queued(): void
    {
        $user = User::factory()->create([
            'is_super_admin' => true,
            'is_admin' => true,
        ]);
        $user->assignRole(Role::findByName('Super Admin', 'web'));

        $spawn = \Mockery::mock(ZktecoPruneProcess::class)->makePartial();
        $spawn->shouldReceive('startDetached')->once()->andReturn(true);
        $this->app->instance(ZktecoPruneProcess::class, $spawn);

        $this->actingAs($user)
            ->from('/zkteco/dashboard')
            ->post('/zkteco-start-prune.php', [
                'maintenance_acknowledged' => '1',
            ])
            ->assertRedirect(route('zkteco.dashboard'))
            ->assertSessionHas('status');

        $snap = app(ZktecoPruneProgress::class)->snapshot();
        $this->assertSame('queued', $snap['stage']);
        $this->assertTrue($snap['active']);
    }

    public function test_overlay_progress_uses_fallback_when_abort_reason_missing(): void
    {
        Carbon::setTestNow('2026-08-18 16:05:00');
        Cache::put(ZktecoPruneProgress::CACHE_KEY, [
            'stage' => 'aborted',
            'current' => 1,
            'total' => 1,
            'message' => 'Daily prune aborted',
            'started_at' => now()->toIso8601String(),
            'updated_at' => now()->toIso8601String(),
        ], ZktecoPruneProgress::TTL_SECONDS);

        $overlaid = ZktecoPruneProcess::overlayProgress([
            'stage' => 'aborted',
            'stage_label' => 'Daily prune aborted',
            'abort_reason' => null,
            'abort_reason_label' => null,
        ]);

        $this->assertSame('aborted', $overlaid['stage']);
        $this->assertSame(ZktecoPruneProcess::MISSING_ABORT_REASON, $overlaid['abort_reason_label']);
        $this->assertNotNull($overlaid['started_at_label']);
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', (string) $overlaid['started_at_label']);
        $this->assertFalse($overlaid['active']);

        Carbon::setTestNow();
    }

    public function test_scheduled_prune_runs_in_background(): void
    {
        $event = collect(app(Schedule::class)->events())->first(function ($scheduled) {
            $command = (string) ($scheduled->command ?? '');

            return str_contains($command, 'zkteco:prune-data');
        });

        $this->assertNotNull($event);
        $this->assertTrue($event->withoutOverlapping);
        $this->assertTrue($event->runInBackground);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        Cache::flush();
        parent::tearDown();
    }
}
