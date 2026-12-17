<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

class RegisterUserPageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
        Cache::flush();
    }

    public function test_page_loads_with_sectors_when_erp_session_token_present(): void
    {
        config([
            'erp.enabled' => true,
            'erp.base_url' => 'http://erp.test',
        ]);

        Http::fake([
            'http://erp.test/api/v1/allsectors' => Http::response([
                'data' => [
                    ['id' => 10, 'name' => 'Farm A'],
                ],
            ], 200),
            'http://erp.test/api/v1/getEmployeeListSearch*' => Http::response(['data' => []], 200),
            'http://erp.test/api/v1/getEmployeeListSearchinfo*' => Http::response(['data' => []], 200),
        ]);

        $user = User::factory()->create([
            'is_super_admin' => true,
            'is_admin' => true,
        ]);

        $response = $this->actingAs($user, 'web')
            ->withSession(['erp.auth.token' => 'session-erp-token'])
            ->get('/zkteco/register-user');

        $response->assertOk();
        $response->assertSee('Farm A');
        $response->assertDontSee('ERP session not available');
    }

    public function test_page_loads_with_warning_when_erp_session_token_missing(): void
    {
        config([
            'erp.enabled' => true,
            'erp.base_url' => 'http://erp.test',
        ]);

        Http::fake();

        $user = User::factory()->create([
            'is_super_admin' => true,
            'is_admin' => true,
        ]);

        $response = $this->actingAs($user, 'web')->get('/zkteco/register-user');

        $response->assertOk();
        $response->assertSee('ERP session not available');
    }

    public function test_page_loads_when_erp_http_throws(): void
    {
        config([
            'erp.enabled' => true,
            'erp.base_url' => 'http://erp.test',
        ]);

        Http::fake(function () {
            throw new \Illuminate\Http\Client\ConnectionException('Connection refused');
        });

        $user = User::factory()->create([
            'is_super_admin' => true,
            'is_admin' => true,
        ]);

        $response = $this->actingAs($user, 'web')
            ->withSession(['erp.auth.token' => 'session-erp-token'])
            ->get('/zkteco/register-user');

        $response->assertOk();
        $response->assertSee('ERP sectors unavailable');
    }

    public function test_employees_populated_via_search_endpoint_when_sector_selected(): void
    {
        config([
            'erp.enabled' => true,
            'erp.base_url' => 'http://erp.test',
        ]);

        Http::fake([
            'http://erp.test/api/v1/allsectors' => Http::response([
                'data' => [['id' => 1, 'name' => 'HQ']],
            ], 200),
            'http://erp.test/api/v1/getEmployeeListSearchinfo*' => Http::response([
                'data' => [
                    ['emp_id' => 'emp-2006', 'first_name' => 'Khokan', 'last_name' => 'Das', 'designation' => 'Staff'],
                ],
            ], 200),
            'http://erp.test/api/v1/getEmployeeListSearch*' => Http::response(['data' => []], 404),
        ]);

        $user = User::factory()->create([
            'is_super_admin' => true,
            'is_admin' => true,
        ]);

        $this->withSession(['erp.auth.token' => 'session-erp-token']);

        Livewire::actingAs($user, 'web')
            ->test(\App\Livewire\Zkteco\RegisterUserPage::class)
            ->call('selectSector', 1, 'HQ')
            ->assertSee('Khokan Das')
            ->assertSee('emp-2006');
    }

    public function test_employees_populated_via_legacy_list_fallback(): void
    {
        config([
            'erp.enabled' => true,
            'erp.base_url' => 'http://erp.test',
        ]);

        Http::fake([
            'http://erp.test/api/v1/allsectors' => Http::response([
                'data' => [['id' => 1, 'name' => 'HQ']],
            ], 200),
            'http://erp.test/api/v1/getEmployeeListSearchinfo*' => Http::response([], 404),
            'http://erp.test/api/v1/getEmployeeListSearch*' => Http::response([], 404),
            'http://erp.test/api/v1/employee/list*' => Http::response([], 404),
            'http://erp.test/api/v1/getemployeelisturl' => Http::response([
                'data' => [
                    ['id' => 2006, 'emp_id' => 'emp-2006', 'first_name' => 'Khokan', 'last_name' => 'Das'],
                ],
            ], 200),
        ]);

        $user = User::factory()->create([
            'is_super_admin' => true,
            'is_admin' => true,
        ]);

        $this->withSession(['erp.auth.token' => 'session-erp-token']);

        Livewire::actingAs($user, 'web')
            ->test(\App\Livewire\Zkteco\RegisterUserPage::class)
            ->call('selectSector', 1, 'HQ')
            ->assertSee('Khokan Das')
            ->assertSee('emp-2006')
            ->assertSee('Sector filter unavailable');
    }

    public function test_no_results_message_when_search_has_no_matches(): void
    {
        config([
            'erp.enabled' => true,
            'erp.base_url' => 'http://erp.test',
        ]);

        Http::fake([
            'http://erp.test/api/v1/allsectors' => Http::response([
                'data' => [['id' => 1, 'name' => 'HQ']],
            ], 200),
            'http://erp.test/api/v1/getEmployeeListSearch*' => Http::response(['data' => []], 200),
            'http://erp.test/api/v1/getEmployeeListSearchinfo*' => Http::response(['data' => []], 200),
        ]);

        $user = User::factory()->create([
            'is_super_admin' => true,
            'is_admin' => true,
        ]);

        $this->withSession(['erp.auth.token' => 'session-erp-token']);

        Livewire::actingAs($user, 'web')
            ->test(\App\Livewire\Zkteco\RegisterUserPage::class)
            ->call('selectSector', 1, 'HQ')
            ->set('employee_search', 'nobody-here')
            ->assertSet('showNewUserOption', true)
            ->assertSee('Register new user: nobody-here')
            ->assertDontSee('No employees match this sector or search term');
    }

    public function test_employee_list_shows_on_focus_without_typing(): void
    {
        config([
            'erp.enabled' => true,
            'erp.base_url' => 'http://erp.test',
        ]);

        Http::fake([
            'http://erp.test/api/v1/allsectors' => Http::response([
                'data' => [['id' => 1, 'name' => 'HQ']],
            ], 200),
            'http://erp.test/api/v1/getEmployeeListSearchinfo*' => Http::response([
                'data' => [
                    ['emp_id' => 'emp-100', 'first_name' => 'Alice', 'last_name' => 'One'],
                    ['emp_id' => 'emp-200', 'first_name' => 'Bob', 'last_name' => 'Two'],
                ],
            ], 200),
        ]);

        $user = User::factory()->create([
            'is_super_admin' => true,
            'is_admin' => true,
        ]);

        $this->withSession(['erp.auth.token' => 'session-erp-token']);

        Livewire::actingAs($user, 'web')
            ->test(\App\Livewire\Zkteco\RegisterUserPage::class)
            ->call('selectSector', 1, 'HQ')
            ->call('ensureEmployeeOptions')
            ->assertCount('employeeOptions', 2)
            ->assertSee('Alice One')
            ->assertSee('Bob Two');
    }

    public function test_new_user_option_with_single_character(): void
    {
        config([
            'erp.enabled' => true,
            'erp.base_url' => 'http://erp.test',
        ]);

        Http::fake([
            'http://erp.test/api/v1/allsectors' => Http::response([
                'data' => [['id' => 1, 'name' => 'HQ']],
            ], 200),
            'http://erp.test/api/v1/getEmployeeListSearchinfo*' => Http::response([
                'data' => [
                    ['emp_id' => 'emp-100', 'first_name' => 'Alice', 'last_name' => 'One'],
                ],
            ], 200),
        ]);

        $user = User::factory()->create([
            'is_super_admin' => true,
            'is_admin' => true,
        ]);

        $this->withSession(['erp.auth.token' => 'session-erp-token']);

        Livewire::actingAs($user, 'web')
            ->test(\App\Livewire\Zkteco\RegisterUserPage::class)
            ->call('selectSector', 1, 'HQ')
            ->set('employee_search', 'x')
            ->assertSet('showNewUserOption', true)
            ->assertSee('Register new user: x');
    }

    public function test_sector_combobox_shows_all_sectors_on_load(): void
    {
        config([
            'erp.enabled' => true,
            'erp.base_url' => 'http://erp.test',
        ]);

        Http::fake([
            'http://erp.test/api/v1/allsectors' => Http::response([
                'data' => [
                    ['id' => 1, 'name' => 'HQ'],
                    ['id' => 2, 'name' => 'Plant'],
                ],
            ], 200),
        ]);

        $user = User::factory()->create([
            'is_super_admin' => true,
            'is_admin' => true,
        ]);

        $this->withSession(['erp.auth.token' => 'session-erp-token']);

        Livewire::actingAs($user, 'web')
            ->test(\App\Livewire\Zkteco\RegisterUserPage::class)
            ->assertSet('sectorStatus', 'ok')
            ->assertSet('sectorOptions.0.name', 'HQ')
            ->assertSet('sectorOptions.1.name', 'Plant')
            ->assertSee('Click to browse or type to narrow');
    }

    public function test_device_options_load_after_sector_selection(): void
    {
        config([
            'erp.enabled' => true,
            'erp.base_url' => 'http://erp.test',
        ]);

        Http::fake([
            'http://erp.test/api/v1/allsectors' => Http::response([
                'data' => [['id' => 1, 'name' => 'HQ']],
            ], 200),
        ]);

        \App\Models\AttendanceDevice::query()->create([
            'device_type' => 'zkteco',
            'device_sn' => 'SN-HQ',
            'device_name' => 'HQ Device',
            'sector_id' => 1,
            'status' => 'approved',
        ]);

        $user = User::factory()->create([
            'is_super_admin' => true,
            'is_admin' => true,
        ]);

        $this->withSession(['erp.auth.token' => 'session-erp-token']);

        Livewire::actingAs($user, 'web')
            ->test(\App\Livewire\Zkteco\RegisterUserPage::class)
            ->call('selectSector', 1, 'HQ')
            ->assertSet('sector_id', 1)
            ->assertSee('HQ Device')
            ->assertSee('SN-HQ');
    }

    public function test_typing_employee_does_not_flash_fetch_failed_on_empty_search(): void
    {
        config([
            'erp.enabled' => true,
            'erp.base_url' => 'http://erp.test',
        ]);

        Http::fake([
            'http://erp.test/api/v1/allsectors' => Http::response([
                'data' => [['id' => 1, 'name' => 'HQ']],
            ], 200),
        ]);

        $user = User::factory()->create([
            'is_super_admin' => true,
            'is_admin' => true,
        ]);

        $this->withSession(['erp.auth.token' => 'session-erp-token']);

        Livewire::actingAs($user, 'web')
            ->test(\App\Livewire\Zkteco\RegisterUserPage::class)
            ->assertSet('employeeStatus', 'ok')
            ->assertDontSee('Employee lookup failed');
    }

    public function test_select_sector_clears_device_and_employee(): void
    {
        config([
            'erp.enabled' => true,
            'erp.base_url' => 'http://erp.test',
        ]);

        Http::fake([
            'http://erp.test/api/v1/allsectors' => Http::response([
                'data' => [
                    ['id' => 1, 'name' => 'HQ'],
                    ['id' => 2, 'name' => 'Plant'],
                ],
            ], 200),
            'http://erp.test/api/v1/getEmployeeListSearchinfo*' => Http::response(['data' => []], 200),
        ]);

        \App\Models\AttendanceDevice::query()->create([
            'device_type' => 'zkteco',
            'device_sn' => 'SN-HQ',
            'device_name' => 'HQ Device',
            'sector_id' => 1,
            'status' => 'approved',
        ]);

        $user = User::factory()->create([
            'is_super_admin' => true,
            'is_admin' => true,
        ]);

        $this->withSession(['erp.auth.token' => 'session-erp-token']);

        Livewire::actingAs($user, 'web')
            ->test(\App\Livewire\Zkteco\RegisterUserPage::class)
            ->call('selectSector', 1, 'HQ')
            ->call('selectDevice', 'SN-HQ', 'HQ Device')
            ->set('employee_search', 'test')
            ->call('selectSector', 2, 'Plant')
            ->assertSet('device_sn', '')
            ->assertSet('device_search', '')
            ->assertSet('employee_search', '')
            ->assertSet('employee_id', 0);
    }

    public function test_step_one_does_not_include_wire_poll_on_root(): void
    {
        config(['erp.enabled' => false]);

        $user = User::factory()->create([
            'is_super_admin' => true,
            'is_admin' => true,
        ]);

        $response = $this->actingAs($user, 'web')->get('/zkteco/register-user');

        $response->assertOk();
        $content = $response->getContent();
        $this->assertStringNotContainsString('wire:poll.2s="checkCommandProgress"', explode('Register Users Wizard', $content)[0] ?? $content);
    }

    public function test_step_two_includes_command_poll(): void
    {
        config(['erp.enabled' => false]);

        $user = User::factory()->create([
            'is_super_admin' => true,
            'is_admin' => true,
        ]);

        Livewire::actingAs($user)
            ->test(\App\Livewire\Zkteco\RegisterUserPage::class)
            ->set('step', 2)
            ->set('pendingPin', 1001)
            ->set('pendingDeviceSn', 'SN-TEST')
            ->assertSee('wire:poll.2s="checkCommandProgress"', false);
    }

    public function test_sector_change_clears_device_selection(): void
    {
        config([
            'erp.enabled' => true,
            'erp.base_url' => 'http://erp.test',
        ]);

        Http::fake([
            'http://erp.test/api/v1/allsectors' => Http::response([
                'data' => [
                    ['id' => 1, 'name' => 'HQ'],
                    ['id' => 2, 'name' => 'Plant'],
                ],
            ], 200),
            'http://erp.test/api/v1/getEmployeeListSearchinfo*' => Http::response(['data' => []], 200),
        ]);

        \App\Models\AttendanceDevice::query()->create([
            'device_type' => 'zkteco',
            'device_sn' => 'SN-HQ',
            'device_name' => 'HQ Device',
            'sector_id' => 1,
            'status' => 'approved',
        ]);

        $user = User::factory()->create([
            'is_super_admin' => true,
            'is_admin' => true,
        ]);

        $this->withSession(['erp.auth.token' => 'session-erp-token']);

        Livewire::actingAs($user, 'web')
            ->test(\App\Livewire\Zkteco\RegisterUserPage::class)
            ->set('sector_id', 1)
            ->set('device_sn', 'SN-HQ')
            ->set('sector_id', 2)
            ->assertSet('device_sn', '');
    }

    public function test_shows_update_on_device_when_user_already_exists(): void
    {
        config([
            'erp.enabled' => true,
            'erp.base_url' => 'http://erp.test',
        ]);

        Http::fake([
            'http://erp.test/api/v1/allsectors' => Http::response([
                'data' => [['id' => 1, 'name' => 'HQ']],
            ], 200),
            'http://erp.test/api/v1/getEmployeeListSearchinfo*' => Http::response([
                'data' => [
                    ['emp_id' => 'emp-1904', 'first_name' => 'Existing', 'last_name' => 'User'],
                ],
            ], 200),
        ]);

        \App\Models\AttendanceDevice::query()->create([
            'device_type' => 'zkteco',
            'device_sn' => 'SN-1',
            'sector_id' => 1,
            'status' => 'approved',
        ]);

        \App\Models\ZktecoDeviceUser::query()->create([
            'device_sn' => 'SN-1',
            'sector_id' => 1,
            'employee_id' => 1904,
            'pin' => 1904,
            'name' => 'Existing User',
            'status' => 'active',
        ]);

        $user = User::factory()->create([
            'is_super_admin' => true,
            'is_admin' => true,
        ]);

        $this->withSession(['erp.auth.token' => 'session-erp-token']);

        Livewire::actingAs($user, 'web')
            ->test(\App\Livewire\Zkteco\RegisterUserPage::class)
            ->set('sector_id', 1)
            ->set('device_sn', 'SN-1')
            ->call('selectEmployee', 1904, 'Existing User (emp-1904)', 'Existing User')
            ->assertSee('Update on Device')
            ->assertSee('already registered on the selected device');
    }

    public function test_client_side_filter_narrows_searchinfo_results_in_combobox(): void
    {
        config([
            'erp.enabled' => true,
            'erp.base_url' => 'http://erp.test',
        ]);

        Http::fake([
            'http://erp.test/api/v1/allsectors' => Http::response([
                'data' => [['id' => 1, 'name' => 'HQ']],
            ], 200),
            'http://erp.test/api/v1/getEmployeeListSearchinfo*' => Http::response([
                'data' => [
                    ['emp_id' => 'emp-100', 'first_name' => 'Alice', 'last_name' => 'One'],
                    ['emp_id' => 'emp-102', 'first_name' => 'Bob', 'last_name' => 'Two'],
                    ['emp_id' => 'emp-200', 'first_name' => 'Saif', 'last_name' => 'Khan'],
                ],
            ], 200),
        ]);

        $user = User::factory()->create([
            'is_super_admin' => true,
            'is_admin' => true,
        ]);

        $this->withSession(['erp.auth.token' => 'session-erp-token']);

        Livewire::actingAs($user, 'web')
            ->test(\App\Livewire\Zkteco\RegisterUserPage::class)
            ->call('selectSector', 1, 'HQ')
            ->set('employee_search', 'saif')
            ->assertSet('showNewUserOption', false)
            ->set('employee_search', 'zzzz-no-match')
            ->assertSet('showNewUserOption', true);
    }

    public function test_new_user_registration_uses_next_global_pin(): void
    {
        config([
            'erp.enabled' => true,
            'erp.base_url' => 'http://erp.test',
        ]);

        Http::fake([
            'http://erp.test/api/v1/allsectors' => Http::response([
                'data' => [['id' => 1, 'name' => 'HQ']],
            ], 200),
            'http://erp.test/api/v1/getEmployeeListSearchinfo*' => Http::response(['data' => []], 200),
        ]);

        \App\Models\AttendanceDevice::query()->create([
            'device_type' => 'zkteco',
            'device_sn' => 'SN-NEW',
            'sector_id' => 1,
            'status' => 'approved',
        ]);

        \App\Models\ZktecoDeviceUser::query()->delete();
        \App\Models\ZktecoDeviceUser::query()->create([
            'device_sn' => 'SN-OTHER',
            'sector_id' => 1,
            'employee_id' => 5000,
            'pin' => 5000,
            'name' => 'Existing Max',
            'status' => 'active',
        ]);

        $user = User::factory()->create([
            'is_super_admin' => true,
            'is_admin' => true,
        ]);

        $this->withSession(['erp.auth.token' => 'session-erp-token']);

        Livewire::actingAs($user, 'web')
            ->test(\App\Livewire\Zkteco\RegisterUserPage::class)
            ->set('sector_id', 1)
            ->set('device_sn', 'SN-NEW')
            ->set('employee_search', 'Unknown Person')
            ->call('selectNewUser')
            ->call('register')
            ->assertSet('step', 2)
            ->assertSet('pendingPin', 5001);

        $this->assertDatabaseHas('zkteco_device_users', [
            'device_sn' => 'SN-NEW',
            'pin' => 5001,
            'name' => 'Unknown Person',
        ]);
    }

    public function test_new_user_registration_with_manual_pin(): void
    {
        config([
            'erp.enabled' => true,
            'erp.base_url' => 'http://erp.test',
        ]);

        Http::fake([
            'http://erp.test/api/v1/allsectors' => Http::response([
                'data' => [['id' => 1, 'name' => 'HQ']],
            ], 200),
            'http://erp.test/api/v1/getEmployeeListSearchinfo*' => Http::response(['data' => []], 200),
        ]);

        \App\Models\AttendanceDevice::query()->create([
            'device_type' => 'zkteco',
            'device_sn' => 'SN-MANUAL',
            'sector_id' => 1,
            'status' => 'approved',
        ]);

        $user = User::factory()->create([
            'is_super_admin' => true,
            'is_admin' => true,
        ]);

        $this->withSession(['erp.auth.token' => 'session-erp-token']);

        Livewire::actingAs($user, 'web')
            ->test(\App\Livewire\Zkteco\RegisterUserPage::class)
            ->set('sector_id', 1)
            ->set('device_sn', 'SN-MANUAL')
            ->set('employee_search', 'Guest Worker')
            ->call('selectNewUser')
            ->set('manual_pin', 7777)
            ->set('new_user_name', 'Guest Display')
            ->call('register')
            ->assertSet('pendingPin', 7777);

        $this->assertDatabaseHas('zkteco_device_users', [
            'device_sn' => 'SN-MANUAL',
            'pin' => 7777,
            'name' => 'Guest Display',
        ]);
    }

    public function test_delete_user_soft_deletes_in_database_and_queues_device_commands(): void
    {
        $deviceUser = \App\Models\ZktecoDeviceUser::query()->create([
            'device_sn' => 'VGU6251500098',
            'sector_id' => 1,
            'employee_id' => 2006,
            'pin' => 2006,
            'name' => 'Khokan Chandra Das',
            'status' => 'active',
        ]);

        $user = User::factory()->create([
            'is_super_admin' => true,
            'is_admin' => true,
        ]);

        Livewire::actingAs($user, 'web')
            ->test(\App\Livewire\Zkteco\RegisterUserPage::class)
            ->call('deleteUser', $deviceUser->id);

        $this->assertSoftDeleted('zkteco_device_users', [
            'id' => $deviceUser->id,
            'pin' => 2006,
            'status' => 'deleted',
        ]);

        $this->assertDatabaseHas('zkteco_device_commands', [
            'device_sn' => 'VGU6251500098',
            'pin' => 2006,
            'status' => 'pending',
        ]);
    }
}
