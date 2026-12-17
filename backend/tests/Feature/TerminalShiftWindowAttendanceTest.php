<?php

namespace Tests\Feature;

use App\Models\AttendanceRequest;
use App\Models\ZktecoAccessEvent;
use App\Services\AttendanceRequestWorkflowService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class TerminalShiftWindowAttendanceTest extends TestCase
{
    use RefreshDatabase;

    private const DEVICE_SN = 'SHIFT-WINDOW-SN';

    private const PIN = 7701;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.timezone' => 'Asia/Dhaka']);
        config(['zkteco.attendance_out_min_gap_minutes' => 0]);
        Cache::flush();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_late_terminal_punch_stores_late_minutes_and_is_still_accepted(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-08-03 18:00:00', 'Asia/Dhaka'));
        $this->enableErp();
        $this->fakeShiftWindow(start: '09:00:00', end: '18:00:00', grace: 15);

        $this->punch('2026-08-03 09:34:00');

        $request = $this->singleRequest();
        $this->assertSame('2026-08-03 09:34:00', $request->requested_in_time?->format('Y-m-d H:i:s'));
        $this->assertSame(19, (int) $request->late_minutes);
        $this->assertTrue((bool) $request->outside_window);
        $this->assertSame('terminal', $request->time_source);
        // Late punches stay reviewable: the workflow only annotates them.
        $this->assertSame('pending', (string) $request->status);
    }

    public function test_in_window_terminal_punch_stores_zero_late_minutes(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-08-03 18:00:00', 'Asia/Dhaka'));
        $this->enableErp();
        $this->fakeShiftWindow(start: '09:00:00', end: '18:00:00', grace: 15);

        $this->punch('2026-08-03 09:05:00');

        $request = $this->singleRequest();
        $this->assertSame('2026-08-03 09:05:00', $request->requested_in_time?->format('Y-m-d H:i:s'));
        $this->assertSame(0, (int) $request->late_minutes);
        $this->assertFalse((bool) $request->outside_window);
        $this->assertSame('terminal', $request->time_source);
        $this->assertSame('pending', (string) $request->status);
    }

    public function test_unreachable_erp_shift_window_leaves_neutral_late_markers(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-08-03 18:00:00', 'Asia/Dhaka'));
        $this->enableErp();

        Http::fake([
            '*' => Http::response(['message' => 'ERP unavailable'], 503),
        ]);

        $this->punch('2026-08-03 09:34:00');

        $request = $this->singleRequest();
        $this->assertSame('2026-08-03 09:34:00', $request->requested_in_time?->format('Y-m-d H:i:s'));
        $this->assertSame(0, (int) $request->late_minutes);
        $this->assertFalse((bool) $request->outside_window);
        $this->assertSame('terminal', $request->time_source);
        $this->assertSame('pending', (string) $request->status);
    }

    public function test_connection_failure_leaves_neutral_late_markers(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-08-03 18:00:00', 'Asia/Dhaka'));
        $this->enableErp();

        Http::fake(function () {
            throw new ConnectionException('Connection refused');
        });

        $this->punch('2026-08-03 09:34:00');

        $request = $this->singleRequest();
        $this->assertSame(0, (int) $request->late_minutes);
        $this->assertFalse((bool) $request->outside_window);
        $this->assertNotNull($request->requested_in_time);
    }

    private function enableErp(): void
    {
        config([
            'erp.enabled' => true,
            'erp.base_url' => 'http://erp.test',
            'erp.token' => 'test-token',
            'erp.cache_ttl' => 60,
        ]);
    }

    private function fakeShiftWindow(string $start, string $end, int $grace): void
    {
        Http::fake([
            'http://erp.test/api/v1/integration/employee-shift-window*' => Http::response([
                'success' => true,
                'pin' => (string) self::PIN,
                'employee_id' => 4242,
                'employee_name' => 'Shift Window User',
                'shift' => [
                    'id' => 7,
                    'name' => 'General',
                    'start_time' => $start,
                    'end_time' => $end,
                    'sector_id' => 1,
                ],
                'grace_minutes' => $grace,
                'internet_time' => '2026-08-03T18:00:00+06:00',
                'timezone' => 'Asia/Dhaka',
                'window' => [
                    'in' => [
                        'state' => 'late',
                        'deadline' => '2026-08-03T09:15:00+06:00',
                        'late_minutes' => 19,
                        'grace_minutes' => $grace,
                    ],
                    'out' => [
                        'state' => 'open',
                        'deadline' => '2026-08-03T18:15:00+06:00',
                        'late_minutes' => 0,
                        'grace_minutes' => $grace,
                    ],
                ],
            ], 200),
            '*' => Http::response(['data' => []], 404),
        ]);
    }

    private function punch(string $eventTime): void
    {
        $event = ZktecoAccessEvent::query()->create([
            'event_hash' => hash('sha256', 'terminal-shift-window-'.$eventTime),
            'device_sn' => self::DEVICE_SN,
            'employee_id' => self::PIN,
            'pin' => self::PIN,
            'event_time' => Carbon::parse($eventTime, 'Asia/Dhaka'),
            'recorded_at' => Carbon::parse($eventTime, 'Asia/Dhaka'),
            'event_code' => 0,
            'event_label' => 'Normal Punch Open',
            'event_category' => 'access',
            'door_number' => 1,
            'in_out_status' => 0,
            'in_out_label' => 'Check-In',
            'verify_type' => 15,
            'verify_label' => 'Face',
            'source' => 'rtlog',
            'payload' => '{}',
        ]);

        app(AttendanceRequestWorkflowService::class)->recordFromAccessEvent($event);
    }

    private function singleRequest(): AttendanceRequest
    {
        $request = AttendanceRequest::query()->where('employee_id', self::PIN)->first();

        $this->assertNotNull($request, 'Expected a terminal punch to create an attendance request.');

        return $request;
    }
}
