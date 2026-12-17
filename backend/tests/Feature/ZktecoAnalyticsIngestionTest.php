<?php

namespace Tests\Feature;

use App\Models\ZktecoAccessEvent;
use App\Models\ZktecoRawLog;
use App\Services\ZKTeco\ZktecoAnalyticsIngestionService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ZktecoAnalyticsIngestionTest extends TestCase
{
    use RefreshDatabase;

    private const DEVICE_SN = 'TEST-SN-INGEST';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
    }

    public function test_door_rtlog_with_pin_zero_is_not_ingested(): void
    {
        $body = "time=2026-06-18 19:58:13\tpin=0\tcardno=0\teventaddr=1\tevent=100\tinoutstatus=2\tverifytype=200\tindex=1\n";

        $rawLog = $this->createRtlogRawLog($body);
        $before = ZktecoAccessEvent::query()->count();
        $count = app(ZktecoAnalyticsIngestionService::class)->ingestRtlog($rawLog);

        $this->assertSame(0, $count);
        $this->assertSame($before, ZktecoAccessEvent::query()->count());
    }

    public function test_face_rtlog_is_ingested_with_correct_labels(): void
    {
        $body = "time=2026-06-18 08:30:00\tpin=1001\tcardno=0\teventaddr=1\tevent=0\tinoutstatus=0\tverifytype=15\tindex=140\n";

        $rawLog = $this->createRtlogRawLog($body);
        $count = app(ZktecoAnalyticsIngestionService::class)->ingestRtlog($rawLog);

        $this->assertSame(1, $count);
        $this->assertDatabaseHas('zkteco_access_events', [
            'device_sn' => self::DEVICE_SN,
            'pin' => 1001,
            'verify_label' => 'Face',
            'event_category' => 'access',
            'event_label' => 'Normal Punch Open',
        ]);
    }

    public function test_fingerprint_rtlog_is_ingested_with_correct_label(): void
    {
        $body = "time=2026-06-18 09:00:00\tpin=42\tcardno=0\teventaddr=1\tevent=0\tinoutstatus=0\tverifytype=1\tindex=10\n";

        $rawLog = $this->createRtlogRawLog($body);
        app(ZktecoAnalyticsIngestionService::class)->ingestRtlog($rawLog);

        $this->assertDatabaseHas('zkteco_access_events', [
            'device_sn' => self::DEVICE_SN,
            'pin' => 42,
            'verify_label' => 'Fingerprint',
        ]);
    }

    public function test_transaction_format_with_verified_and_time_second_is_ingested(): void
    {
        $body = "transaction pin=2001\tverified=15\teventtype=0\tinoutstate=0\tdoorid=1\ttime_second=7200\n";

        $rawLog = ZktecoRawLog::query()->create([
            'device_sn' => self::DEVICE_SN,
            'endpoint' => '/iclock/querydata',
            'method' => 'POST',
            'ip' => '127.0.0.1',
            'query_params' => ['SN' => self::DEVICE_SN, 'tablename' => 'transaction'],
            'raw_body' => $body,
        ]);

        $count = app(ZktecoAnalyticsIngestionService::class)->ingestTransactionQuery($rawLog);

        $this->assertSame(1, $count);
        $this->assertDatabaseHas('zkteco_access_events', [
            'device_sn' => self::DEVICE_SN,
            'pin' => 2001,
            'verify_label' => 'Face',
            'source' => 'querydata',
        ]);
    }

    public function test_access_event_without_device_time_is_skipped(): void
    {
        $body = "time=\tpin=1002\tcardno=0\teventaddr=1\tevent=0\tinoutstatus=0\tverifytype=15\tindex=141\n";

        $rawLog = $this->createRtlogRawLog($body);
        $beforeEvents = ZktecoAccessEvent::query()->count();
        $beforeRequests = \App\Models\AttendanceRequest::query()->count();

        $count = app(ZktecoAnalyticsIngestionService::class)->ingestRtlog($rawLog);

        $this->assertSame(0, $count);
        $this->assertSame($beforeEvents, ZktecoAccessEvent::query()->count());
        $this->assertSame($beforeRequests, \App\Models\AttendanceRequest::query()->count());
    }

    public function test_ingest_clamps_event_time_when_punch_day_is_ahead_of_receive(): void
    {
        \Illuminate\Support\Carbon::setTestNow(\Illuminate\Support\Carbon::parse('2026-08-04 18:00:00', 'Asia/Dhaka'));
        config(['app.timezone' => 'Asia/Dhaka', 'zkteco.clamp_receive_time' => true]);

        $body = "time=2026-08-05 09:00:00\tpin=3001\tcardno=0\teventaddr=1\tevent=0\tinoutstatus=0\tverifytype=15\tindex=150\n";

        $rawLog = $this->createRtlogRawLog($body);
        app(ZktecoAnalyticsIngestionService::class)->ingestRtlog($rawLog);

        $this->assertDatabaseHas('zkteco_access_events', [
            'device_sn' => self::DEVICE_SN,
            'pin' => 3001,
            'event_time' => '2026-08-04 09:00:00',
        ]);

        \Illuminate\Support\Carbon::setTestNow();
    }

    public function test_ingest_does_not_clamp_late_upload_when_punch_is_before_receive(): void
    {
        \Illuminate\Support\Carbon::setTestNow(\Illuminate\Support\Carbon::parse('2026-08-04 18:00:00', 'Asia/Dhaka'));
        config(['app.timezone' => 'Asia/Dhaka', 'zkteco.clamp_receive_time' => true]);

        $body = "time=2026-08-03 09:00:00\tpin=3002\tcardno=0\teventaddr=1\tevent=0\tinoutstatus=0\tverifytype=15\tindex=151\n";

        $rawLog = $this->createRtlogRawLog($body);
        app(ZktecoAnalyticsIngestionService::class)->ingestRtlog($rawLog);

        $this->assertDatabaseHas('zkteco_access_events', [
            'device_sn' => self::DEVICE_SN,
            'pin' => 3002,
            'event_time' => '2026-08-03 09:00:00',
        ]);

        \Illuminate\Support\Carbon::setTestNow();
    }

    public function test_ingest_preserves_same_day_device_clock_ahead_of_receive(): void
    {
        \Illuminate\Support\Carbon::setTestNow(\Illuminate\Support\Carbon::parse('2026-08-09 14:00:00', 'Asia/Dhaka'));
        config([
            'app.timezone' => 'Asia/Dhaka',
            'zkteco.clamp_receive_time' => true,
            'zkteco.clamp_future_event_seconds' => 120,
        ]);

        $body = "time=2026-08-09 14:55:00\tpin=3003\tcardno=0\teventaddr=1\tevent=0\tinoutstatus=0\tverifytype=15\tindex=152\n";

        $rawLog = $this->createRtlogRawLog($body);
        $rawLog->forceFill(['created_at' => '2026-08-09 14:00:00'])->save(['timestamps' => false]);

        app(ZktecoAnalyticsIngestionService::class)->ingestRtlog($rawLog->fresh());

        // Audit row keeps device HH:MM; attendance ignores punch ahead of now/receive.
        $this->assertDatabaseHas('zkteco_access_events', [
            'device_sn' => self::DEVICE_SN,
            'pin' => 3003,
            'event_time' => '2026-08-09 14:55:00',
        ]);

        $this->assertNull(\App\Models\AttendanceRequest::query()->where('employee_id', 3003)->first());

        \Illuminate\Support\Carbon::setTestNow();
    }

    public function test_ingest_counts_same_day_punch_within_receive_grace(): void
    {
        \Illuminate\Support\Carbon::setTestNow(\Illuminate\Support\Carbon::parse('2026-08-09 14:01:00', 'Asia/Dhaka'));
        config([
            'app.timezone' => 'Asia/Dhaka',
            'zkteco.clamp_receive_time' => true,
            'zkteco.clamp_future_event_seconds' => 120,
        ]);

        $body = "time=2026-08-09 14:00:30\tpin=3005\tcardno=0\teventaddr=1\tevent=0\tinoutstatus=0\tverifytype=15\tindex=154\n";

        $rawLog = $this->createRtlogRawLog($body);
        $rawLog->forceFill(['created_at' => '2026-08-09 14:00:00'])->save(['timestamps' => false]);

        app(ZktecoAnalyticsIngestionService::class)->ingestRtlog($rawLog->fresh());

        $request = \App\Models\AttendanceRequest::query()->where('employee_id', 3005)->first();
        $this->assertNotNull($request);
        $this->assertSame('2026-08-09 14:00:30', $request->requested_in_time?->format('Y-m-d H:i:s'));

        \Illuminate\Support\Carbon::setTestNow();
    }

    public function test_ingest_stores_device_time_raw_when_day_shifted(): void
    {
        \Illuminate\Support\Carbon::setTestNow(\Illuminate\Support\Carbon::parse('2026-08-10 00:13:00', 'Asia/Dhaka'));
        config(['app.timezone' => 'Asia/Dhaka', 'zkteco.clamp_receive_time' => true]);

        $body = "time=2026-08-11 09:00:00\tpin=3004\tcardno=0\teventaddr=1\tevent=0\tinoutstatus=0\tverifytype=15\tindex=153\n";

        $rawLog = $this->createRtlogRawLog($body);
        $rawLog->forceFill(['created_at' => '2026-08-10 00:13:00'])->save(['timestamps' => false]);

        app(ZktecoAnalyticsIngestionService::class)->ingestRtlog($rawLog->fresh());

        $event = ZktecoAccessEvent::query()->where('pin', 3004)->first();
        $this->assertNotNull($event);
        $this->assertSame('2026-08-10 09:00:00', $event->event_time?->format('Y-m-d H:i:s'));
        $payload = is_array($event->payload) ? $event->payload : json_decode((string) $event->payload, true);
        $this->assertSame('2026-08-11 09:00:00', $payload['device_time_raw'] ?? null);

        \Illuminate\Support\Carbon::setTestNow();
    }

    public function test_ingest_batch_day_shift_preserves_relative_days(): void
    {
        \Illuminate\Support\Carbon::setTestNow(\Illuminate\Support\Carbon::parse('2026-08-10 00:13:00', 'Asia/Dhaka'));
        config(['app.timezone' => 'Asia/Dhaka', 'zkteco.clamp_receive_time' => true]);

        $body = "time=2026-08-09 09:00:00\tpin=3005\tcardno=0\teventaddr=1\tevent=0\tinoutstatus=0\tverifytype=15\tindex=154\n"
            ."time=2026-08-10 09:00:00\tpin=3005\tcardno=0\teventaddr=1\tevent=0\tinoutstatus=0\tverifytype=15\tindex=155\n"
            ."time=2026-08-11 09:00:00\tpin=3005\tcardno=0\teventaddr=1\tevent=0\tinoutstatus=0\tverifytype=15\tindex=156\n";

        $rawLog = $this->createRtlogRawLog($body);
        $rawLog->forceFill(['created_at' => '2026-08-10 00:13:00'])->save(['timestamps' => false]);

        app(ZktecoAnalyticsIngestionService::class)->ingestRtlog($rawLog->fresh());

        $times = ZktecoAccessEvent::query()
            ->where('pin', 3005)
            ->orderBy('event_time')
            ->pluck('event_time')
            ->map(fn ($t) => \Illuminate\Support\Carbon::parse($t)->format('Y-m-d H:i:s'))
            ->all();

        $this->assertSame([
            '2026-08-09 09:00:00',
            '2026-08-10 09:00:00',
            '2026-08-10 09:00:00',
        ], $times);

        \Illuminate\Support\Carbon::setTestNow();
    }

    public function test_ingest_all_ahead_batch_preserves_relative_days(): void
    {
        \Illuminate\Support\Carbon::setTestNow(\Illuminate\Support\Carbon::parse('2026-08-08 18:00:00', 'Asia/Dhaka'));
        config(['app.timezone' => 'Asia/Dhaka', 'zkteco.clamp_receive_time' => true]);

        $body = "time=2026-08-09 09:00:00\tpin=3006\tcardno=0\teventaddr=1\tevent=0\tinoutstatus=0\tverifytype=15\tindex=157\n"
            ."time=2026-08-10 09:00:00\tpin=3006\tcardno=0\teventaddr=1\tevent=0\tinoutstatus=0\tverifytype=15\tindex=158\n"
            ."time=2026-08-11 09:00:00\tpin=3006\tcardno=0\teventaddr=1\tevent=0\tinoutstatus=0\tverifytype=15\tindex=159\n";

        $rawLog = $this->createRtlogRawLog($body);
        $rawLog->forceFill(['created_at' => '2026-08-08 18:00:00'])->save(['timestamps' => false]);

        app(ZktecoAnalyticsIngestionService::class)->ingestRtlog($rawLog->fresh());

        $times = ZktecoAccessEvent::query()
            ->where('pin', 3006)
            ->orderBy('event_time')
            ->pluck('event_time')
            ->map(fn ($t) => \Illuminate\Support\Carbon::parse($t)->format('Y-m-d H:i:s'))
            ->all();

        $this->assertSame([
            '2026-08-06 09:00:00',
            '2026-08-07 09:00:00',
            '2026-08-08 09:00:00',
        ], $times);

        \Illuminate\Support\Carbon::setTestNow();
    }

    private function createRtlogRawLog(string $body): ZktecoRawLog
    {
        return ZktecoRawLog::query()->create([
            'device_sn' => self::DEVICE_SN,
            'endpoint' => '/iclock/cdata',
            'method' => 'POST',
            'ip' => '127.0.0.1',
            'query_params' => ['SN' => self::DEVICE_SN, 'table' => 'rtlog'],
            'raw_body' => $body,
        ]);
    }

    public function test_backfill_analytics_skips_purged_raw_logs(): void
    {
        $body = "time=2026-06-18 08:30:00\tpin=1001\tcardno=0\teventaddr=1\tevent=0\tinoutstatus=0\tverifytype=15\tindex=140\n";

        ZktecoRawLog::query()->create([
            'device_sn' => self::DEVICE_SN,
            'endpoint' => '/iclock/cdata',
            'method' => 'POST',
            'ip' => '127.0.0.1',
            'log_tier' => 'full',
            'query_params' => ['SN' => self::DEVICE_SN, 'table' => 'rtlog'],
            'raw_body' => null,
            'processed_at' => now(),
            'body_purged_at' => now(),
        ]);

        $this->createRtlogRawLog($body);

        $before = ZktecoAccessEvent::query()->count();

        $this->artisan('zkteco:backfill-analytics')
            ->expectsOutputToContain('Processed 1 raw logs')
            ->assertExitCode(0);

        $this->assertSame($before + 1, ZktecoAccessEvent::query()->count());
    }

    public function test_backfill_analytics_skips_non_transaction_querydata(): void
    {
        ZktecoRawLog::query()->create([
            'device_sn' => self::DEVICE_SN,
            'endpoint' => '/iclock/querydata',
            'method' => 'POST',
            'log_tier' => 'full',
            'query_params' => ['SN' => self::DEVICE_SN, 'tablename' => 'user'],
            'raw_body' => "user pin=1001\tname=Pat\n",
        ]);

        $this->artisan('zkteco:backfill-analytics')
            ->expectsOutputToContain('Processed 0 raw logs')
            ->assertExitCode(0);

        $this->assertSame(0, ZktecoAccessEvent::query()->count());
    }

    public function test_backfill_analytics_skips_logs_already_linked_to_access_events(): void
    {
        $log = $this->createRtlogRawLog(
            "time=2026-06-18 08:30:00\tpin=1001\tcardno=0\teventaddr=1\tevent=0\tinoutstatus=0\tverifytype=15\tindex=140\n"
        );

        ZktecoAccessEvent::query()->create([
            'event_hash' => hash('sha256', 'already-linked'),
            'raw_log_id' => $log->id,
            'device_sn' => self::DEVICE_SN,
            'pin' => 1001,
            'event_time' => now(),
            'event_label' => 'Normal Punch Open',
            'event_category' => 'access',
            'source' => 'rtlog',
        ]);

        $before = ZktecoAccessEvent::query()->count();

        $this->artisan('zkteco:backfill-analytics')
            ->expectsOutputToContain('Processed 0 raw logs')
            ->assertExitCode(0);

        $this->assertSame($before, ZktecoAccessEvent::query()->count());
    }

    public function test_backfill_analytics_continues_after_one_ingest_exception(): void
    {
        $body = "time=2026-06-18 08:30:00\tpin=1001\tcardno=0\teventaddr=1\tevent=0\tinoutstatus=0\tverifytype=15\tindex=140\n";
        $this->createRtlogRawLog($body);
        $this->createRtlogRawLog(str_replace('index=140', 'index=141', $body));

        $this->mock(ZktecoAnalyticsIngestionService::class, function ($mock) {
            $mock->shouldReceive('ingestRtlog')
                ->once()
                ->andThrow(new \RuntimeException('bad packet'));
            $mock->shouldReceive('ingestRtlog')
                ->once()
                ->andReturn(1);
            $mock->shouldReceive('ingestRtstate')->never();
            $mock->shouldReceive('ingestTransactionQuery')->never();
        });

        $this->artisan('zkteco:backfill-analytics')
            ->expectsOutputToContain('Processed 2 raw logs')
            ->expectsOutputToContain('Skipped 1 raw logs that failed ingest')
            ->assertExitCode(0);
    }
}
