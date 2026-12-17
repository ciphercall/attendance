<?php

namespace Tests\Feature;

use App\Models\AttendanceRequest;
use App\Models\ZktecoAccessEvent;
use App\Models\ZktecoRawLog;
use App\Services\AttendanceRequestWorkflowService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

class ZktecoQuerydataAttendanceTest extends TestCase
{
    use RefreshDatabase;

    private const DEVICE_SN = 'TEST-SN-QUERYDATA';

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.timezone' => 'Asia/Dhaka']);
        $this->seed(PermissionSeeder::class);
    }

    public function test_querydata_transaction_with_time_second_only_uses_device_time_not_now(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-07-07 12:00:00', 'Asia/Dhaka'));

        $body = "transaction pin=2001\tverified=15\teventtype=0\tinoutstate=0\tdoorid=1\ttime_second=7200\n";

        $response = $this->call(
            'POST',
            '/iclock/querydata?SN='.self::DEVICE_SN.'&tablename=transaction&count=1',
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'text/plain'],
            $body
        );

        $response->assertOk();
        $response->assertSee('transaction=1');

        $request = AttendanceRequest::query()->where('employee_id', 2001)->first();
        $this->assertNull($request);

        $event = ZktecoAccessEvent::query()->where('pin', 2001)->first();
        $this->assertNotNull($event);
        $this->assertStringStartsWith('1999-07-07 02:00:00', (string) $event->event_time);

        Carbon::setTestNow();
    }

    public function test_querydata_transaction_does_not_create_attendance_without_rtlog(): void
    {
        $body = "transaction pin=3001\tverified=15\teventtype=0\tinoutstate=0\tdoorid=1\ttime_second=7200\n";

        $this->call(
            'POST',
            '/iclock/querydata?SN='.self::DEVICE_SN.'&tablename=transaction&count=1',
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'text/plain'],
            $body
        );

        $this->assertSame(0, AttendanceRequest::query()->where('employee_id', 3001)->count());
        $this->assertSame(1, ZktecoAccessEvent::query()->where('pin', 3001)->count());
    }

    public function test_submit_device_rtlog_skips_lines_without_decodable_time(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-07-07 12:00:00', 'Asia/Dhaka'));

        $body = "transaction pin=4001\tverified=15\teventtype=0\tinoutstate=0\tdoorid=1\n";
        $count = app(AttendanceRequestWorkflowService::class)->submitDeviceRtlog(self::DEVICE_SN, $body);

        $this->assertSame(0, $count);
        $this->assertDatabaseMissing('new_attendance_requests', [
            'employee_id' => 4001,
            'device_type' => 'zkteco',
        ]);

        Carbon::setTestNow();
    }

    public function test_repair_attendance_requests_pretend_reports_drift(): void
    {
        $eventTime = Carbon::parse('2026-06-16 08:30:00', 'Asia/Dhaka');

        ZktecoAccessEvent::query()->create([
            'event_hash' => hash('sha256', 'repair-test'),
            'device_sn' => self::DEVICE_SN,
            'employee_id' => 5001,
            'pin' => 5001,
            'event_time' => $eventTime,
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

        AttendanceRequest::query()->create([
            'employee_id' => 5001,
            'device_type' => 'zkteco',
            'device_identifier' => self::DEVICE_SN,
            'request_type' => 'zkteco_daily_span',
            'workflow_stage' => 'Requested',
            'request_date' => '2026-06-17',
            'requested_in_time' => '2026-06-17 08:30:00',
            'requested_out_time' => '2026-06-17 08:30:00',
            'status' => 'pending',
            'created_at' => '2026-06-17 12:00:00',
            'updated_at' => '2026-06-17 12:00:00',
        ]);

        $exit = Artisan::call('zkteco:repair-attendance-requests', [
            '--pretend' => true,
            '--skip-enrich' => true,
            '--skip-master-sync' => true,
        ]);
        $output = Artisan::output();
        $this->assertSame(0, $exit);
        $this->assertStringContainsString('pin=5001', $output);
        $this->assertStringContainsString('2026-06-17 -> date=2026-06-16', $output);
    }

    public function test_repair_prefers_device_day_over_ingest_day_clock_pollution(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-08-03 18:00:00', 'Asia/Dhaka'));

        foreach ([
            ['hash' => 'repair-device-in', 'time' => '2026-08-01 08:30:40', 'status' => 0, 'label' => 'Check-In', 'source' => 'rtlog'],
            ['hash' => 'repair-device-out', 'time' => '2026-08-01 12:19:53', 'status' => 1, 'label' => 'Check-Out', 'source' => 'rtlog'],
            // Ingest-day noise: wrong calendar day, clocks do not match the request times.
            ['hash' => 'repair-ingest-noise-a', 'time' => '2026-08-03 18:01:00', 'status' => 0, 'label' => 'Check-In', 'source' => 'querydata'],
            ['hash' => 'repair-ingest-noise-b', 'time' => '2026-08-03 18:02:00', 'status' => 0, 'label' => 'Check-In', 'source' => 'querydata'],
        ] as $row) {
            ZktecoAccessEvent::query()->create([
                'event_hash' => hash('sha256', $row['hash']),
                'device_sn' => self::DEVICE_SN,
                'employee_id' => 5002,
                'pin' => 5002,
                'event_time' => Carbon::parse($row['time'], 'Asia/Dhaka'),
                'event_code' => 0,
                'event_label' => 'Normal Punch Open',
                'event_category' => 'access',
                'door_number' => 1,
                'in_out_status' => $row['status'],
                'in_out_label' => $row['label'],
                'verify_type' => 15,
                'verify_label' => 'Face',
                'source' => $row['source'],
                'payload' => '{}',
            ]);
        }

        AttendanceRequest::query()->create([
            'employee_id' => 5002,
            'device_type' => 'zkteco',
            'device_identifier' => self::DEVICE_SN,
            'request_type' => 'zkteco_daily_span',
            'workflow_stage' => 'Requested',
            'request_date' => '2026-08-03',
            'requested_in_time' => '2026-08-03 08:30:40',
            'requested_out_time' => '2026-08-03 12:19:53',
            'status' => 'pending',
            'created_at' => '2026-08-03 18:00:00',
            'updated_at' => '2026-08-03 18:00:00',
        ]);

        $exit = Artisan::call('zkteco:repair-attendance-requests', [
            '--force' => true,
            '--skip-enrich' => true,
            '--skip-master-sync' => true,
        ]);
        $output = Artisan::output();
        $this->assertSame(0, $exit);
        $this->assertStringContainsString('pin=5002', $output);
        $this->assertStringContainsString('2026-08-03 -> date=2026-08-01', $output);

        $request = AttendanceRequest::query()->where('employee_id', 5002)->first();
        $this->assertNotNull($request);
        $this->assertSame('2026-08-01', Carbon::parse($request->request_date)->toDateString());
        $this->assertSame('2026-08-01 08:30:40', $request->requested_in_time?->format('Y-m-d H:i:s'));
        $this->assertSame('2026-08-01 12:19:53', $request->requested_out_time?->format('Y-m-d H:i:s'));

        Carbon::setTestNow();
    }

    public function test_repair_days_option_skips_old_requests(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-08-03 12:00:00', 'Asia/Dhaka'));

        $oldEvent = Carbon::parse('2026-01-10 09:00:00', 'Asia/Dhaka');
        ZktecoAccessEvent::query()->create([
            'event_hash' => hash('sha256', 'repair-days-old'),
            'device_sn' => self::DEVICE_SN,
            'employee_id' => 5003,
            'pin' => 5003,
            'event_time' => $oldEvent,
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

        $request = AttendanceRequest::query()->create([
            'employee_id' => 5003,
            'device_type' => 'zkteco',
            'device_identifier' => self::DEVICE_SN,
            'request_type' => 'zkteco_daily_span',
            'workflow_stage' => 'Requested',
            'request_date' => '2026-01-11',
            'requested_in_time' => '2026-01-11 09:00:00',
            'requested_out_time' => '2026-01-11 09:00:00',
            'status' => 'pending',
        ]);
        $request->forceFill([
            'created_at' => '2026-01-11 12:00:00',
            'updated_at' => '2026-01-11 12:00:00',
        ])->save(['timestamps' => false]);

        $exit = Artisan::call('zkteco:repair-attendance-requests', [
            '--pretend' => true,
            '--days' => '14',
            '--skip-enrich' => true,
            '--skip-master-sync' => true,
        ]);
        $output = Artisan::output();
        $this->assertSame(0, $exit);
        $this->assertStringContainsString('scanned=0', $output);

        $exit = Artisan::call('zkteco:repair-attendance-requests', [
            '--pretend' => true,
            '--from' => '2026-01-01',
            '--skip-enrich' => true,
            '--skip-master-sync' => true,
        ]);
        $output = Artisan::output();
        $this->assertSame(0, $exit);
        $this->assertStringContainsString('pin=5003', $output);

        Carbon::setTestNow();
    }

    public function test_repair_future_request_date_with_today_events_corrects_to_today(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-08-03 18:00:00', 'Asia/Dhaka'));

        ZktecoAccessEvent::query()->create([
            'event_hash' => hash('sha256', 'repair-future-today'),
            'device_sn' => self::DEVICE_SN,
            'employee_id' => 5004,
            'pin' => 5004,
            'event_time' => Carbon::parse('2026-08-03 08:30:00', 'Asia/Dhaka'),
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

        AttendanceRequest::query()->create([
            'employee_id' => 5004,
            'device_type' => 'zkteco',
            'device_identifier' => self::DEVICE_SN,
            'request_type' => 'zkteco_daily_span',
            'workflow_stage' => 'Requested',
            'request_date' => '2026-08-04',
            'requested_in_time' => '2026-08-04 08:30:00',
            'requested_out_time' => '2026-08-04 08:30:00',
            'status' => 'pending',
            'created_at' => '2026-08-03 18:00:00',
            'updated_at' => '2026-08-03 18:00:00',
        ]);

        $exit = Artisan::call('zkteco:repair-attendance-requests', [
            '--force' => true,
            '--skip-enrich' => true,
            '--skip-master-sync' => true,
        ]);
        $output = Artisan::output();
        $this->assertSame(0, $exit);
        $this->assertStringContainsString('pin=5004', $output);
        $this->assertStringContainsString('2026-08-04 -> date=2026-08-03', $output);

        $request = AttendanceRequest::query()->where('employee_id', 5004)->first();
        $this->assertNotNull($request);
        $this->assertSame('2026-08-03', Carbon::parse($request->request_date)->toDateString());
        $this->assertSame('2026-08-03 08:30:00', $request->requested_in_time?->format('Y-m-d H:i:s'));

        Carbon::setTestNow();
    }

    public function test_repair_clamp_future_shifts_both_wrong_cluster(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-08-03 18:00:00', 'Asia/Dhaka'));

        $event = ZktecoAccessEvent::query()->create([
            'event_hash' => hash('sha256', 'repair-clamp-future'),
            'device_sn' => self::DEVICE_SN,
            'employee_id' => 5005,
            'pin' => 5005,
            'event_time' => Carbon::parse('2026-08-04 09:15:00', 'Asia/Dhaka'),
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

        AttendanceRequest::query()->create([
            'employee_id' => 5005,
            'device_type' => 'zkteco',
            'device_identifier' => self::DEVICE_SN,
            'request_type' => 'zkteco_daily_span',
            'workflow_stage' => 'Requested',
            'request_date' => '2026-08-04',
            'requested_in_time' => '2026-08-04 09:15:00',
            'requested_out_time' => '2026-08-04 09:15:00',
            'status' => 'pending',
            'created_at' => '2026-08-03 18:00:00',
            'updated_at' => '2026-08-03 18:00:00',
        ]);

        $exit = Artisan::call('zkteco:repair-attendance-requests', [
            '--force' => true,
            '--skip-enrich' => true,
            '--skip-master-sync' => true,
        ]);
        $output = Artisan::output();
        $this->assertSame(0, $exit);
        $this->assertStringContainsString('scanned=1', $output);

        $unchanged = AttendanceRequest::query()->where('employee_id', 5005)->first();
        $this->assertSame('2026-08-04', Carbon::parse($unchanged->request_date)->toDateString());
        // Invented out==in may be cleared by sanitize; civil day stays until --clamp-future.
        $this->assertSame('2026-08-04 09:15:00', $unchanged->requested_in_time?->format('Y-m-d H:i:s'));

        $exit = Artisan::call('zkteco:repair-attendance-requests', [
            '--force' => true,
            '--clamp-future' => true,
            '--skip-enrich' => true,
            '--skip-master-sync' => true,
        ]);
        $output = Artisan::output();
        $this->assertSame(0, $exit);
        $this->assertStringContainsString('[clamp-future]', $output);
        $this->assertStringContainsString('2026-08-04 -> date=2026-08-03', $output);

        $request = AttendanceRequest::query()->where('employee_id', 5005)->first();
        $this->assertNotNull($request);
        $this->assertSame('2026-08-03', Carbon::parse($request->request_date)->toDateString());
        $this->assertSame('2026-08-03 09:15:00', $request->requested_in_time?->format('Y-m-d H:i:s'));

        $event->refresh();
        $this->assertSame('2026-08-03 09:15:00', Carbon::parse($event->event_time)->format('Y-m-d H:i:s'));

        Carbon::setTestNow();
    }

    public function test_repair_clamp_receive_time_shifts_dump_pattern(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-08-04 18:00:00', 'Asia/Dhaka'));

        $event = ZktecoAccessEvent::query()->create([
            'event_hash' => hash('sha256', 'repair-clamp-receive-time'),
            'device_sn' => self::DEVICE_SN,
            'employee_id' => 5006,
            'pin' => 5006,
            'event_time' => Carbon::parse('2026-08-04 09:15:00', 'Asia/Dhaka'),
            'event_code' => 0,
            'event_label' => 'Normal Punch Open',
            'event_category' => 'access',
            'door_number' => 1,
            'in_out_status' => 0,
            'in_out_label' => 'Check-In',
            'verify_type' => 15,
            'verify_label' => 'Face',
            'source' => 'querydata',
            'payload' => '{}',
            'recorded_at' => Carbon::parse('2026-08-02 14:00:00', 'Asia/Dhaka'),
        ]);

        AttendanceRequest::query()->create([
            'employee_id' => 5006,
            'device_type' => 'zkteco',
            'device_identifier' => self::DEVICE_SN,
            'request_type' => 'zkteco_daily_span',
            'workflow_stage' => 'Requested',
            'request_date' => '2026-08-04',
            'requested_in_time' => '2026-08-04 09:15:00',
            'requested_out_time' => '2026-08-04 09:15:00',
            'status' => 'pending',
            'created_at' => '2026-08-02 14:00:00',
            'updated_at' => '2026-08-02 14:00:00',
        ]);

        $exit = Artisan::call('zkteco:repair-attendance-requests', [
            '--force' => true,
            '--skip-enrich' => true,
            '--skip-master-sync' => true,
        ]);
        $output = Artisan::output();
        $this->assertSame(0, $exit);
        $this->assertStringContainsString('[clamp-receive-time]', $output);
        $this->assertStringContainsString('2026-08-04 -> date=2026-08-02', $output);

        $request = AttendanceRequest::query()->where('employee_id', 5006)->first();
        $this->assertNotNull($request);
        $this->assertSame('2026-08-02', Carbon::parse($request->request_date)->toDateString());
        $this->assertSame('2026-08-02 09:15:00', $request->requested_in_time?->format('Y-m-d H:i:s'));

        $event->refresh();
        $this->assertSame('2026-08-02 09:15:00', Carbon::parse($event->event_time)->format('Y-m-d H:i:s'));

        Carbon::setTestNow();
    }

    public function test_repair_clamp_receive_time_merges_onto_occupied_destination_day(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-08-04 18:00:00', 'Asia/Dhaka'));

        $event = ZktecoAccessEvent::query()->create([
            'event_hash' => hash('sha256', 'repair-clamp-merge-occupied'),
            'device_sn' => self::DEVICE_SN,
            'employee_id' => 5010,
            'pin' => 5010,
            'event_time' => Carbon::parse('2026-08-04 09:15:00', 'Asia/Dhaka'),
            'event_code' => 0,
            'event_label' => 'Normal Punch Open',
            'event_category' => 'access',
            'door_number' => 1,
            'in_out_status' => 0,
            'in_out_label' => 'Check-In',
            'verify_type' => 15,
            'verify_label' => 'Face',
            'source' => 'querydata',
            'payload' => '{}',
            'recorded_at' => Carbon::parse('2026-08-02 14:00:00', 'Asia/Dhaka'),
        ]);

        $keeper = AttendanceRequest::query()->create([
            'employee_id' => 5010,
            'device_type' => 'android',
            'device_identifier' => 'android-5010',
            'request_type' => 'android_daily_span',
            'workflow_stage' => 'Requested',
            'request_date' => '2026-08-02',
            'requested_in_time' => '2026-08-02 08:00:00',
            'requested_out_time' => '2026-08-02 17:00:00',
            'status' => 'pending',
            'created_at' => '2026-08-02 08:05:00',
            'updated_at' => '2026-08-02 17:05:00',
        ]);

        AttendanceRequest::query()->create([
            'employee_id' => 5010,
            'device_type' => 'zkteco',
            'device_identifier' => self::DEVICE_SN,
            'request_type' => 'zkteco_daily_span',
            'workflow_stage' => 'Requested',
            'request_date' => '2026-08-04',
            'requested_in_time' => '2026-08-04 09:15:00',
            'requested_out_time' => '2026-08-04 09:15:00',
            'status' => 'pending',
            'created_at' => '2026-08-02 14:00:00',
            'updated_at' => '2026-08-02 14:00:00',
        ]);

        $exit = Artisan::call('zkteco:repair-attendance-requests', [
            '--force' => true,
            '--skip-enrich' => true,
            '--skip-master-sync' => true,
        ]);
        $output = Artisan::output();
        $this->assertSame(0, $exit);
        $this->assertStringContainsString('[clamp-receive-time]', $output);
        $this->assertStringContainsString('Merged request #', $output);

        $this->assertSame(1, AttendanceRequest::query()->where('employee_id', 5010)->count());
        $request = AttendanceRequest::query()->where('employee_id', 5010)->first();
        $this->assertNotNull($request);
        $this->assertSame($keeper->id, $request->id);
        $this->assertSame('2026-08-02', Carbon::parse($request->request_date)->toDateString());
        $this->assertSame('2026-08-02 08:00:00', $request->requested_in_time?->format('Y-m-d H:i:s'));
        $this->assertSame('2026-08-02 17:00:00', $request->requested_out_time?->format('Y-m-d H:i:s'));
        $this->assertSame('mixed', $request->device_type);

        $event->refresh();
        $this->assertSame('2026-08-02 09:15:00', Carbon::parse($event->event_time)->format('Y-m-d H:i:s'));

        Carbon::setTestNow();
    }

    public function test_repair_occupied_merge_keeps_destination_out_not_dump_clock(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-08-04 18:00:00', 'Asia/Dhaka'));

        ZktecoAccessEvent::query()->create([
            'event_hash' => hash('sha256', 'repair-clamp-merge-keep-out'),
            'device_sn' => self::DEVICE_SN,
            'employee_id' => 5011,
            'pin' => 5011,
            'event_time' => Carbon::parse('2026-08-04 18:30:00', 'Asia/Dhaka'),
            'event_code' => 0,
            'event_label' => 'Normal Punch Open',
            'event_category' => 'access',
            'door_number' => 1,
            'in_out_status' => 0,
            'in_out_label' => 'Check-In',
            'verify_type' => 15,
            'verify_label' => 'Face',
            'source' => 'querydata',
            'payload' => '{}',
            'recorded_at' => Carbon::parse('2026-08-02 14:00:00', 'Asia/Dhaka'),
        ]);

        $keeper = AttendanceRequest::query()->create([
            'employee_id' => 5011,
            'device_type' => 'android',
            'device_identifier' => 'android-5011',
            'request_type' => 'android_daily_span',
            'workflow_stage' => 'Requested',
            'request_date' => '2026-08-02',
            'requested_in_time' => '2026-08-02 08:00:00',
            'requested_out_time' => '2026-08-02 12:00:00',
            'status' => 'pending',
            'created_at' => '2026-08-02 08:05:00',
            'updated_at' => '2026-08-02 12:05:00',
        ]);

        AttendanceRequest::query()->create([
            'employee_id' => 5011,
            'device_type' => 'zkteco',
            'device_identifier' => self::DEVICE_SN,
            'request_type' => 'zkteco_daily_span',
            'workflow_stage' => 'Requested',
            'request_date' => '2026-08-04',
            'requested_in_time' => '2026-08-04 18:30:00',
            'requested_out_time' => '2026-08-04 18:30:00',
            'status' => 'pending',
            'created_at' => '2026-08-02 14:00:00',
            'updated_at' => '2026-08-02 14:00:00',
        ]);

        $exit = Artisan::call('zkteco:repair-attendance-requests', [
            '--force' => true,
            '--skip-enrich' => true,
            '--skip-master-sync' => true,
        ]);
        $this->assertSame(0, $exit);
        $this->assertStringContainsString('Merged request #', Artisan::output());

        $this->assertSame(1, AttendanceRequest::query()->where('employee_id', 5011)->count());
        $request = AttendanceRequest::query()->where('employee_id', 5011)->first();
        $this->assertNotNull($request);
        $this->assertSame($keeper->id, $request->id);
        $this->assertSame('2026-08-02 08:00:00', $request->requested_in_time?->format('Y-m-d H:i:s'));
        $this->assertSame('2026-08-02 12:00:00', $request->requested_out_time?->format('Y-m-d H:i:s'));

        Carbon::setTestNow();
    }

    public function test_repair_clamp_receive_time_ignores_decoy_events_on_other_days(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-08-04 18:00:00', 'Asia/Dhaka'));

        ZktecoAccessEvent::query()->create([
            'event_hash' => hash('sha256', 'repair-clamp-receive-decoy-aug2'),
            'device_sn' => self::DEVICE_SN,
            'employee_id' => 5007,
            'pin' => 5007,
            'event_time' => Carbon::parse('2026-08-02 08:00:00', 'Asia/Dhaka'),
            'event_code' => 0,
            'event_label' => 'Normal Punch Open',
            'event_category' => 'access',
            'door_number' => 1,
            'in_out_status' => 0,
            'in_out_label' => 'Check-In',
            'verify_type' => 15,
            'verify_label' => 'Face',
            'source' => 'querydata',
            'payload' => '{}',
            'recorded_at' => Carbon::parse('2026-08-02 08:00:00', 'Asia/Dhaka'),
        ]);

        ZktecoAccessEvent::query()->create([
            'event_hash' => hash('sha256', 'repair-clamp-receive-decoy-aug3'),
            'device_sn' => self::DEVICE_SN,
            'employee_id' => 5007,
            'pin' => 5007,
            'event_time' => Carbon::parse('2026-08-03 12:00:00', 'Asia/Dhaka'),
            'event_code' => 0,
            'event_label' => 'Normal Punch Open',
            'event_category' => 'access',
            'door_number' => 1,
            'in_out_status' => 1,
            'in_out_label' => 'Check-Out',
            'verify_type' => 15,
            'verify_label' => 'Face',
            'source' => 'querydata',
            'payload' => '{}',
            'recorded_at' => Carbon::parse('2026-08-03 12:00:00', 'Asia/Dhaka'),
        ]);

        $badEvent = ZktecoAccessEvent::query()->create([
            'event_hash' => hash('sha256', 'repair-clamp-receive-decoy-aug4'),
            'device_sn' => self::DEVICE_SN,
            'employee_id' => 5007,
            'pin' => 5007,
            'event_time' => Carbon::parse('2026-08-04 09:15:00', 'Asia/Dhaka'),
            'event_code' => 0,
            'event_label' => 'Normal Punch Open',
            'event_category' => 'access',
            'door_number' => 1,
            'in_out_status' => 0,
            'in_out_label' => 'Check-In',
            'verify_type' => 15,
            'verify_label' => 'Face',
            'source' => 'querydata',
            'payload' => '{}',
            'recorded_at' => Carbon::parse('2026-08-03 14:00:00', 'Asia/Dhaka'),
        ]);

        AttendanceRequest::query()->create([
            'employee_id' => 5007,
            'device_type' => 'zkteco',
            'device_identifier' => self::DEVICE_SN,
            'request_type' => 'zkteco_daily_span',
            'workflow_stage' => 'Requested',
            'request_date' => '2026-08-04',
            'requested_in_time' => '2026-08-04 09:15:00',
            'requested_out_time' => '2026-08-04 09:15:00',
            'status' => 'pending',
            'created_at' => '2026-08-03 14:00:00',
            'updated_at' => '2026-08-03 14:00:00',
        ]);

        $exit = Artisan::call('zkteco:repair-attendance-requests', [
            '--force' => true,
            '--skip-enrich' => true,
            '--skip-master-sync' => true,
        ]);
        $output = Artisan::output();
        $this->assertSame(0, $exit);
        $this->assertStringContainsString('[clamp-receive-time]', $output);
        $this->assertStringContainsString('2026-08-04 -> date=2026-08-03', $output);

        $request = AttendanceRequest::query()->where('employee_id', 5007)->first();
        $this->assertNotNull($request);
        $this->assertSame('2026-08-03', Carbon::parse($request->request_date)->toDateString());

        $badEvent->refresh();
        $this->assertSame('2026-08-03 09:15:00', Carbon::parse($badEvent->event_time)->format('Y-m-d H:i:s'));

        Carbon::setTestNow();
    }

    public function test_repair_single_event_day_clears_invented_out_equals_in(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-08-09 14:00:00', 'Asia/Dhaka'));

        ZktecoAccessEvent::query()->create([
            'event_hash' => hash('sha256', 'repair-single-out-null'),
            'device_sn' => self::DEVICE_SN,
            'employee_id' => 5008,
            'pin' => 5008,
            'event_time' => Carbon::parse('2026-08-09 09:01:00', 'Asia/Dhaka'),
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

        AttendanceRequest::query()->create([
            'employee_id' => 5008,
            'device_type' => 'zkteco',
            'device_identifier' => self::DEVICE_SN,
            'request_type' => 'zkteco_daily_span',
            'workflow_stage' => 'Requested',
            'request_date' => '2026-08-09',
            'requested_in_time' => '2026-08-09 09:01:00',
            'requested_out_time' => '2026-08-09 09:01:00',
            'status' => 'pending',
        ]);

        $exit = Artisan::call('zkteco:repair-attendance-requests', [
            '--force' => true,
            '--days' => '14',
            '--skip-enrich' => true,
            '--skip-master-sync' => true,
        ]);
        $this->assertSame(0, $exit);

        $request = AttendanceRequest::query()->where('employee_id', 5008)->first();
        $this->assertNotNull($request);
        $this->assertSame('2026-08-09 09:01:00', $request->requested_in_time?->format('Y-m-d H:i:s'));
        $this->assertNull($request->requested_out_time);

        Carbon::setTestNow();
    }

    public function test_repair_sanitizes_future_outs_keeps_short_gap_last_punch(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-08-09 14:00:00', 'Asia/Dhaka'));
        config(['zkteco.attendance_out_min_gap_minutes' => 0]);

        AttendanceRequest::query()->create([
            'employee_id' => 5009,
            'device_type' => 'zkteco',
            'device_identifier' => self::DEVICE_SN,
            'request_type' => 'zkteco_daily_span',
            'workflow_stage' => 'Requested',
            'request_date' => '2026-08-09',
            'requested_in_time' => '2026-08-09 09:01:00',
            'requested_out_time' => '2026-08-09 14:55:00',
            'status' => 'pending',
        ]);

        AttendanceRequest::query()->create([
            'employee_id' => 5010,
            'device_type' => 'zkteco',
            'device_identifier' => self::DEVICE_SN,
            'request_type' => 'zkteco_daily_span',
            'workflow_stage' => 'Requested',
            'request_date' => '2026-08-09',
            'requested_in_time' => '2026-08-09 08:43:00',
            'requested_out_time' => '2026-08-09 08:56:00',
            'status' => 'pending',
        ]);

        $exit = Artisan::call('zkteco:repair-attendance-requests', [
            '--force' => true,
            '--days' => '14',
            '--skip-enrich' => true,
            '--skip-master-sync' => true,
        ]);
        $this->assertSame(0, $exit);

        $future = AttendanceRequest::query()->where('employee_id', 5009)->first();
        $this->assertNotNull($future);
        $this->assertNull($future->requested_out_time);

        $shortGap = AttendanceRequest::query()->where('employee_id', 5010)->first();
        $this->assertNotNull($shortGap);
        $this->assertSame('2026-08-09 08:56:00', $shortGap->requested_out_time?->format('Y-m-d H:i:s'));

        Carbon::setTestNow();
    }

    public function test_repair_discards_entry_only_querydata_day(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-08-09 14:00:00', 'Asia/Dhaka'));

        foreach ([
            ['hash' => 'repair-entry-only-in', 'time' => '2026-07-30 08:59:43'],
            ['hash' => 'repair-entry-only-out', 'time' => '2026-07-30 19:01:10'],
        ] as $row) {
            ZktecoAccessEvent::query()->create([
                'event_hash' => hash('sha256', $row['hash']),
                'device_sn' => self::DEVICE_SN,
                'employee_id' => 5011,
                'pin' => 5011,
                'event_time' => Carbon::parse($row['time'], 'Asia/Dhaka'),
                'event_code' => 0,
                'event_label' => 'Normal Punch Open',
                'event_category' => 'access',
                'door_number' => 1,
                'in_out_status' => 0,
                'in_out_label' => 'Check-In',
                'verify_type' => 15,
                'verify_label' => 'Face',
                'source' => 'querydata',
                'payload' => '{}',
            ]);
        }

        AttendanceRequest::query()->create([
            'employee_id' => 5011,
            'device_type' => 'zkteco',
            'device_identifier' => self::DEVICE_SN,
            'request_type' => 'zkteco_daily_span',
            'workflow_stage' => 'Requested',
            'request_date' => '2026-07-30',
            'requested_in_time' => '2026-07-30 08:59:43',
            'requested_out_time' => null,
            'status' => 'pending',
        ]);

        $exit = Artisan::call('zkteco:repair-attendance-requests', [
            '--force' => true,
            '--days' => '14',
            '--skip-enrich' => true,
            '--skip-master-sync' => true,
        ]);
        $this->assertSame(0, $exit);

        $this->assertSame(0, AttendanceRequest::query()->where('employee_id', 5011)->count());
        $this->assertStringContainsString('[discard-dump-replay]', Artisan::output());

        Carbon::setTestNow();
    }

    public function test_repair_promotes_bogus_midnight_in_to_morning_punch(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-08-10 11:15:00', 'Asia/Dhaka'));

        AttendanceRequest::query()->create([
            'employee_id' => 1904,
            'device_type' => 'zkteco',
            'device_identifier' => self::DEVICE_SN,
            'request_type' => 'zkteco_daily_span',
            'workflow_stage' => 'Requested',
            'request_date' => '2026-08-10',
            'requested_in_time' => '2026-08-10 00:13:00',
            'requested_out_time' => '2026-08-10 10:59:00',
            'status' => 'pending',
        ]);

        $exit = Artisan::call('zkteco:repair-attendance-requests', [
            '--force' => true,
            '--days' => '3',
            '--skip-enrich' => true,
            '--skip-master-sync' => true,
        ]);
        $this->assertSame(0, $exit);
        $this->assertStringContainsString('[sanitize-midnight-in]', Artisan::output());

        $request = AttendanceRequest::query()->where('employee_id', 1904)->first();
        $this->assertNotNull($request);
        $this->assertSame('2026-08-10 10:59:00', $request->requested_in_time?->format('Y-m-d H:i:s'));
        $this->assertNull($request->requested_out_time);

        Carbon::setTestNow();
    }

    public function test_live_merge_ignores_future_machine_out_vs_now(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-08-11 10:40:00', 'Asia/Dhaka'));
        config(['zkteco.attendance_out_min_gap_minutes' => 0]);
        config(['zkteco.clamp_future_event_seconds' => 120]);

        $workflow = app(AttendanceRequestWorkflowService::class);

        $inEvent = ZktecoAccessEvent::query()->create([
            'event_hash' => hash('sha256', 'live-future-out-in'),
            'device_sn' => self::DEVICE_SN,
            'employee_id' => 1904,
            'pin' => 1904,
            'event_time' => Carbon::parse('2026-08-11 10:28:03', 'Asia/Dhaka'),
            'recorded_at' => Carbon::parse('2026-08-11 10:28:14', 'Asia/Dhaka'),
            'event_code' => 3,
            'event_label' => 'Multi-Card Open',
            'event_category' => 'access',
            'door_number' => 1,
            'in_out_status' => 0,
            'in_out_label' => 'entry',
            'verify_type' => 15,
            'verify_label' => 'Face',
            'source' => 'rtlog',
            'payload' => '{}',
        ]);
        $workflow->recordFromAccessEvent($inEvent);

        $futureOut = ZktecoAccessEvent::query()->create([
            'event_hash' => hash('sha256', 'live-future-out-stamp'),
            'device_sn' => self::DEVICE_SN,
            'employee_id' => 1904,
            'pin' => 1904,
            'event_time' => Carbon::parse('2026-08-11 13:42:51', 'Asia/Dhaka'),
            'recorded_at' => Carbon::parse('2026-08-11 10:55:09', 'Asia/Dhaka'),
            'event_code' => 3,
            'event_label' => 'Multi-Card Open',
            'event_category' => 'access',
            'door_number' => 1,
            'in_out_status' => 0,
            'in_out_label' => 'entry',
            'verify_type' => 15,
            'verify_label' => 'Face',
            'source' => 'querydata',
            'payload' => '{}',
        ]);
        $workflow->recordFromAccessEvent($futureOut);

        $request = AttendanceRequest::query()->where('employee_id', 1904)->first();
        $this->assertNotNull($request);
        $this->assertSame('2026-08-11 10:28:03', $request->requested_in_time?->format('Y-m-d H:i:s'));
        $this->assertNull($request->requested_out_time);

        Carbon::setTestNow();
    }

    public function test_repair_ignores_post_receive_dump_out_even_after_wall_clock_passes(): void
    {
        // Wall clock is past 13:42 so sanitize-vs-now alone would keep a fake out;
        // rebuild must still drop stamps that arrived hours before their event_time.
        Carbon::setTestNow(Carbon::parse('2026-08-11 15:00:00', 'Asia/Dhaka'));
        config(['zkteco.attendance_out_min_gap_minutes' => 0]);
        config(['zkteco.clamp_future_event_seconds' => 120]);

        ZktecoAccessEvent::query()->create([
            'event_hash' => hash('sha256', 'repair-dump-in'),
            'device_sn' => self::DEVICE_SN,
            'employee_id' => 1905,
            'pin' => 1905,
            'event_time' => Carbon::parse('2026-08-11 10:28:03', 'Asia/Dhaka'),
            'recorded_at' => Carbon::parse('2026-08-11 10:28:14', 'Asia/Dhaka'),
            'event_code' => 3,
            'event_label' => 'Multi-Card Open',
            'event_category' => 'access',
            'door_number' => 1,
            'in_out_status' => 0,
            'in_out_label' => 'entry',
            'verify_type' => 15,
            'verify_label' => 'Face',
            'source' => 'rtlog',
            'payload' => '{}',
        ]);

        ZktecoAccessEvent::query()->create([
            'event_hash' => hash('sha256', 'repair-dump-future-out'),
            'device_sn' => self::DEVICE_SN,
            'employee_id' => 1905,
            'pin' => 1905,
            'event_time' => Carbon::parse('2026-08-11 13:42:51', 'Asia/Dhaka'),
            'recorded_at' => Carbon::parse('2026-08-11 10:55:09', 'Asia/Dhaka'),
            'event_code' => 3,
            'event_label' => 'Multi-Card Open',
            'event_category' => 'access',
            'door_number' => 1,
            'in_out_status' => 0,
            'in_out_label' => 'entry',
            'verify_type' => 15,
            'verify_label' => 'Face',
            'source' => 'querydata',
            'payload' => '{}',
        ]);

        AttendanceRequest::query()->create([
            'employee_id' => 1905,
            'device_type' => 'zkteco',
            'device_identifier' => self::DEVICE_SN,
            'request_type' => 'zkteco_daily_span',
            'workflow_stage' => 'Requested',
            'request_date' => '2026-08-11',
            'requested_in_time' => '2026-08-11 10:28:03',
            'requested_out_time' => '2026-08-11 13:42:51',
            'status' => 'pending',
        ]);

        $exit = Artisan::call('zkteco:repair-attendance-requests', [
            '--force' => true,
            '--from' => '2026-08-11',
            '--to' => '2026-08-11',
            '--skip-enrich' => true,
            '--skip-master-sync' => true,
        ]);
        $this->assertSame(0, $exit);

        $request = AttendanceRequest::query()->where('employee_id', 1905)->first();
        $this->assertNotNull($request);
        $this->assertSame('2026-08-11 10:28:03', $request->requested_in_time?->format('Y-m-d H:i:s'));
        $this->assertNull($request->requested_out_time);

        Carbon::setTestNow();
    }

    public function test_repair_does_not_use_dump_clone_as_out_when_rtlog_exists(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-08-20 18:00:00', 'Asia/Dhaka'));
        config(['zkteco.attendance_out_min_gap_minutes' => 0]);

        ZktecoAccessEvent::query()->create([
            'event_hash' => hash('sha256', 'repair-mixed-rtlog-in'),
            'device_sn' => self::DEVICE_SN,
            'employee_id' => 6020,
            'pin' => 6020,
            'event_time' => Carbon::parse('2026-08-20 10:22:00', 'Asia/Dhaka'),
            'recorded_at' => Carbon::parse('2026-08-20 10:22:00', 'Asia/Dhaka'),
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

        ZktecoAccessEvent::query()->create([
            'event_hash' => hash('sha256', 'repair-mixed-querydata-clone'),
            'device_sn' => self::DEVICE_SN,
            'employee_id' => 6020,
            'pin' => 6020,
            'event_time' => Carbon::parse('2026-08-20 10:32:00', 'Asia/Dhaka'),
            'recorded_at' => Carbon::parse('2026-08-20 10:32:00', 'Asia/Dhaka'),
            'event_code' => 0,
            'event_label' => 'Normal Punch Open',
            'event_category' => 'access',
            'door_number' => 1,
            'in_out_status' => 2,
            'in_out_label' => 'n/a',
            'verify_type' => 15,
            'verify_label' => 'Face',
            'source' => 'querydata',
            'payload' => '{}',
        ]);

        AttendanceRequest::query()->create([
            'employee_id' => 6020,
            'device_type' => 'zkteco',
            'device_identifier' => self::DEVICE_SN,
            'request_type' => 'zkteco_daily_span',
            'workflow_stage' => 'Requested',
            'request_date' => '2026-08-20',
            'requested_in_time' => '2026-08-20 10:22:00',
            'requested_out_time' => '2026-08-20 10:32:00',
            'status' => 'pending',
        ]);

        $exit = Artisan::call('zkteco:repair-attendance-requests', [
            '--force' => true,
            '--days' => '14',
            '--skip-enrich' => true,
            '--skip-master-sync' => true,
        ]);
        $this->assertSame(0, $exit);

        $request = AttendanceRequest::query()->where('employee_id', 6020)->first();
        $this->assertNotNull($request);
        $this->assertSame('2026-08-20 10:22:00', $request->requested_in_time?->format('Y-m-d H:i:s'));
        $this->assertNull($request->requested_out_time);

        Carbon::setTestNow();
    }

    public function test_repair_last_punch_wins_across_two_rtlogs(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-08-20 18:00:00', 'Asia/Dhaka'));
        config(['zkteco.attendance_out_min_gap_minutes' => 0]);

        foreach ([
            ['hash' => 'repair-two-rtlog-in', 'time' => '2026-08-20 10:22:00'],
            ['hash' => 'repair-two-rtlog-out', 'time' => '2026-08-20 17:00:00'],
        ] as $row) {
            ZktecoAccessEvent::query()->create([
                'event_hash' => hash('sha256', $row['hash']),
                'device_sn' => self::DEVICE_SN,
                'employee_id' => 6021,
                'pin' => 6021,
                'event_time' => Carbon::parse($row['time'], 'Asia/Dhaka'),
                'recorded_at' => Carbon::parse($row['time'], 'Asia/Dhaka'),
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
        }

        AttendanceRequest::query()->create([
            'employee_id' => 6021,
            'device_type' => 'zkteco',
            'device_identifier' => self::DEVICE_SN,
            'request_type' => 'zkteco_daily_span',
            'workflow_stage' => 'Requested',
            'request_date' => '2026-08-20',
            'requested_in_time' => '2026-08-20 10:22:00',
            'requested_out_time' => null,
            'status' => 'pending',
        ]);

        $exit = Artisan::call('zkteco:repair-attendance-requests', [
            '--force' => true,
            '--days' => '14',
            '--skip-enrich' => true,
            '--skip-master-sync' => true,
        ]);
        $this->assertSame(0, $exit);

        $request = AttendanceRequest::query()->where('employee_id', 6021)->first();
        $this->assertNotNull($request);
        $this->assertSame('2026-08-20 10:22:00', $request->requested_in_time?->format('Y-m-d H:i:s'));
        $this->assertSame('2026-08-20 17:00:00', $request->requested_out_time?->format('Y-m-d H:i:s'));

        Carbon::setTestNow();
    }

    public function test_repair_querydata_only_day_is_discarded(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-08-20 20:00:00', 'Asia/Dhaka'));
        config(['zkteco.attendance_out_min_gap_minutes' => 0]);

        foreach ([
            ['hash' => 'repair-qd-only-in', 'time' => '2026-08-20 08:59:00'],
            ['hash' => 'repair-qd-only-out', 'time' => '2026-08-20 19:01:00'],
        ] as $row) {
            ZktecoAccessEvent::query()->create([
                'event_hash' => hash('sha256', $row['hash']),
                'device_sn' => self::DEVICE_SN,
                'employee_id' => 6022,
                'pin' => 6022,
                'event_time' => Carbon::parse($row['time'], 'Asia/Dhaka'),
                'recorded_at' => Carbon::parse($row['time'], 'Asia/Dhaka'),
                'event_code' => 0,
                'event_label' => 'Normal Punch Open',
                'event_category' => 'access',
                'door_number' => 1,
                'in_out_status' => 0,
                'in_out_label' => 'Check-In',
                'verify_type' => 15,
                'verify_label' => 'Face',
                'source' => 'querydata',
                'payload' => '{}',
            ]);
        }

        AttendanceRequest::query()->create([
            'employee_id' => 6022,
            'device_type' => 'zkteco',
            'device_identifier' => self::DEVICE_SN,
            'request_type' => 'zkteco_daily_span',
            'workflow_stage' => 'Requested',
            'request_date' => '2026-08-20',
            'requested_in_time' => '2026-08-20 08:59:00',
            'requested_out_time' => null,
            'status' => 'pending',
        ]);

        $exit = Artisan::call('zkteco:repair-attendance-requests', [
            '--force' => true,
            '--days' => '14',
            '--skip-enrich' => true,
            '--skip-master-sync' => true,
        ]);
        $this->assertSame(0, $exit);

        $this->assertSame(0, AttendanceRequest::query()->where('employee_id', 6022)->count());
        $this->assertStringContainsString('[discard-dump-replay]', Artisan::output());

        Carbon::setTestNow();
    }

    public function test_querydata_does_not_create_friday_replaying_thursday_event_clocks(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-08-16 18:00:00', 'Asia/Dhaka'));
        $pin = 6030;

        $this->seedAccessEvent($pin, '2026-08-13 10:42:13', 'rtlog', 'gazi-14-thu-in');
        $this->seedAccessEvent($pin, '2026-08-13 18:37:26', 'rtlog', 'gazi-14-thu-out');

        AttendanceRequest::query()->create([
            'employee_id' => $pin,
            'device_type' => 'zkteco',
            'device_identifier' => self::DEVICE_SN,
            'request_type' => 'zkteco_daily_span',
            'workflow_stage' => 'Requested',
            'request_date' => '2026-08-13',
            'requested_in_time' => '2026-08-13 10:28:03',
            'requested_out_time' => '2026-08-13 18:42:34',
            'status' => 'pending',
        ]);

        $workflow = app(AttendanceRequestWorkflowService::class);
        foreach ([
            ['time' => '2026-08-14 10:42:13', 'hash' => 'gazi-14-fri-a'],
            ['time' => '2026-08-14 10:43:02', 'hash' => 'gazi-14-fri-b'],
            ['time' => '2026-08-14 18:37:26', 'hash' => 'gazi-14-fri-c'],
        ] as $row) {
            $event = $this->seedAccessEvent(
                $pin,
                $row['time'],
                'querydata',
                $row['hash'],
                '2026-08-16 17:58:00'
            );
            $workflow->recordFromAccessEvent($event);
        }

        $this->assertSame(1, AttendanceRequest::query()->where('employee_id', $pin)->count());
        $thursday = AttendanceRequest::query()->where('employee_id', $pin)->first();
        $this->assertSame('2026-08-13', Carbon::parse($thursday?->request_date)->toDateString());
        $this->assertSame('2026-08-13 10:28:03', $thursday?->requested_in_time?->format('Y-m-d H:i:s'));

        Carbon::setTestNow();
    }

    public function test_repair_discards_friday_leftover_that_replays_thursday_event_clocks(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-08-22 12:00:00', 'Asia/Dhaka'));
        $pin = 6031;

        $this->seedAccessEvent($pin, '2026-08-13 10:42:13', 'rtlog', 'gazi-14-repair-thu-in');
        $this->seedAccessEvent($pin, '2026-08-13 18:37:26', 'rtlog', 'gazi-14-repair-thu-out');
        $this->seedAccessEvent($pin, '2026-08-14 10:42:13', 'querydata', 'gazi-14-repair-fri-a', '2026-08-16 17:58:00');
        $this->seedAccessEvent($pin, '2026-08-14 10:43:02', 'querydata', 'gazi-14-repair-fri-b', '2026-08-16 17:58:00');
        $this->seedAccessEvent($pin, '2026-08-14 18:37:26', 'querydata', 'gazi-14-repair-fri-c', '2026-08-16 17:58:00');

        AttendanceRequest::query()->create([
            'employee_id' => $pin,
            'device_type' => 'zkteco',
            'device_identifier' => self::DEVICE_SN,
            'request_type' => 'zkteco_daily_span',
            'workflow_stage' => 'Requested',
            'request_date' => '2026-08-13',
            'requested_in_time' => '2026-08-13 10:28:03',
            'requested_out_time' => '2026-08-13 18:42:34',
            'status' => 'pending',
        ]);
        AttendanceRequest::query()->create([
            'employee_id' => $pin,
            'device_type' => 'zkteco',
            'device_identifier' => self::DEVICE_SN,
            'request_type' => 'zkteco_daily_span',
            'workflow_stage' => 'Requested',
            'request_date' => '2026-08-14',
            'requested_in_time' => '2026-08-14 10:42:13',
            'requested_out_time' => '2026-08-14 18:37:26',
            'status' => 'pending',
        ]);

        $exit = Artisan::call('zkteco:repair-attendance-requests', [
            '--force' => true,
            '--days' => '14',
            '--skip-enrich' => true,
            '--skip-master-sync' => true,
        ]);
        $this->assertSame(0, $exit);
        $this->assertStringContainsString('[discard-dump-replay]', Artisan::output());

        $this->assertSame(0, AttendanceRequest::query()
            ->where('employee_id', $pin)
            ->whereDate('request_date', '2026-08-14')
            ->count());
        $thursday = AttendanceRequest::query()
            ->where('employee_id', $pin)
            ->whereDate('request_date', '2026-08-13')
            ->first();
        $this->assertNotNull($thursday);

        Carbon::setTestNow();
    }

    public function test_querydata_does_not_create_day_replaying_previous_rtlog_clock(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-08-22 12:00:00', 'Asia/Dhaka'));
        $pin = 6032;

        $this->seedAccessEvent($pin, '2026-08-20 10:22:00', 'rtlog', 'gazi-21-thu-in');

        $workflow = app(AttendanceRequestWorkflowService::class);
        foreach ([
            ['time' => '2026-08-21 10:22:00', 'hash' => 'gazi-21-fri-in'],
            ['time' => '2026-08-21 18:43:00', 'hash' => 'gazi-21-fri-out'],
        ] as $row) {
            $event = $this->seedAccessEvent($pin, $row['time'], 'querydata', $row['hash'], '2026-08-22 08:00:00');
            $workflow->recordFromAccessEvent($event);
        }

        $this->assertSame(0, AttendanceRequest::query()->where('employee_id', $pin)->count());

        Carbon::setTestNow();
    }

    public function test_repair_discards_querydata_only_day_replaying_previous_rtlog_clock(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-08-22 12:00:00', 'Asia/Dhaka'));
        $pin = 6033;

        $this->seedAccessEvent($pin, '2026-08-20 10:22:00', 'rtlog', 'gazi-21-repair-thu-in');
        $this->seedAccessEvent($pin, '2026-08-21 10:22:00', 'querydata', 'gazi-21-repair-fri-in', '2026-08-22 08:00:00');
        $this->seedAccessEvent($pin, '2026-08-21 18:43:00', 'querydata', 'gazi-21-repair-fri-out', '2026-08-22 08:00:00');

        AttendanceRequest::query()->create([
            'employee_id' => $pin,
            'device_type' => 'zkteco',
            'device_identifier' => self::DEVICE_SN,
            'request_type' => 'zkteco_daily_span',
            'workflow_stage' => 'Requested',
            'request_date' => '2026-08-21',
            'requested_in_time' => '2026-08-21 10:22:00',
            'requested_out_time' => '2026-08-21 18:43:00',
            'status' => 'pending',
        ]);

        $exit = Artisan::call('zkteco:repair-attendance-requests', [
            '--force' => true,
            '--days' => '14',
            '--skip-enrich' => true,
            '--skip-master-sync' => true,
        ]);
        $this->assertSame(0, $exit);

        $this->assertSame(0, AttendanceRequest::query()->where('employee_id', $pin)->count());

        Carbon::setTestNow();
    }

    public function test_repair_discards_unique_querydata_dump_without_rtlog(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-08-22 20:00:00', 'Asia/Dhaka'));
        $pin = 6034;

        $this->seedAccessEvent($pin, '2026-08-21 10:22:00', 'rtlog', 'unique-dump-prev');
        $this->seedAccessEvent($pin, '2026-08-22 08:59:00', 'querydata', 'unique-dump-in');
        $this->seedAccessEvent($pin, '2026-08-22 19:01:00', 'querydata', 'unique-dump-out');

        AttendanceRequest::query()->create([
            'employee_id' => $pin,
            'device_type' => 'zkteco',
            'device_identifier' => self::DEVICE_SN,
            'request_type' => 'zkteco_daily_span',
            'workflow_stage' => 'Requested',
            'request_date' => '2026-08-22',
            'requested_in_time' => '2026-08-22 08:59:00',
            'requested_out_time' => null,
            'status' => 'pending',
        ]);

        $exit = Artisan::call('zkteco:repair-attendance-requests', [
            '--force' => true,
            '--days' => '14',
            '--skip-enrich' => true,
            '--skip-master-sync' => true,
        ]);
        $this->assertSame(0, $exit);
        $this->assertStringContainsString('[discard-dump-replay]', Artisan::output());
        $this->assertSame(0, AttendanceRequest::query()->where('employee_id', $pin)->whereDate('request_date', '2026-08-22')->count());

        Carbon::setTestNow();
    }

    public function test_querydata_does_not_create_unique_dump_friday_without_rtlog(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-08-21 20:00:00', 'Asia/Dhaka'));
        $pin = 6037;

        $workflow = app(AttendanceRequestWorkflowService::class);
        foreach ([
            ['time' => '2026-08-21 08:42:00', 'hash' => 'juwel-fri-in'],
            ['time' => '2026-08-21 18:56:00', 'hash' => 'juwel-fri-out'],
        ] as $row) {
            $event = $this->seedAccessEvent($pin, $row['time'], 'querydata', $row['hash']);
            $workflow->recordFromAccessEvent($event);
        }

        $this->assertSame(0, AttendanceRequest::query()->where('employee_id', $pin)->count());

        Carbon::setTestNow();
    }

    public function test_repair_discards_unique_dump_friday_leftover(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-08-22 12:00:00', 'Asia/Dhaka'));
        $pin = 6038;

        $this->seedAccessEvent($pin, '2026-08-20 08:50:00', 'rtlog', 'juwel-thu-in');
        $this->seedAccessEvent($pin, '2026-08-21 08:42:00', 'querydata', 'juwel-repair-fri-in');
        $this->seedAccessEvent($pin, '2026-08-21 18:56:00', 'querydata', 'juwel-repair-fri-out');

        AttendanceRequest::query()->create([
            'employee_id' => $pin,
            'device_type' => 'zkteco',
            'device_identifier' => self::DEVICE_SN,
            'request_type' => 'zkteco_daily_span',
            'workflow_stage' => 'Requested',
            'request_date' => '2026-08-21',
            'requested_in_time' => '2026-08-21 08:42:00',
            'requested_out_time' => '2026-08-21 18:56:00',
            'status' => 'pending',
        ]);

        $exit = Artisan::call('zkteco:repair-attendance-requests', [
            '--force' => true,
            '--days' => '14',
            '--skip-enrich' => true,
            '--skip-master-sync' => true,
        ]);
        $this->assertSame(0, $exit);
        $this->assertStringContainsString('[discard-dump-replay]', Artisan::output());
        $this->assertSame(0, AttendanceRequest::query()->where('employee_id', $pin)->count());

        Carbon::setTestNow();
    }

    public function test_querydata_does_not_create_skip_day_clone_when_yesterday_has_no_events(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-08-16 18:00:00', 'Asia/Dhaka'));
        $pin = 6039;

        $this->seedAccessEvent($pin, '2026-08-12 08:58:49', 'rtlog', 'ashrafin-wed');

        $workflow = app(AttendanceRequestWorkflowService::class);
        $event = $this->seedAccessEvent($pin, '2026-08-14 08:29:00', 'querydata', 'ashrafin-fri-skip');
        $workflow->recordFromAccessEvent($event);

        $this->assertSame(0, AttendanceRequest::query()->where('employee_id', $pin)->count());

        Carbon::setTestNow();
    }

    public function test_repair_discards_skip_day_querydata_clone(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-08-16 18:00:00', 'Asia/Dhaka'));
        $pin = 6040;

        $this->seedAccessEvent($pin, '2026-08-12 08:58:49', 'rtlog', 'ashrafin-repair-wed');
        $this->seedAccessEvent($pin, '2026-08-14 08:29:00', 'querydata', 'ashrafin-repair-fri', '2026-08-16 17:58:00');

        AttendanceRequest::query()->create([
            'employee_id' => $pin,
            'device_type' => 'zkteco',
            'device_identifier' => self::DEVICE_SN,
            'request_type' => 'zkteco_daily_span',
            'workflow_stage' => 'Requested',
            'request_date' => '2026-08-14',
            'requested_in_time' => '2026-08-14 08:29:00',
            'requested_out_time' => null,
            'status' => 'pending',
        ]);

        $exit = Artisan::call('zkteco:repair-attendance-requests', [
            '--force' => true,
            '--days' => '14',
            '--skip-enrich' => true,
            '--skip-master-sync' => true,
        ]);
        $this->assertSame(0, $exit);
        $this->assertStringContainsString('[discard-dump-replay]', Artisan::output());
        $this->assertSame(0, AttendanceRequest::query()->where('employee_id', $pin)->count());

        Carbon::setTestNow();
    }

    public function test_friday_rtlog_plus_querydata_keeps_in_and_does_not_set_dump_out(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-08-21 20:00:00', 'Asia/Dhaka'));
        $pin = 6035;

        $workflow = app(AttendanceRequestWorkflowService::class);
        $live = $this->seedAccessEvent($pin, '2026-08-21 10:22:00', 'rtlog', 'fri-live-in');
        $dump = $this->seedAccessEvent($pin, '2026-08-21 18:43:00', 'querydata', 'fri-dump-out');
        $workflow->recordFromAccessEvent($live);
        $workflow->recordFromAccessEvent($dump);

        $request = AttendanceRequest::query()->where('employee_id', $pin)->first();
        $this->assertNotNull($request);
        $this->assertSame('2026-08-21 10:22:00', $request->requested_in_time?->format('Y-m-d H:i:s'));
        $this->assertNull($request->requested_out_time);

        Carbon::setTestNow();
    }

    public function test_two_friday_rtlogs_last_punch_wins_out(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-08-21 20:00:00', 'Asia/Dhaka'));
        $pin = 6036;

        $workflow = app(AttendanceRequestWorkflowService::class);
        $first = $this->seedAccessEvent($pin, '2026-08-21 10:22:00', 'rtlog', 'fri-two-rtlog-in');
        $second = $this->seedAccessEvent($pin, '2026-08-21 17:00:00', 'rtlog', 'fri-two-rtlog-out');
        $workflow->recordFromAccessEvent($first);
        $workflow->recordFromAccessEvent($second);

        $request = AttendanceRequest::query()->where('employee_id', $pin)->first();
        $this->assertNotNull($request);
        $this->assertSame('2026-08-21 10:22:00', $request->requested_in_time?->format('Y-m-d H:i:s'));
        $this->assertSame('2026-08-21 17:00:00', $request->requested_out_time?->format('Y-m-d H:i:s'));

        Carbon::setTestNow();
    }

    public function test_querydata_earlier_dump_does_not_pull_live_in_earlier(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-08-25 20:00:00', 'Asia/Dhaka'));
        $pin = 9104;

        $workflow = app(AttendanceRequestWorkflowService::class);
        $live = $this->seedAccessEvent($pin, '2026-08-25 10:50:00', 'rtlog', 'gazi-live-1050-'.uniqid('', true));
        $workflow->recordFromAccessEvent($live);

        $dump = $this->seedAccessEvent($pin, '2026-08-25 10:18:00', 'querydata', 'gazi-dump-1018-'.uniqid('', true));
        $workflow->recordFromAccessEvent($dump);

        $request = AttendanceRequest::query()
            ->where('employee_id', $pin)
            ->whereDate('request_date', '2026-08-25')
            ->first();
        $this->assertNotNull($request);
        $this->assertSame('2026-08-25 10:50:00', $request->requested_in_time?->format('Y-m-d H:i:s'));
        $this->assertNull($request->requested_out_time);

        Carbon::setTestNow();
    }

    public function test_day_shifted_rtlog_does_not_set_in_or_out(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-08-25 20:00:00', 'Asia/Dhaka'));
        $pin = 9105;

        $workflow = app(AttendanceRequestWorkflowService::class);
        $live = $this->seedAccessEvent($pin, '2026-08-25 10:50:00', 'rtlog', 'shift-live-1050-'.uniqid('', true));
        $workflow->recordFromAccessEvent($live);

        $shifted = $this->seedAccessEvent(
            $pin,
            '2026-08-25 10:18:00',
            'rtlog',
            'shift-phantom-1018-'.uniqid('', true),
            null,
            ['device_time_raw' => '2026-08-26 10:18:00'],
        );
        $workflow->recordFromAccessEvent($shifted);

        $request = AttendanceRequest::query()
            ->where('employee_id', $pin)
            ->whereDate('request_date', '2026-08-25')
            ->first();
        $this->assertNotNull($request);
        $this->assertSame('2026-08-25 10:50:00', $request->requested_in_time?->format('Y-m-d H:i:s'));
        $this->assertNull($request->requested_out_time);

        Carbon::setTestNow();
    }

    public function test_repair_restores_live_in_after_dump_pollution(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-08-25 20:00:00', 'Asia/Dhaka'));
        $pin = 9106;

        $this->seedAccessEvent($pin, '2026-08-25 10:50:00', 'rtlog', 'repair-live-1050-'.uniqid('', true));
        $this->seedAccessEvent($pin, '2026-08-25 10:18:00', 'querydata', 'repair-dump-1018-'.uniqid('', true));
        $this->seedAccessEvent($pin, '2026-08-25 10:52:00', 'rtlog', 'repair-live-1052-'.uniqid('', true));

        AttendanceRequest::query()->create([
            'employee_id' => $pin,
            'request_date' => '2026-08-25',
            'requested_in_time' => '2026-08-25 10:18:00',
            'requested_out_time' => '2026-08-25 10:52:00',
            'request_type' => 'zkteco_daily_span',
            'device_type' => 'zkteco',
            'device_identifier' => self::DEVICE_SN,
            'workflow_stage' => 'Requested',
            'status' => 'pending',
        ]);

        $this->artisan('zkteco:repair-attendance-requests', [
            '--force' => true,
            '--days' => 3,
            '--employee-id' => (string) $pin,
            '--skip-enrich' => true,
            '--skip-master-sync' => true,
        ])->assertSuccessful();

        $request = AttendanceRequest::query()
            ->where('employee_id', $pin)
            ->whereDate('request_date', '2026-08-25')
            ->first();
        $this->assertNotNull($request);
        $this->assertSame('2026-08-25 10:50:00', $request->requested_in_time?->format('Y-m-d H:i:s'));
        $this->assertSame('2026-08-25 10:52:00', $request->requested_out_time?->format('Y-m-d H:i:s'));

        Carbon::setTestNow();
    }

    public function test_repair_ignores_day_shifted_for_in(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-08-25 20:00:00', 'Asia/Dhaka'));
        $pin = 9107;

        $this->seedAccessEvent($pin, '2026-08-25 10:50:00', 'rtlog', 'repair-shift-live-'.uniqid('', true));
        $this->seedAccessEvent(
            $pin,
            '2026-08-25 10:18:00',
            'rtlog',
            'repair-shift-phantom-'.uniqid('', true),
            null,
            ['device_time_raw' => '2026-08-26 10:18:00'],
        );

        AttendanceRequest::query()->create([
            'employee_id' => $pin,
            'request_date' => '2026-08-25',
            'requested_in_time' => '2026-08-25 10:18:00',
            'requested_out_time' => null,
            'request_type' => 'zkteco_daily_span',
            'device_type' => 'zkteco',
            'device_identifier' => self::DEVICE_SN,
            'workflow_stage' => 'Requested',
            'status' => 'pending',
        ]);

        $this->artisan('zkteco:repair-attendance-requests', [
            '--force' => true,
            '--days' => 3,
            '--employee-id' => (string) $pin,
            '--skip-enrich' => true,
            '--skip-master-sync' => true,
        ])->assertSuccessful();

        $request = AttendanceRequest::query()
            ->where('employee_id', $pin)
            ->whereDate('request_date', '2026-08-25')
            ->first();
        $this->assertNotNull($request);
        $this->assertSame('2026-08-25 10:50:00', $request->requested_in_time?->format('Y-m-d H:i:s'));

        Carbon::setTestNow();
    }

    private function seedAccessEvent(
        int $pin,
        string $eventTime,
        string $source,
        string $hash,
        ?string $recordedAt = null,
        array $payload = [],
    ): ZktecoAccessEvent {
        return ZktecoAccessEvent::query()->create([
            'event_hash' => hash('sha256', $hash),
            'device_sn' => self::DEVICE_SN,
            'employee_id' => $pin,
            'pin' => $pin,
            'event_time' => Carbon::parse($eventTime, 'Asia/Dhaka'),
            'recorded_at' => Carbon::parse($recordedAt ?? $eventTime, 'Asia/Dhaka'),
            'event_code' => 0,
            'event_label' => 'Normal Punch Open',
            'event_category' => 'access',
            'door_number' => 1,
            'in_out_status' => 0,
            'in_out_label' => 'Check-In',
            'verify_type' => 15,
            'verify_label' => 'Face',
            'source' => $source,
            'payload' => $payload === [] ? '{}' : $payload,
        ]);
    }
}
