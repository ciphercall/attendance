<?php

namespace Tests\Feature;

use App\Models\AttendanceRequest;
use App\Models\HikvisionAccessEvent;
use App\Services\Hikvision\HikvisionAttendanceRepairService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class HikvisionAttendanceRepairTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
    }

    /**
     * A date safely inside the repair window and safely in the past, so the
     * future-grace rule never makes these tests depend on the wall clock.
     */
    private function pastDay(): string
    {
        return Carbon::now(config('app.timezone'))->subDays(2)->toDateString();
    }

    private function day(array $overrides = []): AttendanceRequest
    {
        return AttendanceRequest::query()->create(array_merge([
            'employee_id' => 1904,
            'request_date' => $this->pastDay(),
            'request_type' => 'hikvision_daily_span',
            'device_type' => 'hikvision',
            'device_identifier' => 'GR9698632',
            'workflow_stage' => 'Requested',
            'status' => 'pending',
        ], $overrides));
    }

    private function event(string $time, int $inOut = 2, int $employeeId = 1904): HikvisionAccessEvent
    {
        return HikvisionAccessEvent::query()->create([
            'event_hash' => hash('sha256', $employeeId.$time.$inOut),
            'device_id' => 'GR9698632',
            'employee_no' => (string) $employeeId,
            'employee_id' => $employeeId,
            'event_time' => $time,
            'major_type' => 5,
            'minor_type' => 75,
            'event_category' => 'access',
            'in_out_status' => $inOut,
        ]);
    }

    public function test_repair_fills_a_missing_out_punch_from_stored_events(): void
    {
        $today = $this->pastDay();

        $row = $this->day([
            'request_date' => $today,
            'requested_in_time' => $today.' 09:00:00',
        ]);

        $this->event($today.' 09:00:00', 0);
        $this->event($today.' 18:00:00', 1);

        $change = app(HikvisionAttendanceRepairService::class)->rebuildDay($row);

        $this->assertNotNull($change);
        $this->assertSame('18:00', Carbon::parse($row->fresh()->requested_out_time)->format('H:i'));
        $this->assertSame('09:00', Carbon::parse($row->fresh()->requested_in_time)->format('H:i'));
    }

    public function test_repair_never_clears_a_zkteco_owned_value_on_a_mixed_row(): void
    {
        $today = $this->pastDay();

        $row = $this->day([
            'request_date' => $today,
            'device_type' => 'mixed',
            'request_type' => 'zkteco_daily_span',
            // ZKTeco already owns an earlier in and a later out than the Hikvision events.
            'requested_in_time' => $today.' 07:45:00',
            'requested_out_time' => $today.' 19:30:00',
        ]);

        $this->event($today.' 09:00:00', 0);
        $this->event($today.' 18:00:00', 1);

        $change = app(HikvisionAttendanceRepairService::class)->rebuildDay($row);

        $fresh = $row->fresh();

        $this->assertNull($change, 'Nothing should change when ZKTeco values already dominate.');
        $this->assertSame('07:45', Carbon::parse($fresh->requested_in_time)->format('H:i'));
        $this->assertSame('19:30', Carbon::parse($fresh->requested_out_time)->format('H:i'));
        $this->assertSame('mixed', $fresh->device_type);
    }

    public function test_repair_never_deletes_a_row(): void
    {
        $today = $this->pastDay();

        $row = $this->day(['request_date' => $today]);

        $stats = app(HikvisionAttendanceRepairService::class)->repairDays(14);

        $this->assertSame(1, $stats['scanned']);
        $this->assertSame(0, $stats['updated']);
        $this->assertNotNull(AttendanceRequest::query()->find($row->id), 'Repair must never delete.');
    }

    public function test_repair_ignores_non_access_events(): void
    {
        $today = $this->pastDay();

        $row = $this->day(['request_date' => $today]);

        $this->event($today.' 09:00:00', 0)->update(['event_category' => 'system']);

        $stats = app(HikvisionAttendanceRepairService::class)->repairDays(14);

        $this->assertSame(1, $stats['scanned']);
        $this->assertSame(0, $stats['updated']);
        $this->assertNull($row->fresh()->requested_in_time);
    }

    public function test_pretend_reports_the_change_without_writing_it(): void
    {
        $today = $this->pastDay();

        $row = $this->day([
            'request_date' => $today,
            'requested_in_time' => $today.' 09:00:00',
        ]);

        $this->event($today.' 09:00:00', 0);
        $this->event($today.' 18:00:00', 1);

        $stats = app(HikvisionAttendanceRepairService::class)->repairDays(14, true);

        $this->assertSame(1, $stats['updated']);
        $this->assertCount(1, $stats['changes']);
        $this->assertNull(
            $row->fresh()->requested_out_time,
            '--pretend must not write the change.'
        );
    }

    public function test_a_future_dated_event_is_not_used_by_repair(): void
    {
        $today = $this->pastDay();

        $row = $this->day([
            'request_date' => $today,
            'requested_in_time' => $today.' 09:00:00',
        ]);

        // Stamped beyond the future grace window: it must not become an out punch.
        $future = Carbon::now(config('app.timezone'))->addDay()->toDateTimeString();

        $this->event($today.' 09:00:00', 0);
        $this->event($future, 1);

        app(HikvisionAttendanceRepairService::class)->rebuildDay($row);

        $this->assertNull($row->fresh()->requested_out_time);
    }
}
