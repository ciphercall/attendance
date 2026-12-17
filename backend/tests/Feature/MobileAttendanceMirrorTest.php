<?php

namespace Tests\Feature;

use App\Jobs\MirrorMobileDayToHrm;
use App\Models\AttendanceRequest;
use App\Models\ErpEmployee;
use App\Services\AttendanceRequestWorkflowService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class MobileAttendanceMirrorTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = 'mirror-service-token';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'erp.enabled' => false,
            'integration.service_token' => self::TOKEN,
            'integration.hrm_base_url' => 'http://hrm.test',
        ]);

        ErpEmployee::query()->create([
            'erp_employee_id' => 7001,
            'emp_id' => 'emp-7001',
            'pin' => 7001,
            'name' => 'Mirror Employee',
            'sector_id' => 4,
        ]);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function postDay(array $payload, ?string $token = self::TOKEN): TestResponse
    {
        $headers = ['Accept' => 'application/json'];

        if ($token !== null) {
            $headers['Authorization'] = 'Bearer '.$token;
        }

        return $this->postJson('/api/v1/integration/mobile-attendance-day', $payload, $headers);
    }

    public function test_mirror_span_merges_earlier_in_and_later_out(): void
    {
        AttendanceRequest::query()->create([
            'employee_id' => 7001,
            'device_type' => 'zkteco',
            'device_identifier' => 'VGU7001001',
            'request_date' => '2026-11-20',
            'request_type' => 'zkteco_daily_span',
            'requested_in_time' => '2026-11-20 09:30:00',
            'requested_out_time' => '2026-11-20 17:00:00',
            'status' => 'approved',
            'supervisor_status' => 'approved',
            'hr_status' => 'approved',
            'workflow_stage' => 'HR Approved',
        ]);

        $this->postDay([
            'employeeId' => 7001,
            'attDate' => '2026-11-20',
            'inTime' => '2026-11-20 09:00:00',
            'outTime' => '2026-11-20 17:45:00',
            'requestType' => 'self_punch',
            'origin' => 'hrm',
        ])
            ->assertOk()
            ->assertJsonPath('employeeId', 7001)
            ->assertJsonPath('attDate', '2026-11-20')
            ->assertJsonPath('inTime', '2026-11-20 09:00:00')
            ->assertJsonPath('outTime', '2026-11-20 17:45:00')
            ->assertJsonPath('changed', true);

        $row = AttendanceRequest::query()->where('employee_id', 7001)->firstOrFail();

        $this->assertSame('2026-11-20 09:00:00', $row->requested_in_time?->format('Y-m-d H:i:s'));
        $this->assertSame('2026-11-20 17:45:00', $row->requested_out_time?->format('Y-m-d H:i:s'));
        $this->assertSame('mixed', $row->device_type, 'A day with a mobile punch is no longer machine-owned.');
        $this->assertSame('pending', $row->status, 'A changed day reopens the workflow.');
        $this->assertNotNull($row->mirrored_at, 'A mirrored day is never forwarded back.');
    }

    public function test_mirrored_day_keeps_the_phone_fix_and_never_relocates_it(): void
    {
        $this->postDay([
            'employeeId' => 7001,
            'attDate' => '2026-11-22',
            'inTime' => '2026-11-22 08:29:00',
            'requestType' => 'self_punch',
            'origin' => 'hrm',
            'lat' => 23.8103,
            'lng' => 90.4125,
            'address' => 'Gulshan, Dhaka',
        ])
            ->assertOk()
            ->assertJsonPath('lat', 23.8103)
            ->assertJsonPath('lng', 90.4125)
            ->assertJsonPath('address', 'Gulshan, Dhaka')
            ->assertJsonPath('changed', true);

        $row = AttendanceRequest::query()->where('employee_id', 7001)->firstOrFail();
        $this->assertEqualsWithDelta(23.8103, (float) $row->lat, 0.00001);
        $this->assertEqualsWithDelta(90.4125, (float) $row->lng, 0.00001);
        $this->assertSame('Gulshan, Dhaka', $row->address);

        // A later mirror carrying a different fix must not move the punch.
        $this->postDay([
            'employeeId' => 7001,
            'attDate' => '2026-11-22',
            'outTime' => '2026-11-22 18:05:00',
            'requestType' => 'self_punch',
            'origin' => 'hrm',
            'lat' => 24.0,
            'lng' => 91.0,
            'address' => 'Somewhere Else',
        ])
            ->assertOk()
            ->assertJsonPath('lat', 23.8103)
            ->assertJsonPath('lng', 90.4125)
            ->assertJsonPath('address', 'Gulshan, Dhaka');
    }

    public function test_second_identical_mirror_is_a_no_op_and_keeps_an_approved_day(): void
    {
        $payload = [
            'employeeId' => 7001,
            'attDate' => '2026-11-21',
            'inTime' => '2026-11-21 09:05:00',
            'outTime' => '2026-11-21 17:10:00',
            'requestType' => 'self_punch',
            'origin' => 'hrm',
        ];

        $this->postDay($payload)->assertOk()->assertJsonPath('changed', true);

        $row = AttendanceRequest::query()->where('employee_id', 7001)->firstOrFail();
        $row->update([
            'status' => 'approved',
            'supervisor_status' => 'approved',
            'hr_status' => 'approved',
            'workflow_stage' => 'HR Approved',
        ]);

        $this->postDay($payload)->assertOk()->assertJsonPath('changed', false);

        $row->refresh();
        $this->assertSame('approved', $row->status);
        $this->assertSame('approved', $row->hr_status);
        $this->assertSame('HR Approved', $row->workflow_stage);
        $this->assertSame('2026-11-21 09:05:00', $row->requested_in_time?->format('Y-m-d H:i:s'));
        $this->assertSame('2026-11-21 17:10:00', $row->requested_out_time?->format('Y-m-d H:i:s'));
    }

    public function test_mirror_creates_a_missing_day_as_android(): void
    {
        $this->postDay([
            'employeeId' => 7001,
            'attDate' => '2026-11-22',
            'inTime' => '2026-11-22 09:15:00',
            'outTime' => null,
            'requestType' => 'self_punch',
            'origin' => 'hrm',
        ])
            ->assertOk()
            ->assertJsonPath('inTime', '2026-11-22 09:15:00')
            ->assertJsonPath('outTime', null)
            ->assertJsonPath('changed', true);

        $row = AttendanceRequest::query()->where('employee_id', 7001)->firstOrFail();

        $this->assertSame('android', $row->device_type);
        $this->assertSame('self_punch', $row->request_type);
        $this->assertSame(4, (int) $row->sector_id, 'The day belongs to the employee sector.');
        $this->assertSame('Requested', $row->workflow_stage);
        $this->assertSame('pending', $row->status);
    }

    public function test_mirror_accepts_an_out_only_day(): void
    {
        $this->postDay([
            'employeeId' => 7001,
            'attDate' => '2026-11-23',
            'inTime' => null,
            'outTime' => '2026-11-23 18:00:00',
            'requestType' => 'self_punch',
            'origin' => 'hrm',
        ])
            ->assertOk()
            ->assertJsonPath('inTime', null)
            ->assertJsonPath('outTime', '2026-11-23 18:00:00')
            ->assertJsonPath('changed', true);
    }

    public function test_the_mirror_is_a_cross_domain_endpoint_without_a_guard(): void
    {
        // Cross-domain integration endpoints stay outside the auth middleware, so
        // a bearer token is accepted but never required.
        $payload = [
            'employeeId' => 7001,
            'attDate' => '2026-11-24',
            'inTime' => '2026-11-24 09:00:00',
            'outTime' => null,
        ];

        $this->postDay($payload, null)->assertOk()->assertJsonPath('changed', true);
        $this->postDay($payload, 'any-value')->assertOk()->assertJsonPath('changed', false);

        $this->assertDatabaseCount('new_attendance_requests', 1);
    }

    public function test_mirror_rejects_an_unknown_employee(): void
    {
        $this->postDay([
            'employeeId' => 999999,
            'attDate' => '2026-11-24',
            'inTime' => '2026-11-24 09:00:00',
            'outTime' => null,
        ])->assertStatus(422);

        $this->assertDatabaseCount('new_attendance_requests', 0);
    }

    public function test_mirror_rejects_malformed_dates(): void
    {
        $this->postDay([
            'employeeId' => 7001,
            'attDate' => '24-11-2026',
            'inTime' => '2026-11-24 09:00:00',
        ])->assertStatus(422);

        $this->postDay([
            'employeeId' => 7001,
            'attDate' => '2026-11-24',
            'inTime' => '2026-11-24T09:00:00',
        ])->assertStatus(422);

        $this->assertDatabaseCount('new_attendance_requests', 0);
    }

    public function test_outbound_job_posts_the_contract_and_stamps_mirrored_at(): void
    {
        Http::fake([
            'http://hrm.test/api/v1/integration/mobile-attendance-day' => Http::response(['changed' => true], 200),
        ]);

        $row = $this->mobileDay('2026-11-25');

        MirrorMobileDayToHrm::dispatchSync($row->id);

        Http::assertSent(function ($request): bool {
            return $request->url() === 'http://hrm.test/api/v1/integration/mobile-attendance-day'
                && $request->hasHeader('Authorization', 'Bearer '.self::TOKEN)
                && $request['employeeId'] === 7001
                && $request['attDate'] === '2026-11-25'
                && $request['inTime'] === '2026-11-25 09:00:00'
                && $request['outTime'] === '2026-11-25 17:00:00'
                && $request['requestType'] === 'self_punch'
                && $request['origin'] === 'zkteco';
        });

        $this->assertNotNull($row->fresh()->mirrored_at);
    }

    public function test_outbound_job_posts_a_zkteco_machine_day(): void
    {
        Http::fake([
            'http://hrm.test/api/v1/integration/mobile-attendance-day' => Http::response(['changed' => true], 200),
        ]);

        $row = AttendanceRequest::query()->create([
            'employee_id' => 7001,
            'device_type' => 'zkteco',
            'device_identifier' => 'VGU7001001',
            'request_date' => '2026-11-27',
            'request_type' => 'zkteco_daily_span',
            'requested_in_time' => '2026-11-27 09:00:00',
            'requested_out_time' => '2026-11-27 17:00:00',
            'status' => 'pending',
            'supervisor_status' => 'pending',
            'hr_status' => 'pending',
            'workflow_stage' => 'Requested',
        ]);

        MirrorMobileDayToHrm::dispatchSync($row->id);

        Http::assertSent(function ($request): bool {
            return $request->url() === 'http://hrm.test/api/v1/integration/mobile-attendance-day'
                && $request->hasHeader('Authorization', 'Bearer '.self::TOKEN)
                && $request['employeeId'] === 7001
                && $request['attDate'] === '2026-11-27'
                && $request['inTime'] === '2026-11-27 09:00:00'
                && $request['outTime'] === '2026-11-27 17:00:00'
                && $request['requestType'] === 'zkteco_daily_span'
                && $request['origin'] === 'zkteco'
                && $request['deviceType'] === 'zkteco'
                && $request['deviceIdentifier'] === 'VGU7001001'
                && $request['inDeviceType'] === 'zkteco'
                && $request['outDeviceType'] === 'zkteco'
                && $request['inDeviceIdentifier'] === 'VGU7001001'
                && $request['outDeviceIdentifier'] === 'VGU7001001'
                && $request['lat'] === null
                && $request['lng'] === null;
        });

        $this->assertNotNull($row->fresh()->mirrored_at);
    }

    public function test_outbound_job_posts_a_hikvision_machine_day(): void
    {
        Http::fake([
            'http://hrm.test/api/v1/integration/mobile-attendance-day' => Http::response(['changed' => true], 200),
        ]);

        $row = AttendanceRequest::query()->create([
            'employee_id' => 7001,
            'device_type' => 'hikvision',
            'device_identifier' => 'GR9698632',
            'request_date' => '2026-11-28',
            'request_type' => 'hikvision_daily_span',
            'requested_in_time' => '2026-11-28 09:05:00',
            'requested_out_time' => null,
            'status' => 'pending',
            'supervisor_status' => 'pending',
            'hr_status' => 'pending',
            'workflow_stage' => 'Requested',
        ]);

        MirrorMobileDayToHrm::dispatchSync($row->id);

        Http::assertSent(function ($request): bool {
            return $request->url() === 'http://hrm.test/api/v1/integration/mobile-attendance-day'
                && $request->hasHeader('Authorization', 'Bearer '.self::TOKEN)
                && $request['employeeId'] === 7001
                && $request['attDate'] === '2026-11-28'
                && $request['inTime'] === '2026-11-28 09:05:00'
                && $request['outTime'] === null
                && $request['requestType'] === 'hikvision_daily_span'
                && $request['origin'] === 'zkteco'
                && $request['deviceType'] === 'hikvision'
                && $request['deviceIdentifier'] === 'GR9698632'
                && $request['inDeviceType'] === 'hikvision'
                && $request['outDeviceType'] === null
                && $request['inDeviceIdentifier'] === 'GR9698632'
                && $request['outDeviceIdentifier'] === null
                && $request['lat'] === null
                && $request['lng'] === null;
        });

        $this->assertNotNull($row->fresh()->mirrored_at);
    }

    public function test_outbound_job_leaves_mirrored_at_null_when_hrm_rejects(): void
    {
        Http::fake([
            'http://hrm.test/api/v1/integration/mobile-attendance-day' => Http::response(['errorMsg' => 'nope'], 422),
        ]);

        $row = $this->mobileDay('2026-11-26');

        try {
            MirrorMobileDayToHrm::dispatchSync($row->id);
        } catch (\Throwable) {
            // The job rethrows so the queue retries; the day stays in the outbox.
        }

        $this->assertNull($row->fresh()->mirrored_at);
    }

    public function test_command_queues_unmirrored_mobile_and_machine_days(): void
    {
        Queue::fake();

        $due = $this->mobileDay(now()->toDateString());

        $this->mobileDay(now()->toDateString(), mirrored: true, employeeId: 7003);

        $machine = AttendanceRequest::query()->create([
            'employee_id' => 7002,
            'device_type' => 'zkteco',
            'device_identifier' => 'VGU7002001',
            'request_date' => now()->toDateString(),
            'request_type' => 'zkteco_daily_span',
            'requested_in_time' => now()->setTime(9, 0),
            'status' => 'pending',
        ]);

        $nonMirrorable = AttendanceRequest::query()->create([
            'employee_id' => 7004,
            'device_type' => 'manual',
            'request_date' => now()->toDateString(),
            'request_type' => 'manual_attendance',
            'requested_in_time' => now()->setTime(9, 0),
            'status' => 'pending',
        ]);

        $alreadyMirrored = AttendanceRequest::query()->where('employee_id', 7003)
            ->where('request_type', 'self_punch')
            ->firstOrFail();

        $this->artisan('attendance:mirror-mobile', ['--days' => 7])->assertSuccessful();

        Queue::assertPushed(MirrorMobileDayToHrm::class, 2);
        Queue::assertPushed(
            MirrorMobileDayToHrm::class,
            fn (MirrorMobileDayToHrm $job): bool => $job->attendanceRequestId === $due->id
        );
        Queue::assertPushed(
            MirrorMobileDayToHrm::class,
            fn (MirrorMobileDayToHrm $job): bool => $job->attendanceRequestId === $machine->id
        );
        Queue::assertNotPushed(
            MirrorMobileDayToHrm::class,
            fn (MirrorMobileDayToHrm $job): bool => $job->attendanceRequestId === $nonMirrorable->id
        );
        Queue::assertNotPushed(
            MirrorMobileDayToHrm::class,
            fn (MirrorMobileDayToHrm $job): bool => $job->attendanceRequestId === $alreadyMirrored->id
        );
    }

    public function test_a_machine_punch_queues_the_mirror_job(): void
    {
        Queue::fake();

        // ERP is disabled in setUp, so no shift-window HTTP is needed: the
        // window resolves neutral against the local employee copy.
        Carbon::setTestNow(Carbon::parse('2026-11-29 18:00:00', config('app.timezone')));

        try {
            app(AttendanceRequestWorkflowService::class)->recordVendorAccessEvent(
                'VGU7001001',
                7001,
                Carbon::parse('2026-11-29 09:00:00', config('app.timezone')),
                0,
                'rtlog',
                'zkteco',
            );
        } finally {
            Carbon::setTestNow();
        }

        $row = AttendanceRequest::query()->where('employee_id', 7001)->firstOrFail();

        $this->assertSame('zkteco_daily_span', $row->request_type);
        $this->assertSame('zkteco', $row->device_type);

        Queue::assertPushed(
            MirrorMobileDayToHrm::class,
            fn (MirrorMobileDayToHrm $job): bool => $job->attendanceRequestId === (int) $row->id
        );
    }

    private function mobileDay(string $attDate, bool $mirrored = false, int $employeeId = 7001): AttendanceRequest
    {
        return AttendanceRequest::query()->create([
            'employee_id' => $employeeId,
            'device_type' => 'android',
            'request_date' => $attDate,
            'request_type' => 'self_punch',
            'requested_in_time' => $attDate.' 09:00:00',
            'requested_out_time' => $attDate.' 17:00:00',
            'status' => 'pending',
            'supervisor_status' => 'pending',
            'hr_status' => 'pending',
            'workflow_stage' => 'Requested',
            'mirrored_at' => $mirrored ? Carbon::now() : null,
        ]);
    }
}
