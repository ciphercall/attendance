<?php

namespace Tests\Feature;

use App\Models\AttendanceDevice;
use App\Models\AttendanceRequest;
use App\Models\ErpEmployee;
use App\Models\HikvisionAccessEvent;
use App\Models\HikvisionDevice;
use App\Models\HikvisionDeviceCommand;
use App\Services\Hikvision\HikvisionPersonIngestionService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

class HikvisionEventPullTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
    }

    private function approvedDevice(string $deviceId = 'GR9698632', int $sectorId = 1): HikvisionDevice
    {
        ErpEmployee::query()->firstOrCreate(
            ['erp_employee_id' => 1904],
            ['emp_id' => 'emp-1904', 'pin' => 1904, 'name' => 'Employee 1904', 'sector_id' => 1]
        );

        $attendance = AttendanceDevice::query()->create([
            'device_type' => 'hikvision',
            'device_identifier' => $deviceId,
            'device_sn' => $deviceId,
            'device_name' => 'Hikvision MinMoe',
            'status' => 'approved',
            'sector_id' => $sectorId,
        ]);

        return HikvisionDevice::query()->create([
            'device_id' => $deviceId,
            'attendance_device_id' => $attendance->id,
            'status' => 'registered',
        ]);
    }

    /**
     * Builds the AcsEvent response the device returns for a pull, exactly as the
     * Access Control Protocol documents it (InfoList with major/minor/time).
     *
     * @param  array<int, array<string, mixed>>  $items
     * @return array<string, mixed>
     */
    private function acsResponse(array $items, string $status = 'OK', int $position = 0): array
    {
        return [
            'AcsEvent' => [
                'searchID' => 'test',
                'responseStatusStrg' => $status,
                'numOfMatches' => count($items),
                'totalMatches' => count($items),
                'searchResultPosition' => $position,
                'InfoList' => $items,
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function item(string $time, array $overrides = []): array
    {
        return array_merge([
            'major' => 5,
            'minor' => 75,
            'time' => $time,
            'employeeNoString' => '1904',
            'cardNo' => '',
            'serialNo' => 1,
            'doorNo' => 1,
            'currentVerifyMode' => 'face',
            'attendanceStatus' => 'undefined',
        ], $overrides);
    }

    private function ingest(HikvisionDevice $device, array $response): int
    {
        return app(HikvisionPersonIngestionService::class)->ingestAcsEvent($device, $response);
    }

    public function test_a_pulled_check_in_creates_an_access_event_and_attendance(): void
    {
        $device = $this->approvedDevice();

        $count = $this->ingest($device, $this->acsResponse([
            $this->item('2026-11-11T09:15:00+06:00', ['attendanceStatus' => 'checkIn']),
        ]));

        $this->assertSame(1, $count);
        $this->assertSame(1, HikvisionAccessEvent::query()->count());

        $row = AttendanceRequest::query()->where('employee_id', 1904)->first();
        $this->assertNotNull($row, 'A pulled punch must create an attendance request.');
        $this->assertSame('hikvision', $row->device_type);
        $this->assertSame('09:15', Carbon::parse($row->requested_in_time)->format('H:i'));
        $this->assertNull($row->requested_out_time);
    }

    public function test_pulled_in_and_out_land_on_one_day_row(): void
    {
        $device = $this->approvedDevice();

        $this->ingest($device, $this->acsResponse([
            $this->item('2026-11-11T09:15:00+06:00', ['attendanceStatus' => 'checkIn', 'serialNo' => 1]),
            $this->item('2026-11-11T18:30:00+06:00', ['attendanceStatus' => 'checkOut', 'serialNo' => 2]),
        ]));

        $rows = AttendanceRequest::query()->where('employee_id', 1904)->get();

        $this->assertCount(1, $rows);
        $this->assertSame('09:15', Carbon::parse($rows[0]->requested_in_time)->format('H:i'));
        $this->assertSame('18:30', Carbon::parse($rows[0]->requested_out_time)->format('H:i'));
    }

    public function test_undefined_attendance_status_still_produces_earliest_in_and_last_out(): void
    {
        $device = $this->approvedDevice();

        $this->ingest($device, $this->acsResponse([
            $this->item('2026-11-11T08:05:00+06:00', ['attendanceStatus' => 'undefined', 'serialNo' => 1]),
            $this->item('2026-11-11T17:45:00+06:00', ['attendanceStatus' => 'undefined', 'serialNo' => 2]),
        ]));

        $row = AttendanceRequest::query()->where('employee_id', 1904)->first();

        $this->assertNotNull($row);
        $this->assertSame('08:05', Carbon::parse($row->requested_in_time)->format('H:i'));
        $this->assertSame('17:45', Carbon::parse($row->requested_out_time)->format('H:i'));
    }

    public function test_a_pulled_punch_on_a_zkteco_day_becomes_mixed_and_keeps_the_machine_in(): void
    {
        $device = $this->approvedDevice();

        $existing = AttendanceRequest::query()->create([
            'employee_id' => 1904,
            'request_date' => '2026-11-11',
            'request_type' => 'zkteco_daily_span',
            'device_type' => 'zkteco',
            'device_identifier' => 'VGU6251500098',
            'workflow_stage' => 'Requested',
            'status' => 'pending',
            'requested_in_time' => '2026-11-11 08:00:00',
        ]);

        $this->ingest($device, $this->acsResponse([
            $this->item('2026-11-11T18:30:00+06:00', ['attendanceStatus' => 'checkOut']),
        ]));

        $row = $existing->fresh();

        $this->assertSame('mixed', $row->device_type);
        $this->assertSame('08:00', Carbon::parse($row->requested_in_time)->format('H:i'));
        $this->assertSame('18:30', Carbon::parse($row->requested_out_time)->format('H:i'));
    }

    public function test_a_duplicate_pulled_item_does_not_create_a_second_row_or_attendance_write(): void
    {
        $device = $this->approvedDevice();
        $response = $this->acsResponse([
            $this->item('2026-11-11T09:15:00+06:00', ['attendanceStatus' => 'checkIn']),
        ]);

        $this->ingest($device, $response);
        $this->ingest($device, $response);

        $this->assertSame(1, HikvisionAccessEvent::query()->count(), 'event_hash must dedupe a re-read punch.');
        $this->assertSame(1, AttendanceRequest::query()->where('employee_id', 1904)->count());
    }

    public function test_an_item_without_an_employee_number_is_stored_but_writes_no_attendance(): void
    {
        Log::spy();

        $device = $this->approvedDevice();

        $this->ingest($device, $this->acsResponse([
            $this->item('2026-11-11T09:15:00+06:00', [
                'employeeNoString' => '',
                // Major 5 is an access type, so the only missing piece is the employee.
                'major' => 5,
                'minor' => 75,
            ]),
        ]));

        $this->assertSame(1, HikvisionAccessEvent::query()->count());
        $this->assertSame(0, AttendanceRequest::query()->count());

        Log::shouldHaveReceived('warning')
            ->withArgs(fn (string $channel, array $context): bool => $channel === 'hikvision.event_skipped'
                && ($context['reason'] ?? null) === 'no_employee')
            ->once();
    }

    public function test_more_status_queues_the_next_page_at_the_advanced_position(): void
    {
        $device = $this->approvedDevice();

        $this->ingest($device, $this->acsResponse([
            $this->item('2026-11-11T09:15:00+06:00', ['serialNo' => 1]),
            $this->item('2026-11-11T09:20:00+06:00', ['serialNo' => 2]),
        ], 'MORE', 0));

        $command = HikvisionDeviceCommand::query()
            ->where('device_id', $device->device_id)
            ->where('command_type', 'acs_event')
            ->latest('id')
            ->first();

        $this->assertNotNull($command, 'A MORE response must queue the next page.');

        $decoded = json_decode((string) base64_decode((string) $command->command_data, true), true);
        $this->assertSame(2, $decoded['AcsEventCond']['searchResultPosition']);
    }

    public function test_ok_status_does_not_queue_another_page(): void
    {
        $device = $this->approvedDevice();

        $this->ingest($device, $this->acsResponse([
            $this->item('2026-11-11T09:15:00+06:00'),
        ], 'OK'));

        $this->assertSame(
            0,
            HikvisionDeviceCommand::query()->where('command_type', 'acs_event')->count()
        );
    }

    public function test_pull_command_queues_a_query_for_an_approved_device(): void
    {
        $device = $this->approvedDevice();

        $this->artisan('hikvision:pull-events', ['--days' => 1])
            ->assertExitCode(0);

        $command = HikvisionDeviceCommand::query()
            ->where('device_id', $device->device_id)
            ->where('command_type', 'acs_event')
            ->first();

        $this->assertNotNull($command);
        $this->assertSame('pending', $command->status);
        $this->assertStringContainsString('AcsEvent', (string) $command->url);
    }

    public function test_pull_pretend_queues_nothing(): void
    {
        $this->approvedDevice();

        $this->artisan('hikvision:pull-events', ['--days' => 1, '--pretend' => true])
            ->assertExitCode(0);

        $this->assertSame(0, HikvisionDeviceCommand::query()->count());
    }
}
