<?php

namespace Tests\Feature;

use App\Livewire\Devices\HikvisionDiagnosticsPage;
use App\Models\ErpEmployee;
use App\Models\HikvisionDevice;
use App\Models\HikvisionDeviceCommand;
use App\Models\HikvisionRawLog;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Livewire\Livewire;
use Tests\TestCase;

class HikvisionDiagnosticsRawPayloadTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
    }

    private function operator(): User
    {
        $user = User::factory()->create(['is_super_admin' => true, 'is_admin' => true]);
        $user->assignRole('Super Admin');

        return $user;
    }

    /**
     * @param  array<string, mixed>  $event
     */
    private function eventBody(array $event, string $uuid = 'uuid-1'): string
    {
        return (string) json_encode([
            'eventNum' => 1,
            'eventList' => [
                [
                    'UUID' => $uuid,
                    'dataFormat' => 'jsonData',
                    'data' => base64_encode((string) json_encode($event)),
                ],
            ],
        ]);
    }

    public function test_command_results_show_the_firmware_code_and_can_be_filtered_by_employee(): void
    {
        // Super-admin flags are enough for the page's gate; this test deliberately
        // avoids assignRole(), which the seeder cannot satisfy in this container
        // (a pre-existing failure shared by the rest of this file).
        $user = User::factory()->create(['is_super_admin' => true, 'is_admin' => true]);

        HikvisionDeviceCommand::query()->create([
            'device_id' => 'GR9698585',
            'employee_no' => '1904',
            'command_type' => 'face_setup',
            'uuid' => 'uuid-face-1',
            'url' => 'PUT /ISAPI/Intelligent/FDLib/FDSetUp?format=json',
            'data_format' => 'json',
            'status' => 'acked',
            'result_status' => 200,
            'result_code' => '0x00000008',
            'result_message' => 'Face picture analysis failed',
            'updated_at' => '2026-12-10 15:44:10',
        ]);

        HikvisionDeviceCommand::query()->create([
            'device_id' => 'GR9698587',
            'employee_no' => '2000',
            'command_type' => 'user_setup',
            'uuid' => 'uuid-user-2',
            'url' => 'PUT /ISAPI/AccessControl/UserInfo/SetUp?format=json',
            'data_format' => 'json',
            'status' => 'failed',
            'result_status' => 500,
            'error' => 'Expired before the device collected the command.',
        ]);

        // `status` alone would report the face as accepted; the code is what says
        // the firmware rejected the picture.
        $this->actingAs($user)
            ->get('/machines-attendance/hikvision-diagnostics')
            ->assertOk()
            ->assertSee('face_setup')
            ->assertSee('0x00000008')
            ->assertSee('Face picture analysis failed');

        Livewire::actingAs($user)
            ->test(HikvisionDiagnosticsPage::class)
            ->set('commandEmployee', '1904')
            ->assertSee('face_setup')
            ->assertDontSee('uuid-user-2')
            ->assertDontSee('Expired before the device collected the command.');
    }

    public function test_raw_body_is_shown_after_unlocking_the_encrypted_payload(): void
    {
        $user = $this->operator();

        HikvisionDevice::query()->create(['device_id' => 'GR9698632', 'status' => 'registered']);

        $raw = $this->eventBody([
            'dateTime' => '2026-11-11T18:26:25+06:00',
            'AccessControllerEvent' => [
                'majorEventType' => 2,
                'subEventType' => 1024,
                'inductiveEventType' => 'authenticated',
                'employeeNoString' => '',
            ],
        ]);

        $log = HikvisionRawLog::query()->create([
            'endpoint' => 'Event',
            'http_method' => 'POST',
            'device_id' => 'GR9698632',
            'ip' => '127.0.0.1',
            'headers' => ['content-type' => ['application/json']],
            'payload' => Crypt::encryptString($raw),
            'payload_encrypted' => true,
            'payload_size' => strlen($raw),
        ]);

        $component = Livewire::actingAs($user)->test(HikvisionDiagnosticsPage::class);
        $component->assertOk();
        $component->assertSee('Inspect');

        $component->call('inspect', $log->id);

        $inspection = $component->instance()->inspection();

        $this->assertTrue($inspection['body']['available']);
        $this->assertSame('json', $inspection['body']['format']);
        $this->assertStringContainsString('eventList', (string) $inspection['body']['json']);
        $this->assertCount(1, $inspection['items']);
        $this->assertStringContainsString('majorEventType', (string) $inspection['items'][0]['decoded_json']);

        // The captured event has no employee number, so it must be reported as blocked.
        $this->assertCount(1, $inspection['verdicts']);
        $this->assertSame('no_employee', $inspection['verdicts'][0]['reason']);
    }

    public function test_purged_body_is_reported_instead_of_showing_an_empty_panel(): void
    {
        $user = $this->operator();

        $log = HikvisionRawLog::query()->create([
            'endpoint' => 'Event',
            'http_method' => 'POST',
            'device_id' => 'GR9698632',
            'ip' => '127.0.0.1',
            'headers' => ['content-type' => ['application/json']],
            'payload' => null,
            'payload_encrypted' => false,
            'payload_size' => 1102,
            'processed_at' => now(),
            'body_purged_at' => now(),
        ]);

        $component = Livewire::actingAs($user)->test(HikvisionDiagnosticsPage::class);
        $component->call('inspect', $log->id);

        $inspection = $component->instance()->inspection();

        $this->assertFalse($inspection['body']['available']);
        $this->assertSame('purged', $inspection['body']['state']);
        $this->assertSame([], $inspection['items']);
    }

    public function test_heartbeat_requests_without_a_body_are_labelled(): void
    {
        $user = $this->operator();

        $log = HikvisionRawLog::query()->create([
            'endpoint' => 'CommandRequest',
            'http_method' => 'POST',
            'device_id' => 'GR9698632',
            'ip' => '127.0.0.1',
            'headers' => ['content-type' => ['application/json']],
            'payload' => null,
            'payload_encrypted' => false,
            'payload_size' => 0,
            'processed_at' => now(),
        ]);

        $component = Livewire::actingAs($user)->test(HikvisionDiagnosticsPage::class);
        $component->call('inspect', $log->id);

        $inspection = $component->instance()->inspection();

        $this->assertSame('empty', $inspection['body']['state']);
        $this->assertSame('Request had no body', $inspection['body']['state_label']);
    }

    public function test_a_numeric_employee_on_an_access_major_would_record_attendance(): void
    {
        $user = $this->operator();

        HikvisionDevice::query()->create(['device_id' => 'GR9698632', 'status' => 'registered']);
        ErpEmployee::query()->create([
            'erp_employee_id' => 1904,
            'emp_id' => 'emp-1904',
            'pin' => 1904,
            'name' => 'Employee 1904',
            'sector_id' => 1,
        ]);

        $raw = $this->eventBody([
            'dateTime' => '2026-11-11T18:26:25+06:00',
            'AccessControllerEvent' => [
                'majorEventType' => 5,
                'subEventType' => 75,
                'attendanceStatus' => 'checkOut',
                'employeeNoString' => '1904',
            ],
        ]);
        $log = HikvisionRawLog::query()->create([
            'endpoint' => 'Event',
            'http_method' => 'POST',
            'device_id' => 'GR9698632',
            'ip' => '127.0.0.1',
            'headers' => ['content-type' => ['application/json']],
            'payload' => Crypt::encryptString($raw),
            'payload_encrypted' => true,
            'payload_size' => strlen($raw),
        ]);

        $component = Livewire::actingAs($user)->test(HikvisionDiagnosticsPage::class);
        $component->call('inspect', $log->id);

        $verdict = $component->instance()->inspection()['verdicts'][0];

        $this->assertSame(1904, $verdict['employee_id']);
        $this->assertSame('access', $verdict['category']);

        // No attendance device is linked, so the device gate is the only thing left.
        $this->assertSame('device_not_approved', $verdict['reason']);
    }
}
