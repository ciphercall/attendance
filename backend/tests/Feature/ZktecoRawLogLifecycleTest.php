<?php

namespace Tests\Feature;

use App\Models\AttendanceDevice;
use App\Models\ZktecoAccessEvent;
use App\Models\ZktecoDeviceCommand;
use App\Models\ZktecoRawLog;
use App\Services\ZKTeco\AttendanceRepairGate;
use App\Services\ZKTeco\DeviceCommandQueue;
use App\Services\ZKTeco\ZktecoDatabaseMaintenanceService;
use App\Services\ZKTeco\ZktecoPruneProgress;
use App\Services\ZKTeco\ZktecoRawLogLifecycleService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class ZktecoRawLogLifecycleTest extends TestCase
{
    use RefreshDatabase;

    private const DEVICE_SN = 'LIFECYCLE-SN-1';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);

        config([
            'zkteco.raw_log.heartbeat_mode' => 'slim',
            'zkteco.raw_log.purge_body_after_ingest' => true,
            'zkteco.raw_log.processed_metadata_grace_hours' => 48,
            'zkteco.raw_log.heartbeat_retention_hours' => 48,
            'zkteco.dashboard.auto_queue_user_queries' => false,
        ]);
    }

    public function test_heartbeat_record_is_slim_without_raw_body(): void
    {
        $request = Request::create('/iclock/ping?SN=SN-HB-1', 'GET');
        $log = app(ZktecoRawLogLifecycleService::class)->record($request, '/iclock/ping');

        $this->assertSame(ZktecoRawLogLifecycleService::TIER_HEARTBEAT, $log->log_tier);
        $this->assertNull($log->raw_body);
        $this->assertNull($log->headers);
    }

    public function test_mark_processed_nulls_raw_body(): void
    {
        $log = ZktecoRawLog::query()->create([
            'device_sn' => 'SN-1',
            'endpoint' => '/iclock/cdata',
            'method' => 'POST',
            'log_tier' => ZktecoRawLogLifecycleService::TIER_FULL,
            'raw_body' => 'pin=1\tevent=0\ttime=2026-06-20 08:00:00',
            'query_params' => ['table' => 'rtlog', 'SN' => 'SN-1'],
        ]);

        app(ZktecoRawLogLifecycleService::class)->markProcessed($log);
        $log->refresh();

        $this->assertNotNull($log->processed_at);
        $this->assertNotNull($log->body_purged_at);
        $this->assertNull($log->raw_body);
    }

    public function test_lifecycle_cleanup_deletes_processed_metadata_and_old_heartbeats(): void
    {
        Carbon::setTestNow('2026-06-20 12:00:00');

        $processedOld = ZktecoRawLog::query()->create([
            'device_sn' => 'SN-1',
            'endpoint' => '/iclock/cdata',
            'method' => 'POST',
            'log_tier' => ZktecoRawLogLifecycleService::TIER_FULL,
            'processed_at' => now()->subHours(72),
            'body_purged_at' => now()->subHours(72),
        ]);

        $heartbeatOld = ZktecoRawLog::query()->create([
            'device_sn' => 'SN-1',
            'endpoint' => '/iclock/ping',
            'method' => 'GET',
            'log_tier' => ZktecoRawLogLifecycleService::TIER_HEARTBEAT,
        ]);
        $heartbeatOld->forceFill([
            'created_at' => now()->subHours(72),
            'updated_at' => now()->subHours(72),
        ])->save();

        $recentHeartbeat = ZktecoRawLog::query()->create([
            'device_sn' => 'SN-1',
            'endpoint' => '/iclock/ping',
            'method' => 'GET',
            'log_tier' => ZktecoRawLogLifecycleService::TIER_HEARTBEAT,
        ]);

        $result = app(ZktecoDatabaseMaintenanceService::class)->run(
            ZktecoDatabaseMaintenanceService::MODE_LIFECYCLE_CLEANUP
        );

        $this->assertSame(2, $result['total_deleted']);
        $this->assertDatabaseMissing('zkteco_raw_logs', ['id' => $processedOld->id]);
        $this->assertDatabaseMissing('zkteco_raw_logs', ['id' => $heartbeatOld->id]);
        $this->assertDatabaseHas('zkteco_raw_logs', ['id' => $recentHeartbeat->id]);
    }

    public function test_querydata_multi_packet_purges_each_packet_body(): void
    {
        AttendanceDevice::query()->create([
            'device_type' => 'zkteco',
            'device_sn' => self::DEVICE_SN,
            'device_identifier' => self::DEVICE_SN,
            'device_name' => 'Lifecycle Packet Device',
            'sector_id' => 7,
            'status' => 'approved',
        ]);

        app(DeviceCommandQueue::class)->queueUsersQuery(self::DEVICE_SN);

        $this->get('/iclock/getrequest?SN='.self::DEVICE_SN)->assertOk();

        $cmdId = (int) ZktecoDeviceCommand::query()
            ->where('device_sn', self::DEVICE_SN)
            ->where('channel', 'getrequest')
            ->value('cmd_id');

        $this->assertGreaterThan(0, $cmdId);

        $this->call(
            'POST',
            '/iclock/querydata?SN='.self::DEVICE_SN.'&cmdid='.$cmdId.'&type=tabledata&tablename=user&count=2&packcnt=2&packidx=1',
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'text/plain'],
            "user pin=1001\tname=John Doe\tprivilege=0\tcardno=12345\tgroup=1\tdisable=0\n"
        )->assertOk();

        $firstPacketLog = ZktecoRawLog::query()
            ->where('endpoint', '/iclock/querydata')
            ->latest('id')
            ->first();

        $this->assertNotNull($firstPacketLog);
        $this->assertNull($firstPacketLog->raw_body);
        $this->assertNotNull($firstPacketLog->processed_at);

        $this->call(
            'POST',
            '/iclock/querydata?SN='.self::DEVICE_SN.'&cmdid='.$cmdId.'&type=tabledata&tablename=user&count=2&packcnt=2&packidx=2',
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'text/plain'],
            "user pin=1002\tname=Jane Smith\tprivilege=0\tcardno=\tgroup=1\tdisable=0\n"
        )->assertOk();

        $lastPacketLog = ZktecoRawLog::query()
            ->where('endpoint', '/iclock/querydata')
            ->latest('id')
            ->first();

        $this->assertNotNull($lastPacketLog);
        $this->assertNotSame($firstPacketLog->id, $lastPacketLog->id);
        $this->assertNull($lastPacketLog->raw_body);
        $this->assertNotNull($lastPacketLog->processed_at);

        $firstPacketLog->refresh();
        $this->assertNull($firstPacketLog->raw_body);
        $this->assertNotNull($firstPacketLog->processed_at);
    }

    public function test_lifecycle_cleanup_purges_leftover_querydata_bodies(): void
    {
        $log = ZktecoRawLog::query()->create([
            'device_sn' => 'SN-BODY',
            'endpoint' => '/iclock/querydata',
            'method' => 'POST',
            'log_tier' => ZktecoRawLogLifecycleService::TIER_FULL,
            'raw_body' => str_repeat('transaction pin=1 time_second=1 ', 40),
            'query_params' => ['type' => 'tabledata', 'tablename' => 'transaction', 'packcnt' => '33', 'packidx' => '1'],
        ]);

        ZktecoAccessEvent::query()->create([
            'event_hash' => hash('sha256', 'sn-body-leftover'),
            'raw_log_id' => $log->id,
            'device_sn' => 'SN-BODY',
            'pin' => 1,
            'event_time' => now(),
            'event_label' => 'Normal Punch Open',
            'event_category' => 'access',
            'source' => 'querydata',
        ]);

        $result = app(ZktecoDatabaseMaintenanceService::class)->run(
            ZktecoDatabaseMaintenanceService::MODE_LIFECYCLE_CLEANUP
        );

        $this->assertSame(1, $result['bodies_purged']);
        $this->assertNull(ZktecoRawLog::query()->where('device_sn', 'SN-BODY')->value('raw_body'));
        $this->assertNotNull(ZktecoRawLog::query()->where('device_sn', 'SN-BODY')->value('body_purged_at'));
    }

    public function test_leftover_purge_skips_unlinked_querydata_bodies(): void
    {
        ZktecoRawLog::query()->create([
            'device_sn' => 'SN-UNLINKED',
            'endpoint' => '/iclock/querydata',
            'method' => 'POST',
            'log_tier' => ZktecoRawLogLifecycleService::TIER_FULL,
            'raw_body' => 'transaction pin=1 time_second=1 unparsed leftover',
            'query_params' => ['tablename' => 'transaction', 'packcnt' => '33', 'packidx' => '1'],
        ]);

        $result = app(ZktecoDatabaseMaintenanceService::class)->run(
            ZktecoDatabaseMaintenanceService::MODE_LIFECYCLE_CLEANUP
        );

        $this->assertSame(0, $result['bodies_purged']);
        $this->assertNotNull(ZktecoRawLog::query()->where('device_sn', 'SN-UNLINKED')->value('raw_body'));
        $this->assertNull(ZktecoRawLog::query()->where('device_sn', 'SN-UNLINKED')->value('processed_at'));
    }

    public function test_leftover_purge_nulls_processed_rows_that_still_have_bodies(): void
    {
        ZktecoRawLog::query()->create([
            'device_sn' => 'SN-PROCESSED-BODY',
            'endpoint' => '/iclock/cdata',
            'method' => 'POST',
            'log_tier' => ZktecoRawLogLifecycleService::TIER_FULL,
            'processed_at' => now(),
            'raw_body' => 'already ingested but body leftover',
        ]);

        $result = app(ZktecoDatabaseMaintenanceService::class)->run(
            ZktecoDatabaseMaintenanceService::MODE_LIFECYCLE_CLEANUP
        );

        $this->assertSame(1, $result['bodies_purged']);
        $this->assertNull(ZktecoRawLog::query()->where('device_sn', 'SN-PROCESSED-BODY')->value('raw_body'));
    }

    public function test_lifecycle_cleanup_aborts_when_repair_fails(): void
    {
        $this->mock(AttendanceRepairGate::class, function ($mock) {
            $mock->shouldReceive('repairBeforeDelete')->andReturn(false)->atLeast()->once();
            $mock->shouldReceive('lastFailureDetail')->andReturn(null);
        });

        $log = ZktecoRawLog::query()->create([
            'device_sn' => 'SN-ABORT',
            'endpoint' => '/iclock/cdata',
            'method' => 'POST',
            'log_tier' => ZktecoRawLogLifecycleService::TIER_FULL,
            'processed_at' => now()->subHours(72),
            'body_purged_at' => now()->subHours(72),
        ]);

        $result = app(ZktecoDatabaseMaintenanceService::class)->run(
            ZktecoDatabaseMaintenanceService::MODE_LIFECYCLE_CLEANUP
        );

        $this->assertTrue($result['aborted']);
        $this->assertSame(0, $result['total_deleted']);
        $this->assertSame(0, $result['bodies_purged']);
        $this->assertDatabaseHas('zkteco_raw_logs', ['id' => $log->id]);

        $this->artisan('zkteco:cleanup-raw-logs')->assertExitCode(1);
        $this->artisan('zkteco:prune-data')->assertExitCode(1);
        $this->assertDatabaseHas('zkteco_raw_logs', ['id' => $log->id]);
    }

    public function test_cleanup_and_prune_pretend_do_not_run_repair(): void
    {
        $this->mock(AttendanceRepairGate::class, function ($mock) {
            $mock->shouldReceive('repairBeforeDelete')->never();
            $mock->shouldReceive('repairPins')->never();
        });

        ZktecoRawLog::query()->create([
            'device_sn' => 'SN-PRETEND-BODY',
            'endpoint' => '/iclock/querydata',
            'method' => 'POST',
            'log_tier' => ZktecoRawLogLifecycleService::TIER_FULL,
            'raw_body' => "not a punch line\n",
            'query_params' => ['tablename' => 'transaction'],
        ]);

        $this->artisan('zkteco:cleanup-raw-logs', ['--pretend' => true])->assertExitCode(0);
        $this->artisan('zkteco:prune-data', ['--pretend' => true])->assertExitCode(0);
        $this->assertNotNull(ZktecoRawLog::query()->where('device_sn', 'SN-PRETEND-BODY')->value('raw_body'));
    }

    public function test_scheduled_prune_nulls_unparsed_bodies_after_backfill(): void
    {
        ZktecoRawLog::query()->create([
            'device_sn' => 'SN-DAILY-UNPARSED',
            'endpoint' => '/iclock/querydata',
            'method' => 'POST',
            'log_tier' => ZktecoRawLogLifecycleService::TIER_FULL,
            'raw_body' => "not a punch line\n",
            'query_params' => ['tablename' => 'transaction'],
        ]);

        $this->artisan('zkteco:prune-data')->assertExitCode(0);

        $this->assertNull(ZktecoRawLog::query()->where('device_sn', 'SN-DAILY-UNPARSED')->value('raw_body'));
        $this->assertNotNull(ZktecoRawLog::query()->where('device_sn', 'SN-DAILY-UNPARSED')->value('processed_at'));
    }

    public function test_scheduled_prune_keeps_unparsed_bodies_when_repair_fails(): void
    {
        $this->mock(AttendanceRepairGate::class, function ($mock) {
            $mock->shouldReceive('repairBeforeDelete')->andReturn(false);
            $mock->shouldReceive('lastFailureDetail')->andReturn('Refusing to write without --force.');
        });

        ZktecoRawLog::query()->create([
            'device_sn' => 'SN-DAILY-ABORT',
            'endpoint' => '/iclock/querydata',
            'method' => 'POST',
            'log_tier' => ZktecoRawLogLifecycleService::TIER_FULL,
            'raw_body' => "not a punch line\n",
            'query_params' => ['tablename' => 'transaction'],
        ]);

        $this->artisan('zkteco:prune-data')->assertExitCode(1);
        $this->assertNotNull(ZktecoRawLog::query()->where('device_sn', 'SN-DAILY-ABORT')->value('raw_body'));

        $snap = app(ZktecoPruneProgress::class)->snapshot();
        $this->assertSame('aborted', $snap['stage']);
        $this->assertSame('attendance_repair_failed: Refusing to write without --force.', $snap['abort_reason']);
        $this->assertNotNull($snap['started_at_label']);
    }

    public function test_scheduled_prune_skips_enrich_on_repair_gate(): void
    {
        $this->mock(AttendanceRepairGate::class, function ($mock) {
            $mock->shouldReceive('repairBeforeDelete')->once()->with(false)->andReturn(true);
        });

        $this->artisan('zkteco:prune-data')->assertExitCode(0);
    }

    public function test_scheduled_prune_keeps_unparsed_bodies_when_flag_disabled(): void
    {
        config(['zkteco.retention.purge_unparsed_bodies_on_prune' => false]);

        ZktecoRawLog::query()->create([
            'device_sn' => 'SN-DAILY-KEEP',
            'endpoint' => '/iclock/querydata',
            'method' => 'POST',
            'log_tier' => ZktecoRawLogLifecycleService::TIER_FULL,
            'raw_body' => "not a punch line\n",
            'query_params' => ['tablename' => 'transaction'],
        ]);

        $result = app(ZktecoDatabaseMaintenanceService::class)->run(
            ZktecoDatabaseMaintenanceService::MODE_SCHEDULED,
            ['raw_days' => 7, 'access_days' => 90]
        );

        $this->assertFalse($result['aborted'] ?? false);
        $this->assertSame(0, $result['bodies_purged']);
        $this->assertNotNull(ZktecoRawLog::query()->where('device_sn', 'SN-DAILY-KEEP')->value('raw_body'));
    }

    public function test_querydata_keeps_raw_body_when_ingest_creates_no_events(): void
    {
        $this->call(
            'POST',
            '/iclock/querydata?SN=SN-NO-EVENTS&tablename=transaction&count=1',
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'text/plain'],
            "not a punch line\n"
        )->assertOk();

        $log = ZktecoRawLog::query()->where('device_sn', 'SN-NO-EVENTS')->latest('id')->first();

        $this->assertNotNull($log);
        $this->assertNotNull($log->raw_body);
        $this->assertNull($log->processed_at);
        $this->assertSame(0, ZktecoAccessEvent::query()->where('raw_log_id', $log->id)->count());
    }

    public function test_querydata_purges_raw_body_after_ingest_and_repair(): void
    {
        $this->call(
            'POST',
            '/iclock/querydata?SN=SN-REPAIR-PURGE&tablename=transaction&count=1',
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'text/plain'],
            "transaction pin=4101\tverified=15\teventtype=0\tinoutstate=0\tdoorid=1\ttime=2026-06-16 08:30:00\n"
        )->assertOk();

        $log = ZktecoRawLog::query()->where('device_sn', 'SN-REPAIR-PURGE')->latest('id')->first();

        $this->assertNotNull($log);
        $this->assertNull($log->raw_body);
        $this->assertNotNull($log->processed_at);
        $this->assertGreaterThan(0, ZktecoAccessEvent::query()->where('pin', 4101)->count());
    }

    public function test_querydata_repairs_multiple_pins_then_purges_body(): void
    {
        $this->call(
            'POST',
            '/iclock/querydata?SN=SN-MULTI-PIN&tablename=transaction&count=2',
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'text/plain'],
            "transaction pin=4103\tverified=15\teventtype=0\tinoutstate=0\tdoorid=1\ttime=2026-06-16 08:30:00\n"
            ."transaction pin=4104\tverified=15\teventtype=0\tinoutstate=0\tdoorid=1\ttime=2026-06-16 09:00:00\n"
        )->assertOk();

        $log = ZktecoRawLog::query()->where('device_sn', 'SN-MULTI-PIN')->latest('id')->first();

        $this->assertNotNull($log);
        $this->assertNull($log->raw_body);
        $this->assertNotNull($log->processed_at);
        $this->assertSame(1, ZktecoAccessEvent::query()->where('pin', 4103)->count());
        $this->assertSame(1, ZktecoAccessEvent::query()->where('pin', 4104)->count());
        $this->assertSame(0, \App\Models\AttendanceRequest::query()->where('employee_id', 4103)->count());
        $this->assertSame(0, \App\Models\AttendanceRequest::query()->where('employee_id', 4104)->count());
    }

    public function test_querydata_keeps_raw_body_when_repair_fails(): void
    {
        $this->mock(AttendanceRepairGate::class, function ($mock) {
            $mock->shouldReceive('repairPins')->andReturn(false);
        });

        $this->call(
            'POST',
            '/iclock/querydata?SN=SN-REPAIR-FAIL&tablename=transaction&count=1',
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'text/plain'],
            "transaction pin=4102\tverified=15\teventtype=0\tinoutstate=0\tdoorid=1\ttime=2026-06-16 08:30:00\n"
        )->assertOk();

        $log = ZktecoRawLog::query()->where('device_sn', 'SN-REPAIR-FAIL')->latest('id')->first();

        $this->assertNotNull($log);
        $this->assertNotNull($log->raw_body);
        $this->assertNull($log->processed_at);
        $this->assertGreaterThan(0, ZktecoAccessEvent::query()->where('pin', 4102)->count());
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }
}
