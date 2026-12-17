<?php

namespace Tests\Feature;

use App\Models\AttendanceDevice;
use App\Models\AttendanceRequest;
use App\Models\ZktecoDeviceUser;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PublicIntegrationApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['erp.enabled' => false]);
        Cache::flush();
    }

    public function test_attendance_requests_index_without_jwt(): void
    {
        AttendanceRequest::query()->create([
            'employee_id' => 4242,
            'device_type' => 'zkteco',
            'request_date' => now()->toDateString(),
            'status' => 'pending',
            'supervisor_status' => 'pending',
            'hr_status' => 'pending',
            'request_type' => 'zkteco_daily_span',
            'workflow_stage' => 'Requested',
        ]);

        $response = $this->getJson('/api/v1/attendance-requests?employeeId=4242&limit=10');

        $response->assertOk()
            ->assertJsonPath('message', 'Attendance requests fetched successfully.')
            ->assertJsonStructure(['data', 'meta' => ['total', 'current_page', 'last_page', 'per_page']]);

        $this->assertCount(1, $response->json('data'));
        $this->assertSame(4242, $response->json('data.0.employee.id'));
        $response->assertJsonStructure([
            'data' => [[
                'employee' => ['id', 'name', 'designation', 'department'],
                'sector',
            ]],
        ]);
    }

    public function test_attendance_requests_index_enriches_employee_metadata_via_bearer_token(): void
    {
        config([
            'erp.enabled' => true,
            'erp.base_url' => 'http://erp.test',
        ]);

        Http::fake([
            'http://erp.test/api/v1/allsectors' => Http::response([
                'data' => [
                    ['id' => 1, 'name' => 'Head Office'],
                ],
            ], 200),
            'http://erp.test/api/v1/getEmployeeListSearchinfo*' => Http::response([
                'data' => [
                    [
                        'emp_id' => 'emp-1904',
                        'first_name' => 'Jane',
                        'last_name' => 'Doe',
                        'designation' => 'Manager',
                        'department' => 'HR',
                    ],
                ],
            ], 200),
        ]);

        AttendanceRequest::query()->create([
            'employee_id' => 1904,
            'sector_id' => 1,
            'device_type' => 'zkteco',
            'request_date' => '2026-06-16',
            'status' => 'pending',
            'supervisor_status' => 'pending',
            'hr_status' => 'pending',
            'request_type' => 'zkteco_daily_span',
            'workflow_stage' => 'Requested',
        ]);

        $this->withHeader('Authorization', 'Bearer user-token')
            ->getJson('/api/v1/attendance-requests?employeeId=1904&limit=10')
            ->assertOk()
            ->assertJsonPath('data.0.employee.id', 1904)
            ->assertJsonPath('data.0.employee.name', 'Jane Doe')
            ->assertJsonPath('data.0.employee.designation', 'Manager')
            ->assertJsonPath('data.0.employee.department', 'HR')
            ->assertJsonPath('data.0.sector.id', 1)
            ->assertJsonPath('data.0.sector.name', 'Head Office');
    }

    public function test_attendance_requests_index_enriches_metadata_via_service_token_without_bearer(): void
    {
        config([
            'erp.enabled' => true,
            'erp.base_url' => 'http://erp.test',
            'erp.token' => 'service-token',
        ]);

        Http::fake([
            'http://erp.test/api/v1/allsectors' => Http::response([
                'data' => [
                    ['id' => 1, 'name' => 'Head Office'],
                ],
            ], 200),
            'http://erp.test/api/v1/getEmployeeListSearchinfo*' => Http::response([
                'data' => [
                    [
                        'emp_id' => 'emp-1904',
                        'first_name' => 'Jane',
                        'last_name' => 'Doe',
                        'designation' => 'Manager',
                        'department' => 'HR',
                    ],
                ],
            ], 200),
        ]);

        AttendanceRequest::query()->create([
            'employee_id' => 1904,
            'sector_id' => 1,
            'device_type' => 'zkteco',
            'request_date' => '2026-06-16',
            'status' => 'pending',
            'supervisor_status' => 'pending',
            'hr_status' => 'pending',
            'request_type' => 'zkteco_daily_span',
            'workflow_stage' => 'Requested',
        ]);

        $this->getJson('/api/v1/attendance-requests?employeeId=1904&limit=10')
            ->assertOk()
            ->assertJsonPath('data.0.employee.designation', 'Manager')
            ->assertJsonPath('data.0.employee.department', 'HR')
            ->assertJsonPath('data.0.sector.name', 'Head Office')
            ->assertJsonPath('meta.warnings', []);
    }

    public function test_attendance_requests_index_enriches_metadata_via_tokenless_erp_without_bearer_or_service_token(): void
    {
        config([
            'erp.enabled' => true,
            'erp.base_url' => 'http://erp.test',
            'erp.token' => null,
        ]);

        Http::fake([
            'http://erp.test/api/v1/allsectors' => Http::response([
                'data' => [
                    ['id' => 1, 'name' => 'Head Office'],
                ],
            ], 200),
            'http://erp.test/api/v1/getEmployeeListSearchinfo*' => Http::response([
                'data' => [
                    [
                        'emp_id' => 'emp-1904',
                        'first_name' => 'Jane',
                        'last_name' => 'Doe',
                        'designation' => 'Manager',
                        'department' => 'HR',
                    ],
                ],
            ], 200),
        ]);

        AttendanceRequest::query()->create([
            'employee_id' => 1904,
            'sector_id' => 1,
            'device_type' => 'zkteco',
            'request_date' => '2026-06-16',
            'status' => 'pending',
            'supervisor_status' => 'pending',
            'hr_status' => 'pending',
            'request_type' => 'zkteco_daily_span',
            'workflow_stage' => 'Requested',
        ]);

        $this->getJson('/api/v1/attendance-requests?employeeId=1904&limit=10')
            ->assertOk()
            ->assertJsonPath('data.0.employee.designation', 'Manager')
            ->assertJsonPath('data.0.employee.department', 'HR')
            ->assertJsonPath('data.0.sector.name', 'Head Office')
            ->assertJsonPath('meta.warnings', []);

        Http::assertSent(function ($request) {
            if (! str_contains($request->url(), 'erp.test')) {
                return false;
            }

            return $request->header('Authorization') === [];
        });
    }

    public function test_attendance_requests_index_survives_erp_connection_failure_with_bearer_token(): void
    {
        config([
            'erp.enabled' => true,
            'erp.base_url' => 'http://erp.test',
        ]);

        Http::fake(function () {
            throw new ConnectionException('ERP unavailable');
        });

        AttendanceRequest::query()->create([
            'employee_id' => 1904,
            'sector_id' => 1,
            'device_type' => 'zkteco',
            'request_date' => '2026-06-16',
            'status' => 'pending',
            'supervisor_status' => 'pending',
            'hr_status' => 'pending',
            'request_type' => 'zkteco_daily_span',
            'workflow_stage' => 'Requested',
        ]);

        $this->withHeader('Authorization', 'Bearer user-token')
            ->getJson('/api/v1/attendance-requests?employeeId=1904&limit=100')
            ->assertOk()
            ->assertJsonPath('message', 'Attendance requests fetched successfully.')
            ->assertJsonPath('data.0.employee.name', 'Employee #1904');
    }

    public function test_attendance_requests_list_supports_sector_and_date_filters(): void
    {
        AttendanceRequest::query()->create([
            'employee_id' => 100,
            'sector_id' => 5,
            'device_type' => 'zkteco',
            'request_date' => '2026-06-10',
            'status' => 'pending',
            'supervisor_status' => 'pending',
            'hr_status' => 'pending',
            'request_type' => 'zkteco_daily_span',
            'workflow_stage' => 'Requested',
        ]);

        AttendanceRequest::query()->create([
            'employee_id' => 200,
            'sector_id' => 9,
            'device_type' => 'zkteco',
            'request_date' => '2026-06-20',
            'status' => 'pending',
            'supervisor_status' => 'pending',
            'hr_status' => 'pending',
            'request_type' => 'zkteco_daily_span',
            'workflow_stage' => 'Requested',
        ]);

        $this->getJson('/api/v1/attendance-requests?sectorId=5&from=2026-06-01&to=2026-06-15&limit=10')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.employee.id', 100)
            ->assertJsonPath('data.0.sector.id', 5);
    }

    public function test_supervisor_and_hr_decision_flow_without_jwt(): void
    {
        $device = AttendanceDevice::query()->create([
            'device_sn' => 'SN-100',
            'device_identifier' => 'SN-100',
            'device_name' => 'Gate A',
            'device_type' => 'zkteco',
            'sector_id' => 5,
            'status' => 'approved',
        ]);

        $request = AttendanceRequest::query()->create([
            'employee_id' => 99,
            'sector_id' => 5,
            'device_type' => 'zkteco',
            'device_identifier' => $device->device_identifier,
            'request_date' => now()->toDateString(),
            'status' => 'pending',
            'supervisor_status' => 'pending',
            'hr_status' => 'pending',
            'request_type' => 'zkteco_daily_span',
            'workflow_stage' => 'Requested',
        ]);

        $this->postJson("/api/v1/attendance-requests/{$request->id}/supervisor-decision", [
            'decision' => 'approved',
            'remarks' => 'Looks good',
        ])->assertOk()->assertJsonPath('data.supervisorStatus', 'approved');

        $this->postJson("/api/v1/attendance-requests/{$request->id}/hr-decision", [
            'decision' => 'approved',
            'remarks' => 'HR ok',
        ])->assertOk()->assertJsonPath('data.status', 'approved');
    }

    public function test_hr_approve_blocked_when_device_not_approved(): void
    {
        $request = AttendanceRequest::query()->create([
            'employee_id' => 77,
            'device_type' => 'zkteco',
            'device_identifier' => 'UNKNOWN-DEVICE',
            'request_date' => now()->toDateString(),
            'status' => 'pending',
            'supervisor_status' => 'approved',
            'hr_status' => 'pending',
            'request_type' => 'zkteco_daily_span',
            'workflow_stage' => 'Awaiting HR',
        ]);

        $this->postJson("/api/v1/attendance-requests/{$request->id}/hr-decision", [
            'decision' => 'approved',
        ])->assertStatus(422);
    }

    public function test_attendance_devices_list_and_approve_with_sector_id_camel_case(): void
    {
        $pending = AttendanceDevice::query()->create([
            'device_sn' => 'SN-200',
            'device_identifier' => 'SN-200',
            'device_name' => 'Pending Gate',
            'device_type' => 'zkteco',
            'status' => 'pending',
        ]);

        $this->getJson('/api/v1/attendance-devices?limit=10')
            ->assertOk()
            ->assertJsonPath('message', 'Attendance devices fetched successfully.');

        $this->postJson("/api/v1/attendance-devices/{$pending->id}/approve", [
            'sectorId' => 12,
        ])->assertOk()->assertJsonPath('data.sector.id', 12);

        $rejectTarget = AttendanceDevice::query()->create([
            'device_sn' => 'SN-201',
            'device_identifier' => 'SN-201',
            'device_name' => 'Reject Gate',
            'device_type' => 'zkteco',
            'status' => 'pending',
        ]);

        $this->postJson("/api/v1/attendance-devices/{$rejectTarget->id}/reject")
            ->assertOk()
            ->assertJsonPath('data.status', 'rejected');

        $removeTarget = AttendanceDevice::query()->create([
            'device_sn' => 'SN-202',
            'device_identifier' => 'SN-202',
            'device_name' => 'Remove Gate',
            'device_type' => 'zkteco',
            'status' => 'pending',
        ]);

        $this->deleteJson("/api/v1/attendance-devices/{$removeTarget->id}")
            ->assertOk()
            ->assertJsonPath('data.status', 'ignored');
    }

    public function test_zkteco_stats_and_users_without_jwt(): void
    {
        ZktecoDeviceUser::query()->create([
            'device_sn' => 'SN-300',
            'sector_id' => 1,
            'employee_id' => 10,
            'pin' => 10,
            'name' => 'Test User',
            'status' => 'active',
        ]);

        $this->getJson('/api/zkteco/stats')
            ->assertOk()
            ->assertJsonStructure(['today_events', 'total_users', 'access_today', 'users']);

        $this->getJson('/api/zkteco/users?per_page=5')
            ->assertOk()
            ->assertJsonStructure(['users', 'current_page', 'total'])
            ->assertJsonPath('users.0.pin', 10);

        $this->getJson('/api/zkteco/registration-stats')
            ->assertOk()
            ->assertJsonStructure([
                'total_users',
                'pending_commands',
                'sent_commands',
                'acked_commands',
            ]);
    }

    public function test_zkteco_dashboard_tabs_return_frontend_shapes(): void
    {
        \App\Models\ZktecoAccessEvent::query()->create([
            'event_hash' => hash('sha256', 'SN-TAB-42-'.now()->timestamp),
            'device_sn' => 'SN-TAB',
            'pin' => 42,
            'event_time' => now(),
            'event_label' => 'Verified',
            'event_category' => 'access',
            'door_number' => '1',
            'in_out_label' => 'In',
            'verify_label' => 'Fingerprint',
        ]);

        \App\Models\ZktecoDeviceStatus::query()->create([
            'status_hash' => hash('sha256', 'SN-TAB-status-'.now()->timestamp),
            'device_sn' => 'SN-TAB',
            'status_time' => now(),
            'sensor' => '1',
            'relay' => '0',
            'door' => 'Closed',
            'alarm' => 'None',
        ]);

        $this->getJson('/api/zkteco/access-events?per_page=5')
            ->assertOk()
            ->assertJsonStructure(['events', 'current_page'])
            ->assertJsonPath('events.0.time', fn ($value) => $value !== null);

        $this->getJson('/api/zkteco/device-status?per_page=5&sn=SN-TAB')
            ->assertOk()
            ->assertJsonStructure(['states', 'current_page'])
            ->assertJsonPath('states.0.device_sn', 'SN-TAB');
    }

    public function test_zkteco_registration_integration_contract(): void
    {
        $device = AttendanceDevice::query()->create([
            'device_sn' => 'SN-REG',
            'device_identifier' => 'SN-REG',
            'device_name' => 'Register Gate',
            'device_type' => 'zkteco',
            'sector_id' => 3,
            'status' => 'approved',
        ]);

        $options = $this->getJson('/api/zkteco/registration-options')
            ->assertOk()
            ->assertJsonStructure(['sectors', 'devices'])
            ->json();

        $this->assertTrue(
            collect($options['devices'])->contains(fn (array $row) => ($row['deviceIdentifier'] ?? null) === 'SN-REG')
        );

        $this->getJson('/api/zkteco/device-users-list')
            ->assertOk()
            ->assertJsonStructure(['users', 'current_page']);

        $this->postJson('/api/zkteco/register-user', [
            'sectorId' => 3,
            'device_sn' => 'SN-REG',
            'employeeId' => 55,
            'privilege' => 0,
            'group_id' => 1,
        ])->assertCreated()
            ->assertJsonStructure(['user' => ['device_sn', 'pin']])
            ->assertJsonPath('user.pin', 55);

        $this->getJson('/api/zkteco/command-status/SN-REG/55')
            ->assertOk()
            ->assertJsonStructure(['summary' => ['pending', 'sent', 'acked', 'failed']]);
    }

    public function test_zkteco_delete_device_user_is_idempotent_for_missing_and_soft_deleted(): void
    {
        $user = ZktecoDeviceUser::query()->create([
            'device_sn' => 'SN-DEL',
            'sector_id' => 1,
            'employee_id' => 164,
            'pin' => 164,
            'name' => 'Delete Target',
            'status' => 'active',
        ]);

        $this->deleteJson("/api/zkteco/device-users/{$user->id}")
            ->assertOk()
            ->assertJsonPath('message', fn ($value) => is_string($value) && $value !== '');

        $this->deleteJson("/api/zkteco/device-users/{$user->id}")
            ->assertOk()
            ->assertJsonPath('already_absent', true);

        $this->deleteJson('/api/zkteco/device-users/999999')
            ->assertOk()
            ->assertJsonPath('already_absent', true);
    }

    public function test_zkteco_update_device_user_returns_404_when_soft_deleted(): void
    {
        $user = ZktecoDeviceUser::query()->create([
            'device_sn' => 'SN-UPD',
            'sector_id' => 1,
            'employee_id' => 165,
            'pin' => 165,
            'name' => 'Update Target',
            'status' => 'active',
        ]);

        $user->delete();

        $this->putJson("/api/zkteco/device-users/{$user->id}", [
            'name' => 'Renamed',
        ])->assertNotFound()
            ->assertJsonPath('already_absent', true);
    }

    public function test_zkteco_employee_options_accepts_q_alias(): void
    {
        $this->getJson('/api/zkteco/employee-options?sectorId=1&q=john')
            ->assertOk()
            ->assertJsonStructure(['employees', 'sectorId']);
    }

    public function test_cors_preflight_from_trycloudflare_origin(): void
    {
        $response = $this->call(
            'OPTIONS',
            '/api/zkteco/stats',
            [],
            [],
            [],
            [
                'HTTP_ORIGIN' => 'https://abc123-random-name.trycloudflare.com',
                'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'GET',
            ]
        );

        $response->assertSuccessful();
        $this->assertNotNull($response->headers->get('Access-Control-Allow-Origin'));
    }

    public function test_cors_preflight_on_attendance_requests(): void
    {
        $response = $this->call(
            'OPTIONS',
            '/api/v1/attendance-requests',
            [],
            [],
            [],
            [
                'HTTP_ORIGIN' => 'http://127.0.0.1:5173',
                'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'GET',
            ]
        );

        $response->assertSuccessful();
        $this->assertNotNull($response->headers->get('Access-Control-Allow-Origin'));
    }

    public function test_attendance_requests_index_limit_100_with_admin_origin(): void
    {
        for ($i = 1; $i <= 100; $i++) {
            AttendanceRequest::query()->create([
                'employee_id' => 5000 + $i,
                'device_type' => 'android',
                'request_date' => now()->toDateString(),
                'status' => 'pending',
                'supervisor_status' => 'pending',
                'hr_status' => 'pending',
                'request_type' => 'self_punch',
                'workflow_stage' => 'Requested',
            ]);
        }

        $response = $this->withHeaders([
            'Origin' => 'https://hrm.ciphercall.dev',
        ])->getJson('/api/v1/attendance-requests?limit=100');

        $response->assertOk()
            ->assertJsonPath('message', 'Attendance requests fetched successfully.')
            ->assertJsonCount(100, 'data');
    }
}
