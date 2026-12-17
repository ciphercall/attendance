<?php

namespace Tests\Feature;

use App\Models\AttendanceRequest;
use App\Services\Attendance\TeamAttendanceDetailsAggregator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class TeamAttendanceDetailsAggregatorTest extends TestCase
{
    use RefreshDatabase;

    public function test_merge_fills_missing_in_out_only_and_recalculates_summary(): void
    {
        AttendanceRequest::query()->create([
            'employee_id' => 42,
            'sector_id' => 1,
            'request_date' => '2026-06-01',
            'request_type' => 'manual',
            'device_type' => 'mobile',
            'device_identifier' => 'dev-1',
            'requested_in_time' => '2026-06-01 09:15:00',
            'requested_out_time' => '2026-06-01 18:00:00',
            'status' => 'approved',
            'supervisor_status' => 'approved',
            'hr_status' => 'approved',
            'workflow_stage' => 'Approved',
        ]);

        $payload = [
            'message' => 'Success!',
            'data' => [
                'employees' => [[
                    'employeeId' => 42,
                    'employeeName' => 'Jane Doe',
                    'summary' => [
                        'totalWorkingMinutes' => 0,
                        'lateCount' => 0,
                        'totalDynamicLateMinutes' => 0,
                        'daysInRange' => 1,
                        'totalWorkingDays' => 1,
                        'presentCount' => 0,
                        'leaveCount' => 0,
                        'holidayCount' => 0,
                        'absentCount' => 1,
                    ],
                    'dailyRows' => [[
                        'date' => '2026-06-01',
                        'inTime' => null,
                        'outTime' => null,
                        'workMinutes' => 0,
                        'lateMinutes' => 0,
                        'dynamicLateMinutes' => 0,
                        'attendanceType' => 'absent',
                    ]],
                ]],
                'meta' => ['total' => 1, 'page' => 1, 'per_page' => 100, 'last_page' => 1],
            ],
        ];

        $request = Request::create('/api/v1/team-attendance-details', 'GET', [
            'start_date' => '2026-06-01',
            'end_date' => '2026-06-01',
            'office_start' => '09:00',
            'tolerance_minutes' => 15,
        ]);

        $merged = app(TeamAttendanceDetailsAggregator::class)->mergeLocalAttendanceRequests($payload, $request);
        $employee = $merged['data']['employees'][0];
        $row = $employee['dailyRows'][0];

        $this->assertSame('2026-06-01 09:15:00', $row['inTime']);
        $this->assertSame('2026-06-01 18:00:00', $row['outTime']);
        $this->assertSame('present', $row['attendanceType']);
        $this->assertGreaterThan(0, $employee['summary']['totalWorkingMinutes']);
        $this->assertSame(1, $employee['summary']['presentCount']);
    }

    public function test_merge_does_not_replace_existing_earlier_in_time(): void
    {
        AttendanceRequest::query()->create([
            'employee_id' => 42,
            'sector_id' => 1,
            'request_date' => '2026-06-01',
            'request_type' => 'manual',
            'device_type' => 'mobile',
            'device_identifier' => 'dev-1',
            'requested_in_time' => '2026-06-01 10:00:00',
            'requested_out_time' => null,
            'status' => 'approved',
            'supervisor_status' => 'approved',
            'hr_status' => 'approved',
            'workflow_stage' => 'Approved',
        ]);

        $payload = [
            'data' => [
                'employees' => [[
                    'employeeId' => 42,
                    'dailyRows' => [[
                        'date' => '2026-06-01',
                        'inTime' => '2026-06-01 09:00:00',
                        'outTime' => '2026-06-01 18:00:00',
                        'workMinutes' => 540,
                        'lateMinutes' => 0,
                        'attendanceType' => 'present',
                    ]],
                    'summary' => [
                        'totalWorkingMinutes' => 540,
                        'lateCount' => 0,
                        'totalDynamicLateMinutes' => 0,
                        'daysInRange' => 1,
                        'totalWorkingDays' => 1,
                        'presentCount' => 1,
                        'leaveCount' => 0,
                        'holidayCount' => 0,
                        'absentCount' => 0,
                    ],
                ]],
            ],
        ];

        $request = Request::create('/api/v1/team-attendance-details', 'GET', [
            'start_date' => '2026-06-01',
            'end_date' => '2026-06-01',
            'office_start' => '09:00',
            'tolerance_minutes' => 15,
        ]);

        $merged = app(TeamAttendanceDetailsAggregator::class)->mergeLocalAttendanceRequests($payload, $request);

        $this->assertSame('2026-06-01 09:00:00', $merged['data']['employees'][0]['dailyRows'][0]['inTime']);
    }

    public function test_merge_fills_today_from_pending_request(): void
    {
        $today = now()->toDateString();
        $inTime = $today.' 09:05:00';
        $outTime = $today.' 18:00:00';

        AttendanceRequest::query()->create([
            'employee_id' => 42,
            'sector_id' => 1,
            'request_date' => $today,
            'request_type' => 'zkteco_daily_span',
            'device_type' => 'zkteco',
            'device_identifier' => 'SN-42',
            'requested_in_time' => $inTime,
            'requested_out_time' => $outTime,
            'status' => 'pending',
            'supervisor_status' => 'pending',
            'hr_status' => 'pending',
            'workflow_stage' => 'Requested',
        ]);

        $payload = [
            'data' => [
                'employees' => [[
                    'employeeId' => 42,
                    'dailyRows' => [[
                        'date' => $today,
                        'inTime' => null,
                        'outTime' => null,
                        'workMinutes' => 0,
                        'lateMinutes' => 0,
                        'attendanceType' => 'absent',
                    ]],
                    'summary' => [
                        'totalWorkingMinutes' => 0,
                        'lateCount' => 0,
                        'totalDynamicLateMinutes' => 0,
                        'daysInRange' => 1,
                        'totalWorkingDays' => 1,
                        'presentCount' => 0,
                        'leaveCount' => 0,
                        'holidayCount' => 0,
                        'absentCount' => 1,
                    ],
                ]],
            ],
        ];

        $request = Request::create('/api/v1/team-attendance-details', 'GET', [
            'start_date' => $today,
            'end_date' => $today,
            'office_start' => '09:00',
            'tolerance_minutes' => 15,
        ]);

        $merged = app(TeamAttendanceDetailsAggregator::class)->mergeLocalAttendanceRequests($payload, $request);
        $row = $merged['data']['employees'][0]['dailyRows'][0];

        $this->assertSame($inTime, $row['inTime']);
        $this->assertSame($outTime, $row['outTime']);
        $this->assertSame('present', $row['attendanceType']);
    }

    public function test_empty_erp_present_without_punches_becomes_absent(): void
    {
        $payload = [
            'data' => [
                'employees' => [[
                    'employeeId' => 42,
                    'dailyRows' => [[
                        'date' => '2026-08-06',
                        'inTime' => null,
                        'outTime' => null,
                        'workMinutes' => 0,
                        'lateMinutes' => 0,
                        'attendanceType' => 'Present',
                    ]],
                    'summary' => [
                        'totalWorkingMinutes' => 0,
                        'lateCount' => 0,
                        'totalDynamicLateMinutes' => 0,
                        'daysInRange' => 1,
                        'totalWorkingDays' => 1,
                        'presentCount' => 1,
                        'leaveCount' => 0,
                        'holidayCount' => 0,
                        'absentCount' => 0,
                    ],
                ]],
            ],
        ];

        $request = Request::create('/api/v1/team-attendance-details', 'GET', [
            'start_date' => '2026-08-06',
            'end_date' => '2026-08-06',
            'office_start' => '09:00',
            'tolerance_minutes' => 15,
        ]);

        $merged = app(TeamAttendanceDetailsAggregator::class)->mergeLocalAttendanceRequests($payload, $request);
        $employee = $merged['data']['employees'][0];
        $row = $employee['dailyRows'][0];

        $this->assertSame('absent', $row['attendanceType']);
        $this->assertNull($row['inTime']);
        $this->assertNull($row['outTime']);
        $this->assertSame(0, $employee['summary']['presentCount']);
        $this->assertSame(1, $employee['summary']['absentCount']);
    }

    public function test_empty_present_with_local_punches_stays_present(): void
    {
        AttendanceRequest::query()->create([
            'employee_id' => 42,
            'sector_id' => 1,
            'request_date' => '2026-08-06',
            'request_type' => 'zkteco_daily_span',
            'device_type' => 'zkteco',
            'device_identifier' => 'SN-42',
            'requested_in_time' => '2026-08-06 10:50:00',
            'requested_out_time' => '2026-08-06 17:00:00',
            'status' => 'pending',
            'workflow_stage' => 'Requested',
        ]);

        $payload = [
            'data' => [
                'employees' => [[
                    'employeeId' => 42,
                    'dailyRows' => [[
                        'date' => '2026-08-06',
                        'inTime' => null,
                        'outTime' => null,
                        'workMinutes' => 0,
                        'lateMinutes' => 0,
                        'attendanceType' => 'Present',
                    ]],
                    'summary' => [
                        'totalWorkingMinutes' => 0,
                        'lateCount' => 0,
                        'totalDynamicLateMinutes' => 0,
                        'daysInRange' => 1,
                        'totalWorkingDays' => 1,
                        'presentCount' => 1,
                        'leaveCount' => 0,
                        'holidayCount' => 0,
                        'absentCount' => 0,
                    ],
                ]],
            ],
        ];

        $request = Request::create('/api/v1/team-attendance-details', 'GET', [
            'start_date' => '2026-08-06',
            'end_date' => '2026-08-06',
            'office_start' => '09:00',
            'tolerance_minutes' => 15,
        ]);

        $merged = app(TeamAttendanceDetailsAggregator::class)->mergeLocalAttendanceRequests($payload, $request);
        $row = $merged['data']['employees'][0]['dailyRows'][0];

        $this->assertSame('2026-08-06 10:50:00', $row['inTime']);
        $this->assertSame('2026-08-06 17:00:00', $row['outTime']);
        $this->assertSame('present', strtolower((string) $row['attendanceType']));
        $this->assertSame(1, $merged['data']['employees'][0]['summary']['presentCount']);
    }

    public function test_holiday_without_punches_stays_holiday(): void
    {
        $payload = [
            'data' => [
                'employees' => [[
                    'employeeId' => 42,
                    'dailyRows' => [[
                        'date' => '2026-08-05',
                        'inTime' => null,
                        'outTime' => null,
                        'workMinutes' => 0,
                        'lateMinutes' => 0,
                        'attendanceType' => 'Holiday',
                    ]],
                    'summary' => [
                        'totalWorkingMinutes' => 0,
                        'lateCount' => 0,
                        'totalDynamicLateMinutes' => 0,
                        'daysInRange' => 1,
                        'totalWorkingDays' => 0,
                        'presentCount' => 0,
                        'leaveCount' => 0,
                        'holidayCount' => 1,
                        'absentCount' => 0,
                    ],
                ]],
            ],
        ];

        $request = Request::create('/api/v1/team-attendance-details', 'GET', [
            'start_date' => '2026-08-05',
            'end_date' => '2026-08-05',
            'office_start' => '09:00',
            'tolerance_minutes' => 15,
        ]);

        $merged = app(TeamAttendanceDetailsAggregator::class)->mergeLocalAttendanceRequests($payload, $request);
        $employee = $merged['data']['employees'][0];

        $this->assertSame('Holiday', $employee['dailyRows'][0]['attendanceType']);
        $this->assertSame(1, $employee['summary']['holidayCount']);
        $this->assertSame(0, $employee['summary']['absentCount']);
    }

    public function test_blank_string_in_out_present_becomes_absent(): void
    {
        $payload = [
            'data' => [
                'employees' => [[
                    'employeeId' => 42,
                    'dailyRows' => [[
                        'date' => '2026-08-09',
                        'inTime' => '   ',
                        'outTime' => '',
                        'workMinutes' => 0,
                        'lateMinutes' => 0,
                        'attendanceType' => 'present',
                    ]],
                    'summary' => [
                        'totalWorkingMinutes' => 0,
                        'lateCount' => 0,
                        'totalDynamicLateMinutes' => 0,
                        'daysInRange' => 1,
                        'totalWorkingDays' => 1,
                        'presentCount' => 1,
                        'leaveCount' => 0,
                        'holidayCount' => 0,
                        'absentCount' => 0,
                    ],
                ]],
            ],
        ];

        $request = Request::create('/api/v1/team-attendance-details', 'GET', [
            'start_date' => '2026-08-09',
            'end_date' => '2026-08-09',
            'office_start' => '09:00',
            'tolerance_minutes' => 15,
        ]);

        $merged = app(TeamAttendanceDetailsAggregator::class)->mergeLocalAttendanceRequests($payload, $request);
        $row = $merged['data']['employees'][0]['dailyRows'][0];

        $this->assertSame('absent', $row['attendanceType']);
        $this->assertSame(1, $merged['data']['employees'][0]['summary']['absentCount']);
    }

    public function test_dynamic_late_minutes_use_the_employee_shift_window(): void
    {
        config([
            'erp.enabled' => true,
            'erp.base_url' => 'http://erp.test',
            'erp.token' => 'test-token',
        ]);
        Cache::flush();

        Http::fake([
            'http://erp.test/api/v1/integration/employee-shift-windows-bulk*' => Http::response([
                'success' => true,
                'grace_minutes' => 0,
                'shifts' => [
                    42 => [
                        'name' => 'Night',
                        'start_time' => '10:00:00',
                        'end_time' => '19:00:00',
                    ],
                    43 => [
                        'name' => 'Night',
                        'start_time' => '10:00:00',
                        'end_time' => '19:00:00',
                    ],
                ],
            ], 200),
            'http://erp.test/api/v1/integration/employee-shift-window*' => Http::response([
                'success' => true,
                'pin' => '42',
                'shift' => [
                    'id' => 3,
                    'name' => 'Night',
                    'start_time' => '10:00:00',
                    'end_time' => '19:00:00',
                    'sector_id' => 1,
                ],
                'grace_minutes' => 0,
                'window' => [
                    'in' => ['state' => 'late', 'deadline' => '2026-06-01T10:00:00+00:00', 'late_minutes' => 20, 'grace_minutes' => 0],
                    'out' => ['state' => 'open', 'deadline' => '2026-06-01T19:00:00+00:00', 'late_minutes' => 0, 'grace_minutes' => 0],
                ],
            ], 200),
            '*' => Http::response([], 404),
        ]);

        $payload = [
            'data' => [
                'employees' => [
                    [
                        'employeeId' => 42,
                        'dailyRows' => [[
                            'date' => '2026-06-01',
                            'inTime' => '2026-06-01 10:20:00',
                            'outTime' => '2026-06-01 19:00:00',
                            'workMinutes' => 520,
                            'lateMinutes' => 0,
                            'attendanceType' => 'present',
                        ]],
                    ],
                    [
                        'employeeId' => 43,
                        'dailyRows' => [[
                            'date' => '2026-06-01',
                            'inTime' => '2026-06-01 09:00:00',
                            'outTime' => '2026-06-01 19:00:00',
                            'workMinutes' => 600,
                            'lateMinutes' => 0,
                            'attendanceType' => 'present',
                        ]],
                    ],
                ],
            ],
        ];

        $request = Request::create('/api/v1/team-attendance-details', 'GET', [
            'start_date' => '2026-06-01',
            'end_date' => '2026-06-01',
        ]);

        $merged = app(TeamAttendanceDetailsAggregator::class)->mergeLocalAttendanceRequests($payload, $request);
        $employee = $merged['data']['employees'][0];
        $row = $employee['dailyRows'][0];

        $this->assertSame(20, $row['dynamicLateMinutes']);
        $this->assertFalse($row['lateFromFallback']);
        $this->assertSame('10:00:00', $employee['shift']['start_time']);
        $this->assertFalse($employee['summary']['lateFromFallback']);

        // One bulk call for the whole page — never one lookup per employee.
        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => str_contains($request->url(), 'employee-shift-windows-bulk'));
        Http::assertNotSent(fn ($request) => str_contains($request->url(), '/employee-shift-window?'));
    }

    public function test_dynamic_late_minutes_flag_the_default_window_when_the_shift_is_unknown(): void
    {
        $payload = [
            'data' => [
                'employees' => [[
                    'employeeId' => 42,
                    'dailyRows' => [[
                        'date' => '2026-06-01',
                        'inTime' => '2026-06-01 10:20:00',
                        'outTime' => '2026-06-01 19:00:00',
                        'workMinutes' => 520,
                        'lateMinutes' => 0,
                        'attendanceType' => 'present',
                    ]],
                ]],
            ],
        ];

        $request = Request::create('/api/v1/team-attendance-details', 'GET', [
            'start_date' => '2026-06-01',
            'end_date' => '2026-06-01',
            'office_start' => '09:00',
            'tolerance_minutes' => 15,
        ]);

        $merged = app(TeamAttendanceDetailsAggregator::class)->mergeLocalAttendanceRequests($payload, $request);
        $employee = $merged['data']['employees'][0];
        $row = $employee['dailyRows'][0];

        $this->assertSame(65, $row['dynamicLateMinutes']);
        $this->assertTrue($row['lateFromFallback']);
        $this->assertNull($employee['shift']);
        $this->assertTrue($employee['summary']['lateFromFallback']);
    }

    public function test_merge_sets_directional_device_fields_from_local_request(): void
    {
        AttendanceRequest::query()->create([
            'employee_id' => 1904,
            'sector_id' => 1,
            'request_date' => '2026-11-21',
            'request_type' => 'zkteco_daily_span',
            'device_type' => 'zkteco',
            'device_identifier' => 'VGU6251500098',
            'requested_in_time' => '2026-11-21 10:57:00',
            'requested_out_time' => '2026-11-21 15:08:00',
            'status' => 'pending',
            'workflow_stage' => 'Requested',
        ]);

        $payload = [
            'data' => [
                'employees' => [[
                    'employeeId' => 1904,
                    'dailyRows' => [[
                        'date' => '2026-11-21',
                        'inTime' => null,
                        'outTime' => null,
                        'workMinutes' => 0,
                        'lateMinutes' => 0,
                        'attendanceType' => 'absent',
                        'inDeviceType' => null,
                        'inDeviceIdentifier' => null,
                        'outDeviceType' => null,
                        'outDeviceIdentifier' => null,
                    ]],
                    'summary' => [
                        'totalWorkingMinutes' => 0,
                        'lateCount' => 0,
                        'totalDynamicLateMinutes' => 0,
                        'daysInRange' => 1,
                        'totalWorkingDays' => 1,
                        'presentCount' => 0,
                        'leaveCount' => 0,
                        'holidayCount' => 0,
                        'absentCount' => 1,
                    ],
                ]],
            ],
        ];

        $request = Request::create('/api/v1/team-attendance-details', 'GET', [
            'start_date' => '2026-11-21',
            'end_date' => '2026-11-21',
            'office_start' => '09:00',
            'tolerance_minutes' => 15,
        ]);

        $merged = app(TeamAttendanceDetailsAggregator::class)->mergeLocalAttendanceRequests($payload, $request);
        $row = $merged['data']['employees'][0]['dailyRows'][0];

        $this->assertSame('2026-11-21 10:57:00', $row['inTime']);
        $this->assertSame('2026-11-21 15:08:00', $row['outTime']);
        $this->assertSame('zkteco', $row['inDeviceType']);
        $this->assertSame('VGU6251500098', $row['inDeviceIdentifier']);
        $this->assertSame('zkteco', $row['outDeviceType']);
        $this->assertSame('VGU6251500098', $row['outDeviceIdentifier']);
    }

    public function test_merge_does_not_overwrite_existing_directional_device_fields(): void
    {
        AttendanceRequest::query()->create([
            'employee_id' => 1904,
            'sector_id' => 1,
            'request_date' => '2026-11-22',
            'request_type' => 'zkteco_daily_span',
            'device_type' => 'zkteco',
            'device_identifier' => 'VGU6251500098',
            'requested_in_time' => null,
            'requested_out_time' => '2026-11-22 18:45:00',
            'status' => 'pending',
            'workflow_stage' => 'Requested',
        ]);

        $payload = [
            'data' => [
                'employees' => [[
                    'employeeId' => 1904,
                    'dailyRows' => [[
                        'date' => '2026-11-22',
                        'inTime' => null,
                        'outTime' => null,
                        'workMinutes' => 0,
                        'lateMinutes' => 0,
                        'attendanceType' => 'absent',
                        'inDeviceType' => 'android',
                        'inDeviceIdentifier' => 'AND-1',
                        'outDeviceType' => null,
                        'outDeviceIdentifier' => null,
                    ]],
                    'summary' => [
                        'totalWorkingMinutes' => 0,
                        'lateCount' => 0,
                        'totalDynamicLateMinutes' => 0,
                        'daysInRange' => 1,
                        'totalWorkingDays' => 1,
                        'presentCount' => 0,
                        'leaveCount' => 0,
                        'holidayCount' => 0,
                        'absentCount' => 1,
                    ],
                ]],
            ],
        ];

        $request = Request::create('/api/v1/team-attendance-details', 'GET', [
            'start_date' => '2026-11-22',
            'end_date' => '2026-11-22',
            'office_start' => '09:00',
            'tolerance_minutes' => 15,
        ]);

        $merged = app(TeamAttendanceDetailsAggregator::class)->mergeLocalAttendanceRequests($payload, $request);
        $row = $merged['data']['employees'][0]['dailyRows'][0];

        $this->assertSame('android', $row['inDeviceType']);
        $this->assertSame('AND-1', $row['inDeviceIdentifier']);
        $this->assertSame('zkteco', $row['outDeviceType']);
        $this->assertSame('VGU6251500098', $row['outDeviceIdentifier']);
    }

    public function test_summary_counts_empty_weekend_days_as_non_working(): void
    {
        $payload = [
            'data' => [
                'employees' => [[
                    'employeeId' => 42,
                    'joiningDate' => '2026-01-01',
                    'dailyRows' => [
                        ['date' => '2026-11-20', 'inTime' => null, 'outTime' => null, 'workMinutes' => 0, 'lateMinutes' => 0, 'attendanceType' => null],
                        ['date' => '2026-11-21', 'inTime' => null, 'outTime' => null, 'workMinutes' => 0, 'lateMinutes' => 0, 'attendanceType' => null],
                        ['date' => '2026-11-22', 'inTime' => null, 'outTime' => null, 'workMinutes' => 0, 'lateMinutes' => 0, 'attendanceType' => null],
                    ],
                    'summary' => [
                        'totalWorkingMinutes' => 0,
                        'lateCount' => 0,
                        'totalDynamicLateMinutes' => 0,
                        'daysInRange' => 3,
                        'totalWorkingDays' => 3,
                        'presentCount' => 0,
                        'leaveCount' => 0,
                        'holidayCount' => 0,
                        'absentCount' => 3,
                    ],
                ]],
            ],
        ];

        $request = Request::create('/api/v1/team-attendance-details', 'GET', [
            'start_date' => '2026-11-20',
            'end_date' => '2026-11-22',
            'office_start' => '09:00',
            'tolerance_minutes' => 15,
        ]);

        $merged = app(TeamAttendanceDetailsAggregator::class)->mergeLocalAttendanceRequests($payload, $request);
        $summary = $merged['data']['employees'][0]['summary'];

        $this->assertSame(2, $summary['nonWorkingCount']);
        $this->assertSame(1, $summary['absentCount']);
        $this->assertSame(1, $summary['totalWorkingDays']);
    }

    public function test_pagination_meta_keeps_erp_total_when_total_exceeds_page_size(): void
    {
        $payload = [
            'data' => [
                'employees' => [
                    ['employeeId' => 42, 'dailyRows' => [], 'summary' => []],
                    ['employeeId' => 43, 'dailyRows' => [], 'summary' => []],
                ],
                'meta' => ['total' => 250, 'page' => 1, 'per_page' => 100, 'last_page' => 3],
            ],
        ];

        $request = Request::create('/api/v1/team-attendance-details', 'GET', [
            'start_date' => '2026-11-20',
            'end_date' => '2026-11-21',
        ]);

        $merged = app(TeamAttendanceDetailsAggregator::class)->mergeLocalAttendanceRequests($payload, $request);
        $meta = $merged['data']['meta'];

        $this->assertSame(250, $meta['total']);
        $this->assertSame(3, $meta['last_page']);
        $this->assertSame(1, $meta['page']);
    }

    public function test_include_placeholders_zero_skips_placeholder_employees(): void
    {
        AttendanceRequest::query()->create([
            'employee_id' => 999,
            'sector_id' => 1,
            'request_date' => '2026-11-21',
            'request_type' => 'zkteco_daily_span',
            'device_type' => 'zkteco',
            'device_identifier' => 'SN-999',
            'requested_in_time' => '2026-11-21 09:00:00',
            'requested_out_time' => '2026-11-21 18:00:00',
            'status' => 'pending',
            'workflow_stage' => 'Requested',
        ]);

        $payload = [
            'data' => [
                'employees' => [[
                    'employeeId' => 42,
                    'dailyRows' => [[
                        'date' => '2026-11-21',
                        'inTime' => null,
                        'outTime' => null,
                        'workMinutes' => 0,
                        'lateMinutes' => 0,
                        'attendanceType' => 'absent',
                    ]],
                    'summary' => [],
                ]],
                'meta' => ['total' => 1, 'page' => 1, 'per_page' => 100, 'last_page' => 1],
            ],
        ];

        $request = Request::create('/api/v1/team-attendance-details', 'GET', [
            'start_date' => '2026-11-21',
            'end_date' => '2026-11-21',
            'sector_id' => 1,
            'include_placeholders' => 0,
            'office_start' => '09:00',
            'tolerance_minutes' => 15,
        ]);

        $merged = app(TeamAttendanceDetailsAggregator::class)->mergeLocalAttendanceRequests($payload, $request);

        $this->assertCount(1, $merged['data']['employees']);
        $this->assertSame(42, $merged['data']['employees'][0]['employeeId']);
    }

    public function test_gps_accuracy_is_filled_from_nearest_ping_for_terminal_punch(): void
    {
        AttendanceRequest::query()->create([
            'employee_id' => 42,
            'sector_id' => 1,
            'request_date' => '2026-11-21',
            'request_type' => 'zkteco_daily_span',
            'device_type' => 'zkteco',
            'device_identifier' => 'SN-42',
            'requested_in_time' => '2026-11-21 10:57:00',
            'requested_out_time' => null,
            'status' => 'pending',
            'workflow_stage' => 'Requested',
        ]);

        DB::table('mobile_location_pings')->insert([
            'employee_id' => 42,
            'lat' => 23.7,
            'lng' => 90.4,
            'address' => 'Head Office',
            'accuracy_m' => 12.5,
            'captured_at' => '2026-11-21 10:50:00',
            'source' => 'foreground',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $payload = [
            'data' => [
                'employees' => [[
                    'employeeId' => 42,
                    'dailyRows' => [[
                        'date' => '2026-11-21',
                        'inTime' => null,
                        'outTime' => null,
                        'workMinutes' => 0,
                        'lateMinutes' => 0,
                        'attendanceType' => 'absent',
                    ]],
                    'summary' => [],
                ]],
            ],
        ];

        $request = Request::create('/api/v1/team-attendance-details', 'GET', [
            'start_date' => '2026-11-21',
            'end_date' => '2026-11-21',
            'office_start' => '09:00',
            'tolerance_minutes' => 15,
        ]);

        $merged = app(TeamAttendanceDetailsAggregator::class)->mergeLocalAttendanceRequests($payload, $request);
        $row = $merged['data']['employees'][0]['dailyRows'][0];

        $this->assertSame('2026-11-21 10:57:00', $row['inTime']);
        $this->assertSame(12.5, $row['gpsAccuracyMeters']);
    }
}
