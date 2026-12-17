<?php

namespace Tests\Feature;

use App\Services\ZKTeco\ZktecoPruneProgress;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class ZktecoPruneProgressTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    public function test_backfill_progress_uses_most_of_the_bar(): void
    {
        $progress = app(ZktecoPruneProgress::class);
        $progress->start();
        $progress->stage('backfill', 35000, 100000);

        $snap = $progress->snapshot();

        $this->assertNotNull($snap);
        $this->assertSame('backfill', $snap['stage']);
        $this->assertTrue($snap['active']);
        $this->assertSame(35000, $snap['current']);
        $this->assertSame(100000, $snap['total']);
        $this->assertSame(25, $snap['overall_percent']);
        $this->assertStringContainsString('Backfilling', $snap['stage_label']);
    }

    public function test_eta_is_calculating_until_percent_moves(): void
    {
        $progress = app(ZktecoPruneProgress::class);
        $progress->start();

        $snap = $progress->snapshot();

        $this->assertSame(0, $snap['overall_percent']);
        $this->assertNull($snap['eta_seconds']);
        $this->assertSame('Calculating remaining time…', $snap['eta_label']);
    }

    public function test_idle_snapshot_is_always_available(): void
    {
        $snap = app(ZktecoPruneProgress::class)->snapshot();

        $this->assertSame('idle', $snap['stage']);
        $this->assertFalse($snap['active']);
        $this->assertSame(0, $snap['overall_percent']);
        $this->assertStringContainsString('Next scheduled', $snap['eta_label']);
        $this->assertSame('Daily prune idle', $snap['stage_label']);
    }

    public function test_done_snapshot_stays_visible_after_two_minutes(): void
    {
        Carbon::setTestNow('2026-08-17 04:00:00');
        $progress = app(ZktecoPruneProgress::class);
        $progress->finish('done');

        Carbon::setTestNow('2026-08-17 04:10:00');
        $snap = $progress->snapshot();

        $this->assertSame('done', $snap['stage']);
        $this->assertFalse($snap['active']);
        $this->assertSame(100, $snap['overall_percent']);
        $this->assertFalse($progress->isActive());
    }

    public function test_queued_stage_counts_as_active(): void
    {
        $progress = app(ZktecoPruneProgress::class);
        $progress->stage('queued');

        $snap = $progress->snapshot();

        $this->assertSame('queued', $snap['stage']);
        $this->assertTrue($snap['active']);
        $this->assertTrue($progress->isActive());
        $this->assertSame(0, $snap['overall_percent']);
    }

    public function test_aborted_snapshot_includes_abort_reason(): void
    {
        $progress = app(ZktecoPruneProgress::class);
        $progress->start();
        $progress->finish('aborted', 'attendance_repair_failed');

        $snap = $progress->snapshot();

        $this->assertSame('aborted', $snap['stage']);
        $this->assertFalse($snap['active']);
        $this->assertSame('attendance_repair_failed', $snap['abort_reason']);
        $this->assertSame(
            'Attendance date repair failed. Telemetry was not deleted.',
            $snap['abort_reason_label']
        );
        $this->assertSame(95, $snap['overall_percent']);
        $this->assertNotNull($snap['started_at_label']);
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', (string) $snap['started_at_label']);
    }

    public function test_abort_reason_label_includes_repair_output(): void
    {
        $progress = app(ZktecoPruneProgress::class);
        $progress->start();
        $progress->finish('aborted', 'attendance_repair_failed: Refusing to write without --force.');

        $snap = $progress->snapshot();

        $this->assertSame('attendance_repair_failed: Refusing to write without --force.', $snap['abort_reason']);
        $this->assertStringContainsString('Attendance date repair failed', (string) $snap['abort_reason_label']);
        $this->assertStringContainsString('Refusing to write without --force.', (string) $snap['abort_reason_label']);
    }

    public function test_redis_queue_retry_after_is_at_least_1800(): void
    {
        $this->assertGreaterThanOrEqual(1800, (int) config('queue.connections.redis.retry_after'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        Cache::flush();
        parent::tearDown();
    }
}
