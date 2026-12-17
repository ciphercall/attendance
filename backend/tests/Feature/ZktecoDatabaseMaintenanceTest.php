<?php

namespace Tests\Feature;

use App\Livewire\Zkteco\ZktecoDashboardPage;
use App\Models\User;
use App\Models\ZktecoAccessEvent;
use App\Models\ZktecoDeviceCommand;
use App\Models\ZktecoDeviceStatus;
use App\Models\ZktecoDeviceUser;
use App\Models\ZktecoRawLog;
use App\Services\ZKTeco\ZktecoDatabaseMaintenanceService;
use App\Services\ZKTeco\ZktecoPruneProcess;
use App\Services\ZKTeco\ZktecoPruneProgress;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class ZktecoDatabaseMaintenanceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->seed(PermissionSeeder::class);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        config([
            'zkteco.retention.raw_log_days' => 30,
            'zkteco.retention.access_event_days' => 180,
            'zkteco.retention.device_status_days' => 30,
            'zkteco.retention.command_days' => 30,
            'zkteco.retention.default_purge_days' => 30,
            'zkteco.raw_log.processed_metadata_grace_hours' => 48,
            'zkteco.raw_log.heartbeat_retention_hours' => 48,
        ]);
    }

    public function test_storage_overview_returns_expected_tables(): void
    {
        $beforeCount = ZktecoRawLog::query()->count();

        ZktecoRawLog::query()->create([
            'device_sn' => 'SN-MAINT-TEST',
            'endpoint' => '/iclock/ping',
            'method' => 'GET',
            'ip' => '127.0.0.1',
        ]);
        ZktecoRawLog::query()->create([
            'device_sn' => 'SN-BODY-COUNT',
            'endpoint' => '/iclock/querydata',
            'method' => 'POST',
            'raw_body' => 'not a punch',
        ]);

        $overview = app(ZktecoDatabaseMaintenanceService::class)->storageOverview();

        $this->assertArrayHasKey('database', $overview);
        $this->assertArrayHasKey('tables', $overview);
        $this->assertArrayHasKey('lifecycle', $overview);
        $this->assertArrayHasKey('leftover_body_rows', $overview['lifecycle']);
        $this->assertArrayHasKey('stored_body_rows', $overview['lifecycle']);
        $this->assertSame(1, $overview['lifecycle']['stored_body_rows']);
        $this->assertEqualsCanonicalizing(
            ['zkteco_raw_logs', 'zkteco_access_events', 'zkteco_device_statuses', 'zkteco_device_commands'],
            collect($overview['tables'])->pluck('table')->all()
        );
        $this->assertSame(
            $beforeCount + 2,
            collect($overview['tables'])->firstWhere('table', 'zkteco_raw_logs')['row_count']
        );
    }

    public function test_preview_optimize_counts_only_retention_rows(): void
    {
        Carbon::setTestNow('2026-06-20 12:00:00');

        ZktecoRawLog::query()->create([
            'device_sn' => 'SN-1',
            'endpoint' => '/iclock/ping',
            'method' => 'GET',
            'ip' => '127.0.0.1',
        ])->forceFill([
            'created_at' => now()->subDays(45),
            'updated_at' => now()->subDays(45),
        ])->save();

        ZktecoRawLog::query()->create([
            'device_sn' => 'SN-1',
            'endpoint' => '/iclock/ping',
            'method' => 'GET',
            'ip' => '127.0.0.1',
        ])->forceFill([
            'created_at' => now()->subDays(5),
            'updated_at' => now()->subDays(5),
        ])->save();

        ZktecoDeviceStatus::query()->create([
            'status_hash' => hash('sha256', 'old-status'),
            'device_sn' => 'SN-1',
            'status_time' => now()->subDays(45),
        ]);

        ZktecoDeviceCommand::query()->create([
            'device_sn' => 'SN-1',
            'command_template' => 'DATA QUERY USERINFO',
            'status' => 'acked',
        ])->forceFill([
            'created_at' => now()->subDays(45),
            'updated_at' => now()->subDays(45),
        ])->save();

        ZktecoDeviceCommand::query()->create([
            'device_sn' => 'SN-1',
            'command_template' => 'DATA QUERY USERINFO',
            'status' => 'pending',
        ])->forceFill([
            'created_at' => now()->subDays(45),
            'updated_at' => now()->subDays(45),
        ])->save();

        ZktecoAccessEvent::query()->create([
            'event_hash' => hash('sha256', 'old-event'),
            'device_sn' => 'SN-1',
            'pin' => 100,
            'event_time' => now()->subDays(120),
            'event_label' => 'Normal Punch Open',
            'event_category' => 'access',
        ]);

        $preview = app(ZktecoDatabaseMaintenanceService::class)->preview(
            ZktecoDatabaseMaintenanceService::MODE_OPTIMIZE
        );

        $this->assertSame(1, $preview['counts']['zkteco_raw_logs']);
        $this->assertSame(1, $preview['counts']['zkteco_device_statuses']);
        $this->assertSame(1, $preview['counts']['zkteco_device_commands']);
        $this->assertArrayNotHasKey('zkteco_access_events', $preview['counts']);
    }

    public function test_preview_older_than_days_counts_all_analytics_tables(): void
    {
        Carbon::setTestNow('2026-06-20 12:00:00');

        ZktecoRawLog::query()->create([
            'device_sn' => 'SN-1',
            'endpoint' => '/iclock/ping',
            'method' => 'GET',
            'ip' => '127.0.0.1',
        ])->forceFill([
            'created_at' => now()->subDays(31),
            'updated_at' => now()->subDays(31),
        ])->save();

        ZktecoAccessEvent::query()->create([
            'event_hash' => hash('sha256', 'old-event-2'),
            'device_sn' => 'SN-1',
            'pin' => 101,
            'event_time' => now()->subDays(31),
            'event_label' => 'Normal Punch Open',
            'event_category' => 'access',
        ]);

        $preview = app(ZktecoDatabaseMaintenanceService::class)->preview(
            ZktecoDatabaseMaintenanceService::MODE_OLDER_THAN_DAYS,
            ['days' => 30]
        );

        $this->assertSame(1, $preview['counts']['zkteco_raw_logs']);
        $this->assertSame(1, $preview['counts']['zkteco_access_events']);
    }

    public function test_run_deletes_old_rows_and_preserves_recent_data_and_device_users(): void
    {
        Carbon::setTestNow('2026-06-20 12:00:00');

        $oldLog = ZktecoRawLog::query()->create([
            'device_sn' => 'SN-1',
            'endpoint' => '/iclock/ping',
            'method' => 'GET',
            'ip' => '127.0.0.1',
        ]);
        $oldLog->forceFill([
            'created_at' => now()->subDays(31),
            'updated_at' => now()->subDays(31),
        ])->save();

        $recentLog = ZktecoRawLog::query()->create([
            'device_sn' => 'SN-1',
            'endpoint' => '/iclock/ping',
            'method' => 'GET',
            'ip' => '127.0.0.1',
        ]);
        $recentLog->forceFill([
            'created_at' => now()->subDays(10),
            'updated_at' => now()->subDays(10),
        ])->save();

        ZktecoDeviceUser::query()->create([
            'device_sn' => 'SN-1',
            'sector_id' => 1,
            'employee_id' => 10,
            'pin' => 10,
            'name' => 'Keep Me',
            'status' => 'active',
        ]);

        $result = app(ZktecoDatabaseMaintenanceService::class)->run(
            ZktecoDatabaseMaintenanceService::MODE_OLDER_THAN_DAYS,
            ['days' => 30]
        );

        $this->assertSame(1, $result['deleted']['zkteco_raw_logs']);
        $this->assertDatabaseMissing('zkteco_raw_logs', ['id' => $oldLog->id]);
        $this->assertDatabaseHas('zkteco_raw_logs', ['id' => $recentLog->id]);
        $this->assertDatabaseHas('zkteco_device_users', ['name' => 'Keep Me']);
    }

    public function test_prune_command_pretend_reports_expected_counts(): void
    {
        Carbon::setTestNow('2026-06-20 12:00:00');

        ZktecoRawLog::query()->create([
            'device_sn' => 'SN-1',
            'endpoint' => '/iclock/ping',
            'method' => 'GET',
            'ip' => '127.0.0.1',
        ])->forceFill([
            'created_at' => now()->subDays(45),
            'updated_at' => now()->subDays(45),
        ])->save();

        ZktecoAccessEvent::query()->create([
            'event_hash' => hash('sha256', 'old-event-3'),
            'device_sn' => 'SN-1',
            'pin' => 102,
            'event_time' => now()->subDays(200),
            'event_label' => 'Normal Punch Open',
            'event_category' => 'access',
        ]);

        $this->artisan('zkteco:prune-data', ['--pretend' => true])
            ->expectsOutputToContain('zkteco_raw_logs')
            ->expectsOutputToContain('zkteco_access_events')
            ->expectsOutputToContain('stored raw_body values that would be nulled')
            ->assertExitCode(0);
    }

    public function test_scheduled_preview_with_empty_options_includes_raw_logs_and_bodies(): void
    {
        Carbon::setTestNow('2026-06-20 12:00:00');
        config([
            'zkteco.retention.raw_log_days' => 2,
            'zkteco.retention.access_event_days' => 90,
        ]);

        $oldLog = ZktecoRawLog::query()->create([
            'device_sn' => 'SN-EMPTY-PREVIEW',
            'endpoint' => '/iclock/cdata',
            'method' => 'POST',
            'ip' => '127.0.0.1',
        ]);
        $oldLog->forceFill([
            'created_at' => now()->subDays(3),
            'updated_at' => now()->subDays(3),
        ])->save();

        ZktecoRawLog::query()->create([
            'device_sn' => 'SN-EMPTY-BODY',
            'endpoint' => '/iclock/querydata',
            'method' => 'POST',
            'raw_body' => 'transaction pin=1 time_second=1',
        ]);

        $preview = app(ZktecoDatabaseMaintenanceService::class)->preview(
            ZktecoDatabaseMaintenanceService::MODE_SCHEDULED,
            []
        );

        $this->assertArrayHasKey('zkteco_raw_logs', $preview['counts']);
        $this->assertSame(1, $preview['counts']['zkteco_raw_logs']);
        $this->assertArrayHasKey('bodies', $preview);
        $this->assertArrayHasKey('leftover', $preview['bodies']);
        $this->assertSame(1, $preview['bodies']['remaining']);
        $this->assertSame(2, app(ZktecoDatabaseMaintenanceService::class)->scheduledOptions()['raw_days']);
    }

    public function test_user_without_maintenance_permission_cannot_run_cleanup(): void
    {
        $user = User::factory()->create();
        $role = Role::query()->create(['name' => 'Dashboard Viewer Only', 'guard_name' => 'web']);
        $role->givePermissionTo('zkteco.dashboard.view');
        $user->assignRole($role);

        Livewire::actingAs($user)
            ->test(ZktecoDashboardPage::class)
            ->call('previewMaintenance')
            ->assertForbidden();
    }

    public function test_dashboard_shows_idle_prune_bar_with_details_closed(): void
    {
        $user = User::factory()->create([
            'is_super_admin' => true,
            'is_admin' => true,
        ]);
        $user->assignRole(Role::findByName('Super Admin', 'web'));

        Livewire::actingAs($user)
            ->test(ZktecoDashboardPage::class)
            ->assertSee('Daily prune idle')
            ->assertSee('Stored bodies:')
            ->assertDontSee('Optimize temporary data')
            ->assertDontSee('Purge stored bodies')
            ->assertDontSee('Delete data older than')
            ->assertDontSee('Run daily prune');
    }

    public function test_dashboard_shows_active_prune_percent_with_details_closed(): void
    {
        app(ZktecoPruneProgress::class)->stage('backfill', 35000, 100000);

        $user = User::factory()->create([
            'is_super_admin' => true,
            'is_admin' => true,
        ]);
        $user->assignRole(Role::findByName('Super Admin', 'web'));

        Livewire::actingAs($user)
            ->test(ZktecoDashboardPage::class)
            ->assertSee('Backfilling leftover packets')
            ->assertSee('25%')
            ->assertSee('35,000')
            ->assertDontSee('Run daily prune');
    }

    public function test_super_admin_can_preview_and_queue_daily_prune(): void
    {
        Carbon::setTestNow('2026-06-20 12:00:00');

        $log = ZktecoRawLog::query()->create([
            'device_sn' => 'SN-LIVEWIRE-PRUNE',
            'endpoint' => '/iclock/ping',
            'method' => 'GET',
            'ip' => '127.0.0.1',
        ]);
        $log->forceFill([
            'created_at' => now()->subDays(45),
            'updated_at' => now()->subDays(45),
        ])->save();

        ZktecoRawLog::query()->create([
            'device_sn' => 'SN-LIVEWIRE-BODY',
            'endpoint' => '/iclock/querydata',
            'method' => 'POST',
            'raw_body' => 'transaction pin=1 time_second=1',
        ]);

        $user = User::factory()->create([
            'is_super_admin' => true,
            'is_admin' => true,
        ]);
        $user->assignRole(Role::findByName('Super Admin', 'web'));

        $component = Livewire::actingAs($user)
            ->test(ZktecoDashboardPage::class)
            ->set('maintenancePanelOpen', true)
            ->assertSee('Run daily prune')
            ->assertDontSee('Purge stored bodies')
            ->call('previewMaintenance')
            ->assertSet('maintenanceMode', ZktecoDatabaseMaintenanceService::MODE_SCHEDULED)
            ->assertSet('maintenancePreview.mode', ZktecoDatabaseMaintenanceService::MODE_SCHEDULED)
            ->assertSet('maintenancePreview.counts.zkteco_raw_logs', 1)
            ->assertSet('maintenancePreview.bodies.remaining', 1)
            ->assertSee('stored bodies would be nulled')
            ->call('openMaintenanceConfirm')
            ->set('maintenanceAcknowledged', true)
            ->assertSee('/zkteco-pc.php')
            ->assertSee('Confirm & Run');

        $spawn = \Mockery::mock(ZktecoPruneProcess::class)->makePartial();
        $spawn->shouldReceive('startDetached')->once()->andReturn(true);
        $this->app->instance(ZktecoPruneProcess::class, $spawn);

        $component->call('runMaintenance')
            ->assertSet('maintenancePreview', null)
            ->assertSet('showMaintenanceConfirm', false);

        $this->assertDatabaseHas('zkteco_raw_logs', ['id' => $log->id]);
        $snap = app(ZktecoPruneProgress::class)->snapshot();
        $this->assertSame('queued', $snap['stage']);
        $this->assertTrue($snap['active']);
    }

    public function test_preview_is_blocked_while_prune_is_active(): void
    {
        app(ZktecoPruneProgress::class)->stage('vacuum', 0, 1);

        $user = User::factory()->create([
            'is_super_admin' => true,
            'is_admin' => true,
        ]);
        $user->assignRole(Role::findByName('Super Admin', 'web'));

        Livewire::actingAs($user)
            ->test(ZktecoDashboardPage::class)
            ->set('maintenancePanelOpen', true)
            ->call('previewMaintenance')
            ->assertSet('maintenancePreview', null);
    }

    public function test_aborted_bar_shows_fallback_when_cache_has_no_abort_reason(): void
    {
        Carbon::setTestNow('2026-08-18 16:00:00');
        Cache::put(ZktecoPruneProgress::CACHE_KEY, [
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

        Livewire::actingAs($user)
            ->test(ZktecoDashboardPage::class)
            ->assertSee('Daily prune aborted')
            ->assertSee('No abort reason recorded (stale worker or killed job).')
            ->assertSee('Started ');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }
}
