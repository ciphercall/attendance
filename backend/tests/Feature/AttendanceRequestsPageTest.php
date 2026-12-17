<?php

namespace Tests\Feature;

use App\Models\AttendanceRequest;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use App\Livewire\MachinesAttendance\AttendanceRequestsPage;
use Tests\TestCase;

class AttendanceRequestsPageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->seed(PermissionSeeder::class);
    }

    public function test_grid_presenter_enriches_row_metadata_and_page_loads(): void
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

        $request = AttendanceRequest::query()->create([
            'employee_id' => 1904,
            'sector_id' => 1,
            'device_type' => 'zkteco',
            'device_identifier' => 'SN001',
            'request_date' => '2026-06-16',
            'requested_in_time' => '2026-06-16 08:30:00',
            'requested_out_time' => '2026-06-16 17:45:00',
            'workflow_stage' => 'Requested',
            'status' => 'pending',
        ]);

        $rows = AttendanceRequest::query()->whereKey($request->id)->paginate(20);
        $this->assertCount(1, $rows->items());

        $meta = app(\App\Services\Attendance\AttendanceRequestGridPresenter::class)
            ->forRows($rows, 'session-erp-token');

        $this->assertArrayHasKey($request->id, $meta);
        $this->assertSame('Jane Doe', $meta[$request->id]['employee_name']);
        $this->assertSame('Head Office', $meta[$request->id]['sector_name']);
        $this->assertNotSame('Sector #1', $meta[$request->id]['sector_name']);
        $this->assertSame('Manager', $meta[$request->id]['designation']);
        $this->assertSame('HR', $meta[$request->id]['department']);
        $this->assertSame('08:30 / 17:45', $meta[$request->id]['requested_time']);

        $user = User::factory()->create([
            'is_super_admin' => true,
            'is_admin' => true,
        ]);
        $user->assignRole('Super Admin');

        $this->withSession(['erp.auth.token' => 'session-erp-token']);

        $this->actingAs($user)
            ->get(route('machines.attendance-requests'))
            ->assertOk()
            ->assertSee('Attendance Requests')
            ->assertSee('Sector')
            ->assertSee('Designation')
            ->assertSee('Department');
    }

    public function test_grid_presenter_shows_no_out_time_yet_when_out_is_null(): void
    {
        $request = AttendanceRequest::query()->create([
            'employee_id' => 1905,
            'sector_id' => 1,
            'device_type' => 'zkteco',
            'device_identifier' => 'SN002',
            'request_date' => '2026-06-16',
            'requested_in_time' => '2026-06-16 08:30:00',
            'requested_out_time' => null,
            'workflow_stage' => 'Requested',
            'status' => 'pending',
        ]);

        $rows = AttendanceRequest::query()->whereKey($request->id)->paginate(20);
        $meta = app(\App\Services\Attendance\AttendanceRequestGridPresenter::class)
            ->forRows($rows, null);

        $this->assertSame('08:30 / no out time yet', $meta[$request->id]['requested_time']);
    }

    public function test_attendance_requests_page_uses_service_token_when_session_token_missing(): void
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
            'device_identifier' => 'SN001',
            'request_date' => '2026-06-16',
            'requested_in_time' => '2026-06-16 08:30:00',
            'workflow_stage' => 'Requested',
            'status' => 'pending',
            'supervisor_status' => 'pending',
            'hr_status' => 'pending',
            'request_type' => 'zkteco_daily_span',
        ]);

        $user = User::factory()->create([
            'is_super_admin' => true,
            'is_admin' => true,
        ]);
        $user->assignRole('Super Admin');

        Livewire::actingAs($user)
            ->test(AttendanceRequestsPage::class)
            ->assertSee('Jane Doe')
            ->assertSee('Head Office')
            ->assertSee('Manager')
            ->assertSee('HR');
    }

    public function test_presenter_batches_erp_employee_lookups_by_sector(): void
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
                    ['emp_id' => 'emp-100', 'first_name' => 'Alice', 'last_name' => 'One', 'designation' => 'Staff', 'department' => 'Ops'],
                    ['emp_id' => 'emp-102', 'first_name' => 'Bob', 'last_name' => 'Two', 'designation' => 'Staff', 'department' => 'Ops'],
                    ['emp_id' => 'emp-200', 'first_name' => 'Carol', 'last_name' => 'Three', 'designation' => 'Lead', 'department' => 'Ops'],
                    ['emp_id' => 'emp-300', 'first_name' => 'Dan', 'last_name' => 'Four', 'designation' => 'Lead', 'department' => 'HR'],
                    ['emp_id' => 'emp-1904', 'first_name' => 'Jane', 'last_name' => 'Doe', 'designation' => 'Manager', 'department' => 'HR'],
                ],
            ], 200),
        ]);

        $requestIds = [];
        foreach ([100, 102, 200, 300, 1904] as $employeeId) {
            $requestIds[] = AttendanceRequest::query()->create([
                'employee_id' => $employeeId,
                'sector_id' => 1,
                'device_type' => 'zkteco',
                'device_identifier' => 'SN001',
                'request_date' => '2026-06-16',
                'status' => 'pending',
            ])->id;
        }

        $rows = AttendanceRequest::query()->whereIn('id', $requestIds)->paginate(20);
        $meta = app(\App\Services\Attendance\AttendanceRequestGridPresenter::class)
            ->forRows($rows, 'session-erp-token');

        $this->assertSame('Jane Doe', $meta[$requestIds[4]]['employee_name']);
        $this->assertSame('Head Office', $meta[$requestIds[4]]['sector_name']);
        $this->assertSame('Manager', $meta[$requestIds[4]]['designation']);
        $this->assertSame('HR', $meta[$requestIds[4]]['department']);
        $this->assertSame('Alice One', $meta[$requestIds[0]]['employee_name']);

        $searchInfoCalls = collect(Http::recorded())
            ->filter(fn (array $pair) => str_contains($pair[0]->url(), 'getEmployeeListSearchinfo'))
            ->count();

        $emptySearchCalls = collect(Http::recorded())
            ->filter(function (array $pair) {
                $url = $pair[0]->url();
                if (! str_contains($url, 'getEmployeeListSearchinfo')) {
                    return false;
                }

                parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

                return ! isset($query['search']) || $query['search'] === '';
            })
            ->count();

        $this->assertSame(1, $emptySearchCalls, 'Sector batch uses one unscoped sector list call per page');
        $this->assertLessThanOrEqual(3, $searchInfoCalls, 'Sector-first lookup should stay bounded per page');
    }

    public function test_presenter_falls_back_to_device_user_when_erp_misses(): void
    {
        config([
            'erp.enabled' => true,
            'erp.base_url' => 'http://erp.test',
            'erp.token' => 'service-token',
        ]);

        Http::fake([
            'http://erp.test/api/v1/getEmployeeListSearchinfo*' => Http::response(['data' => []], 200),
            'http://erp.test/api/v1/getemployeelisturl*' => Http::response(['data' => []], 200),
        ]);

        \App\Models\ZktecoDeviceUser::query()->create([
            'device_sn' => 'VGU6251500098',
            'sector_id' => 1,
            'employee_id' => 3,
            'pin' => 3,
            'name' => 'Rejaur Rahman Juwel',
            'status' => 'active',
        ]);

        $request = AttendanceRequest::query()->create([
            'employee_id' => 3,
            'sector_id' => 1,
            'device_type' => 'zkteco',
            'device_identifier' => 'VGU6251500098',
            'request_date' => '2026-06-21',
            'status' => 'pending',
        ]);

        $rows = AttendanceRequest::query()->whereKey($request->id)->paginate(20);
        $meta = app(\App\Services\Attendance\AttendanceRequestGridPresenter::class)
            ->forRows($rows, 'session-erp-token');

        $this->assertSame('Rejaur Rahman Juwel', $meta[$request->id]['employee_name']);
        $this->assertSame('—', $meta[$request->id]['designation']);
        $this->assertSame('—', $meta[$request->id]['department']);
    }

    public function test_presenter_enriches_metadata_by_employee_name_when_pin_lookup_misses(): void
    {
        config([
            'erp.enabled' => true,
            'erp.base_url' => 'http://erp.test',
            'erp.token' => 'service-token',
        ]);

        Http::fake([
            'http://erp.test/api/v1/getEmployeeListSearchinfo*' => function ($request) {
                parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
                $search = (string) ($query['search'] ?? '');

                if ($search !== '') {
                    return Http::response(['data' => []], 200);
                }

                return Http::response([
                    'data' => [
                        [
                            'emp_id' => 'emp-1523',
                            'first_name' => 'Rejaur',
                            'last_name' => 'Rahman Juwel',
                            'designation' => 'Officer',
                            'department' => 'HR & Admin',
                        ],
                    ],
                ], 200);
            },
            'http://erp.test/api/v1/getemployeelisturl*' => Http::response(['data' => []], 200),
        ]);

        \App\Models\ZktecoDeviceUser::query()->create([
            'device_sn' => 'VGU6251500098',
            'sector_id' => 1,
            'employee_id' => 3,
            'pin' => 3,
            'name' => 'Rejaur Rahman Juwel',
            'status' => 'active',
        ]);

        $request = AttendanceRequest::query()->create([
            'employee_id' => 3,
            'sector_id' => 1,
            'device_type' => 'zkteco',
            'device_identifier' => 'VGU6251500098',
            'request_date' => '2026-06-21',
            'status' => 'pending',
        ]);

        $rows = AttendanceRequest::query()->whereKey($request->id)->paginate(20);
        $meta = app(\App\Services\Attendance\AttendanceRequestGridPresenter::class)
            ->forRows($rows, 'session-erp-token');

        $this->assertSame('Rejaur Rahman Juwel', $meta[$request->id]['employee_name']);
        $this->assertSame('Officer', $meta[$request->id]['designation']);
        $this->assertSame('HR & Admin', $meta[$request->id]['department']);
    }

    public function test_presenter_enriches_metadata_when_name_exists_but_designation_missing(): void
    {
        config([
            'erp.enabled' => true,
            'erp.base_url' => 'http://erp.test',
            'erp.token' => 'service-token',
        ]);

        Cache::put('erp.employee_profile_partial.2', [
            'name' => 'Sirajul Islam',
            'designation' => null,
            'department' => null,
        ], 3600);

        Http::fake([
            'http://erp.test/api/v1/getEmployeeListSearchinfo*' => Http::response([
                'data' => [
                    [
                        'emp_id' => 'emp-101',
                        'first_name' => 'Sirajul',
                        'last_name' => 'Islam',
                        'designation' => 'Officer',
                        'department' => 'Production',
                    ],
                ],
            ], 200),
            'http://erp.test/api/v1/getemployeelisturl*' => Http::response(['data' => []], 200),
        ]);

        $request = AttendanceRequest::query()->create([
            'employee_id' => 2,
            'sector_id' => 1,
            'device_type' => 'zkteco',
            'device_identifier' => 'SN-META-2',
            'request_date' => '2026-08-04',
            'status' => 'pending',
        ]);

        $rows = AttendanceRequest::query()->whereKey($request->id)->paginate(20);
        $meta = app(\App\Services\Attendance\AttendanceRequestGridPresenter::class)
            ->forRows($rows, 'session-erp-token');

        $this->assertSame('Sirajul Islam', $meta[$request->id]['employee_name']);
        $this->assertSame('Officer', $meta[$request->id]['designation']);
        $this->assertSame('Production', $meta[$request->id]['department']);
    }

    public function test_presenter_skips_ambiguous_name_metadata_enrichment(): void
    {
        config([
            'erp.enabled' => true,
            'erp.base_url' => 'http://erp.test',
            'erp.token' => 'service-token',
        ]);

        Http::fake([
            'http://erp.test/api/v1/getEmployeeListSearchinfo*' => Http::response([
                'data' => [
                    ['emp_id' => 'emp-100', 'first_name' => 'John', 'last_name' => 'Smith', 'designation' => 'Staff', 'department' => 'Ops'],
                    ['emp_id' => 'emp-200', 'first_name' => 'John', 'last_name' => 'Smith', 'designation' => 'Lead', 'department' => 'HR'],
                ],
            ], 200),
            'http://erp.test/api/v1/getemployeelisturl*' => Http::response(['data' => []], 200),
        ]);

        \App\Models\ZktecoDeviceUser::query()->create([
            'device_sn' => 'SN001',
            'sector_id' => 1,
            'employee_id' => 7,
            'pin' => 7,
            'name' => 'John Smith',
            'status' => 'active',
        ]);

        $request = AttendanceRequest::query()->create([
            'employee_id' => 7,
            'sector_id' => 1,
            'device_type' => 'zkteco',
            'device_identifier' => 'SN001',
            'request_date' => '2026-06-21',
            'status' => 'pending',
        ]);

        $rows = AttendanceRequest::query()->whereKey($request->id)->paginate(20);
        $meta = app(\App\Services\Attendance\AttendanceRequestGridPresenter::class)
            ->forRows($rows, 'session-erp-token');

        $this->assertSame('John Smith', $meta[$request->id]['employee_name']);
        $this->assertSame('—', $meta[$request->id]['designation']);
        $this->assertSame('—', $meta[$request->id]['department']);
    }

    public function test_presenter_prefers_erp_profile_over_device_user_name(): void
    {
        config([
            'erp.enabled' => true,
            'erp.base_url' => 'http://erp.test',
            'erp.token' => 'service-token',
        ]);

        Http::fake([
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

        \App\Models\ZktecoDeviceUser::query()->create([
            'device_sn' => 'SN001',
            'sector_id' => 1,
            'employee_id' => 1904,
            'pin' => 1904,
            'name' => 'Device Sync Name',
            'status' => 'active',
        ]);

        $request = AttendanceRequest::query()->create([
            'employee_id' => 1904,
            'sector_id' => 1,
            'device_type' => 'zkteco',
            'device_identifier' => 'SN001',
            'request_date' => '2026-06-16',
            'status' => 'pending',
        ]);

        $rows = AttendanceRequest::query()->whereKey($request->id)->paginate(20);
        $meta = app(\App\Services\Attendance\AttendanceRequestGridPresenter::class)
            ->forRows($rows, 'session-erp-token');

        $this->assertSame('Jane Doe', $meta[$request->id]['employee_name']);
        $this->assertSame('Manager', $meta[$request->id]['designation']);
        $this->assertSame('HR', $meta[$request->id]['department']);
    }

    public function test_presenter_shows_designation_for_low_pin_row(): void
    {
        config([
            'erp.enabled' => true,
            'erp.base_url' => 'http://erp.test',
            'erp.token' => 'service-token',
        ]);

        Http::fake([
            'http://erp.test/api/v1/allsectors' => Http::response([
                'data' => [['id' => 1, 'name' => 'Head Office']],
            ], 200),
            'http://erp.test/api/v1/getEmployeeListSearchinfo*' => function ($request) {
                parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
                $search = (string) ($query['search'] ?? '');

                if ($search === '23') {
                    return Http::response([
                        'data' => [
                            ['emp_id' => 'emp-1823', 'first_name' => 'Other', 'last_name' => 'Person', 'designation' => 'Staff', 'department' => 'Ops'],
                        ],
                    ], 200);
                }

                return Http::response([
                    'data' => [
                        ['emp_id' => 'emp-23', 'first_name' => 'Joynal', 'last_name' => 'Abedin', 'designation' => 'Officer', 'department' => 'HR & Admin'],
                    ],
                ], 200);
            },
        ]);

        $request = AttendanceRequest::query()->create([
            'employee_id' => 23,
            'sector_id' => 1,
            'device_type' => 'zkteco',
            'device_identifier' => 'SN001',
            'request_date' => '2026-06-16',
            'status' => 'pending',
        ]);

        $rows = AttendanceRequest::query()->whereKey($request->id)->paginate(20);
        $meta = app(\App\Services\Attendance\AttendanceRequestGridPresenter::class)
            ->forRows($rows, 'session-erp-token');

        $this->assertSame('Joynal Abedin', $meta[$request->id]['employee_name']);
        $this->assertSame('Officer', $meta[$request->id]['designation']);
        $this->assertSame('HR & Admin', $meta[$request->id]['department']);
    }

    public function test_presenter_uses_cache_on_second_for_rows_call(): void
    {
        config([
            'erp.enabled' => true,
            'erp.base_url' => 'http://erp.test',
            'erp.token' => 'service-token',
            'erp.cache_ttl' => 300,
        ]);

        Http::fake([
            'http://erp.test/api/v1/allsectors' => Http::response([
                'data' => [['id' => 1, 'name' => 'Head Office']],
            ], 200),
            'http://erp.test/api/v1/getEmployeeListSearchinfo*' => Http::response([
                'data' => [
                    ['emp_id' => 'emp-1904', 'first_name' => 'Jane', 'last_name' => 'Doe', 'designation' => 'Manager', 'department' => 'HR'],
                ],
            ], 200),
        ]);

        $request = AttendanceRequest::query()->create([
            'employee_id' => 1904,
            'sector_id' => 1,
            'device_type' => 'zkteco',
            'request_date' => '2026-06-16',
            'status' => 'pending',
        ]);

        $rows = AttendanceRequest::query()->whereKey($request->id)->paginate(20);
        $presenter = app(\App\Services\Attendance\AttendanceRequestGridPresenter::class);

        $presenter->forRows($rows, 'session-erp-token');
        Http::preventStrayRequests();

        $meta = $presenter->forRows($rows, 'session-erp-token');

        $this->assertSame('Jane Doe', $meta[$request->id]['employee_name']);
    }

    public function test_null_sector_rows_use_targeted_search_without_empty_term(): void
    {
        config([
            'erp.enabled' => true,
            'erp.base_url' => 'http://erp.test',
            'erp.token' => 'service-token',
        ]);

        Http::fake([
            'http://erp.test/api/v1/getEmployeeListSearch*' => Http::response([
                'data' => [
                    ['id' => 100, 'name' => 'Worker One', 'designation' => 'Staff', 'department' => 'Field'],
                    ['id' => 102, 'name' => 'Worker Two', 'designation' => 'Staff', 'department' => 'Field'],
                ],
            ], 200),
        ]);

        $ids = [];
        foreach ([100, 102] as $employeeId) {
            $ids[] = AttendanceRequest::query()->create([
                'employee_id' => $employeeId,
                'sector_id' => null,
                'device_type' => 'zkteco',
                'request_date' => '2026-06-16',
                'status' => 'pending',
            ])->id;
        }

        $rows = AttendanceRequest::query()->whereIn('id', $ids)->paginate(20);
        $meta = app(\App\Services\Attendance\AttendanceRequestGridPresenter::class)
            ->forRows($rows, 'session-erp-token');

        $this->assertSame('Worker One', $meta[$ids[0]]['employee_name']);
        $this->assertSame('Worker Two', $meta[$ids[1]]['employee_name']);

        $emptySearchCalls = collect(Http::recorded())
            ->filter(function (array $pair) {
                $url = $pair[0]->url();
                if (! str_contains($url, 'getEmployeeListSearch')) {
                    return false;
                }

                parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

                return ! isset($query['search']) || $query['search'] === '';
            })
            ->count();

        $this->assertSame(0, $emptySearchCalls);
        $this->assertLessThanOrEqual(5, count(Http::recorded()));
    }

    public function test_acl_scopes_rows_for_non_privileged_user(): void
    {
        config(['erp.enabled' => false]);

        AttendanceRequest::query()->create([
            'employee_id' => 100,
            'sector_id' => 5,
            'device_type' => 'android',
            'request_date' => '2026-06-16',
            'status' => 'pending',
        ]);

        AttendanceRequest::query()->create([
            'employee_id' => 200,
            'sector_id' => 99,
            'device_type' => 'android',
            'request_date' => '2026-06-16',
            'status' => 'pending',
        ]);

        $user = User::factory()->create();
        $user->givePermissionTo('attendance.requests.view');
        $user->managedSectors()->create(['sector_id' => 5]);

        Livewire::actingAs($user, 'web')
            ->test(AttendanceRequestsPage::class)
            ->assertSee('100')
            ->assertDontSee('200');
    }

    public function test_apply_filters_by_employee_id_and_status(): void
    {
        config(['erp.enabled' => false]);

        AttendanceRequest::query()->create([
            'employee_id' => 100,
            'sector_id' => 1,
            'device_type' => 'android',
            'request_date' => '2026-06-16',
            'status' => 'pending',
        ]);

        AttendanceRequest::query()->create([
            'employee_id' => 100,
            'sector_id' => 1,
            'device_type' => 'android',
            'request_date' => '2026-06-17',
            'status' => 'approved',
        ]);

        AttendanceRequest::query()->create([
            'employee_id' => 200,
            'sector_id' => 1,
            'device_type' => 'android',
            'request_date' => '2026-06-16',
            'status' => 'pending',
        ]);

        $user = User::factory()->create(['is_super_admin' => true, 'is_admin' => true]);
        $user->assignRole('Super Admin');

        Livewire::actingAs($user, 'web')
            ->test(AttendanceRequestsPage::class)
            ->set('filter_employee_id_input', '100')
            ->set('filter_status', 'pending')
            ->call('applyFilters')
            ->assertSee('100')
            ->assertDontSee('200');
    }

    public function test_apply_filters_by_sector_and_date_range(): void
    {
        config(['erp.enabled' => false]);

        AttendanceRequest::query()->create([
            'employee_id' => 100,
            'sector_id' => 5,
            'device_type' => 'android',
            'request_date' => '2026-06-10',
            'status' => 'pending',
        ]);

        AttendanceRequest::query()->create([
            'employee_id' => 101,
            'sector_id' => 5,
            'device_type' => 'android',
            'request_date' => '2026-06-20',
            'status' => 'pending',
        ]);

        AttendanceRequest::query()->create([
            'employee_id' => 102,
            'sector_id' => 9,
            'device_type' => 'android',
            'request_date' => '2026-06-12',
            'status' => 'pending',
        ]);

        $user = User::factory()->create(['is_super_admin' => true, 'is_admin' => true]);
        $user->assignRole('Super Admin');

        Livewire::actingAs($user, 'web')
            ->test(AttendanceRequestsPage::class)
            ->set('filter_sector_id', 5)
            ->set('filter_date_from', '2026-06-01')
            ->set('filter_date_to', '2026-06-15')
            ->call('applyFilters')
            ->assertSee('100')
            ->assertDontSee('101')
            ->assertDontSee('102');
    }

    public function test_apply_filters_by_designation_via_erp(): void
    {
        config([
            'erp.enabled' => true,
            'erp.base_url' => 'http://erp.test',
            'erp.token' => 'service-token',
        ]);

        Http::fake([
            'http://erp.test/api/v1/allsectors' => Http::response([
                'data' => [['id' => 1, 'name' => 'Head Office']],
            ], 200),
            'http://erp.test/api/v1/getEmployeeListSearchinfo*' => Http::response([
                'data' => [
                    ['emp_id' => 'emp-100', 'first_name' => 'Alice', 'last_name' => 'One', 'designation' => 'Manager', 'department' => 'HR'],
                    ['emp_id' => 'emp-200', 'first_name' => 'Bob', 'last_name' => 'Two', 'designation' => 'Staff', 'department' => 'Ops'],
                ],
            ], 200),
        ]);

        AttendanceRequest::query()->create([
            'employee_id' => 100,
            'sector_id' => 1,
            'device_type' => 'zkteco',
            'request_date' => '2026-06-16',
            'status' => 'pending',
        ]);

        AttendanceRequest::query()->create([
            'employee_id' => 200,
            'sector_id' => 1,
            'device_type' => 'zkteco',
            'request_date' => '2026-06-16',
            'status' => 'pending',
        ]);

        $user = User::factory()->create(['is_super_admin' => true, 'is_admin' => true]);
        $user->assignRole('Super Admin');

        $this->withSession(['erp.auth.token' => 'session-erp-token']);

        Livewire::actingAs($user, 'web')
            ->test(AttendanceRequestsPage::class)
            ->set('filter_sector_id', 1)
            ->set('filter_designation', 'manager')
            ->call('applyFilters')
            ->assertSet('appliedFilters.designation', 'manager')
            ->assertSee('>100</td>', false)
            ->assertDontSee('>200</td>', false);
    }

    public function test_clear_filters_restores_full_list(): void
    {
        config(['erp.enabled' => false]);

        $isolatedDate = '2026-01-15';

        AttendanceRequest::query()->create([
            'employee_id' => 100,
            'sector_id' => 1,
            'device_type' => 'android',
            'request_date' => $isolatedDate,
            'status' => 'pending',
        ]);

        AttendanceRequest::query()->create([
            'employee_id' => 200,
            'sector_id' => 1,
            'device_type' => 'android',
            'request_date' => $isolatedDate,
            'status' => 'pending',
        ]);

        $user = User::factory()->create(['is_super_admin' => true, 'is_admin' => true]);
        $user->assignRole('Super Admin');

        Livewire::actingAs($user, 'web')
            ->test(AttendanceRequestsPage::class)
            ->set('filter_date_from', $isolatedDate)
            ->set('filter_date_to', $isolatedDate)
            ->set('filter_employee_id_input', '100')
            ->call('applyFilters')
            ->assertSet('appliedFilters.employee_id', 100)
            ->assertSee('Employee #100', false)
            ->assertDontSee('Employee #200', false)
            ->call('clearFilters')
            ->assertSet('appliedFilters', [])
            ->set('filter_date_from', $isolatedDate)
            ->set('filter_date_to', $isolatedDate)
            ->call('applyFilters')
            ->assertSee('Employee #100', false)
            ->assertSee('Employee #200', false);
    }

    public function test_sector_change_clears_selected_employee(): void
    {
        config(['erp.enabled' => false]);

        $user = User::factory()->create(['is_super_admin' => true, 'is_admin' => true]);
        $user->assignRole('Super Admin');

        Livewire::actingAs($user, 'web')
            ->test(AttendanceRequestsPage::class)
            ->set('filter_sector_id', 1)
            ->set('filter_employee_id', 100)
            ->set('filter_employee_search', 'Alice One')
            ->set('filter_employee_label', 'Alice One (emp-100)')
            ->set('filter_employee_id_input', '100')
            ->call('selectFilterSector', 2, 'Branch Office')
            ->assertSet('filter_employee_id', 0)
            ->assertSet('filter_employee_search', '')
            ->assertSet('filter_employee_label', '')
            ->assertSet('filter_employee_id_input', '');
    }

    public function test_employee_search_works_without_sector_selected(): void
    {
        config([
            'erp.enabled' => true,
            'erp.base_url' => 'http://erp.test',
            'erp.token' => 'service-token',
        ]);

        Http::fake([
            'http://erp.test/api/v1/allsectors' => Http::response([
                'data' => [['id' => 1, 'name' => 'Head Office']],
            ], 200),
            'http://erp.test/api/v1/getEmployeeListSearch*' => Http::response([
                'data' => [
                    ['id' => 100, 'name' => 'Alice One', 'designation' => 'Manager', 'department' => 'HR'],
                ],
            ], 200),
        ]);

        $user = User::factory()->create(['is_super_admin' => true, 'is_admin' => true]);
        $user->assignRole('Super Admin');

        $this->withSession(['erp.auth.token' => 'session-erp-token']);

        Livewire::actingAs($user, 'web')
            ->test(AttendanceRequestsPage::class)
            ->assertSet('filter_sector_id', 0)
            ->call('ensureFilterEmployeeOptions')
            ->assertSee('Alice One');
    }

    public function test_employee_select_auto_fills_designation_and_department(): void
    {
        config([
            'erp.enabled' => true,
            'erp.base_url' => 'http://erp.test',
            'erp.token' => 'service-token',
        ]);

        Http::fake([
            'http://erp.test/api/v1/allsectors' => Http::response([
                'data' => [['id' => 1, 'name' => 'Head Office']],
            ], 200),
            'http://erp.test/api/v1/getEmployeeListSearchinfo*' => Http::response([
                'data' => [
                    ['emp_id' => 'emp-100', 'first_name' => 'Alice', 'last_name' => 'One', 'designation' => 'Senior Manager', 'department' => 'HR'],
                ],
            ], 200),
        ]);

        $user = User::factory()->create(['is_super_admin' => true, 'is_admin' => true]);
        $user->assignRole('Super Admin');

        $this->withSession(['erp.auth.token' => 'session-erp-token']);

        Livewire::actingAs($user, 'web')
            ->test(AttendanceRequestsPage::class)
            ->call('ensureFilterEmployeeOptions')
            ->call('selectFilterEmployee', 100, 'Alice One (emp-100)', 'Senior Manager', 'HR')
            ->assertSet('filter_designation', 'Senior Manager')
            ->assertSet('filter_department', 'HR')
            ->assertSee('Senior Manager', false)
            ->assertSee('HR', false);
    }

    public function test_employee_select_falls_back_to_erp_lookup_when_row_metadata_missing(): void
    {
        config([
            'erp.enabled' => true,
            'erp.base_url' => 'http://erp.test',
            'erp.token' => 'service-token',
        ]);

        Http::fake([
            'http://erp.test/api/v1/allsectors' => Http::response([
                'data' => [['id' => 1, 'name' => 'Head Office']],
            ], 200),
            'http://erp.test/api/v1/getEmployeeListSearchinfo*' => Http::response([
                'data' => [
                    ['emp_id' => 'emp-100', 'first_name' => 'Alice', 'last_name' => 'One'],
                ],
            ], 200),
            'http://erp.test/api/v1/getEmployeeListSearch*' => Http::response([
                'data' => [
                    ['id' => 100, 'name' => 'Alice One', 'designation' => 'Senior Manager', 'department' => 'HR'],
                ],
            ], 200),
        ]);

        $user = User::factory()->create(['is_super_admin' => true, 'is_admin' => true]);
        $user->assignRole('Super Admin');

        $this->withSession(['erp.auth.token' => 'session-erp-token']);

        Livewire::actingAs($user, 'web')
            ->test(AttendanceRequestsPage::class)
            ->set('filter_sector_id', 1)
            ->call('selectFilterEmployee', 100, 'Alice One (emp-100)', '', '')
            ->assertSet('filter_designation', 'Senior Manager')
            ->assertSet('filter_department', 'HR')
            ->assertSee('Senior Manager', false)
            ->assertSee('HR', false);
    }

    public function test_ensure_filter_employee_options_loads_sector_scoped_list_on_open(): void
    {
        config([
            'erp.enabled' => true,
            'erp.base_url' => 'http://erp.test',
            'erp.token' => 'service-token',
        ]);

        Http::fake([
            'http://erp.test/api/v1/allsectors' => Http::response([
                'data' => [['id' => 1, 'name' => 'Head Office']],
            ], 200),
            'http://erp.test/api/v1/getEmployeeListSearchinfo*' => Http::response([
                'data' => [
                    ['emp_id' => 'emp-100', 'first_name' => 'Alice', 'last_name' => 'One', 'designation' => 'Senior Manager', 'department' => 'HR'],
                    ['emp_id' => 'emp-200', 'first_name' => 'Bob', 'last_name' => 'Two', 'designation' => 'Operator', 'department' => 'Ops'],
                ],
            ], 200),
        ]);

        $user = User::factory()->create(['is_super_admin' => true, 'is_admin' => true]);
        $user->assignRole('Super Admin');

        $this->withSession(['erp.auth.token' => 'session-erp-token']);

        Livewire::actingAs($user, 'web')
            ->test(AttendanceRequestsPage::class)
            ->set('filter_sector_id', 1)
            ->call('ensureFilterEmployeeOptions')
            ->assertCount('filterEmployeeOptions', 2)
            ->assertCount('filterDesignationOptions', 2)
            ->assertCount('filterDepartmentOptions', 2);
    }

    public function test_designation_combobox_select_and_clear(): void
    {
        config([
            'erp.enabled' => true,
            'erp.base_url' => 'http://erp.test',
            'erp.token' => 'service-token',
        ]);

        Http::fake([
            'http://erp.test/api/v1/allsectors' => Http::response([
                'data' => [['id' => 1, 'name' => 'Head Office']],
            ], 200),
            'http://erp.test/api/v1/getEmployeeListSearchinfo*' => Http::response([
                'data' => [
                    ['emp_id' => 'emp-100', 'first_name' => 'Alice', 'last_name' => 'One', 'designation' => 'Senior Manager', 'department' => 'HR'],
                ],
            ], 200),
        ]);

        AttendanceRequest::query()->create([
            'employee_id' => 100,
            'sector_id' => 1,
            'device_type' => 'zkteco',
            'request_date' => '2026-06-16',
            'status' => 'pending',
        ]);

        AttendanceRequest::query()->create([
            'employee_id' => 200,
            'sector_id' => 1,
            'device_type' => 'zkteco',
            'request_date' => '2026-06-16',
            'status' => 'pending',
        ]);

        $user = User::factory()->create(['is_super_admin' => true, 'is_admin' => true]);
        $user->assignRole('Super Admin');

        $this->withSession(['erp.auth.token' => 'session-erp-token']);

        Livewire::actingAs($user, 'web')
            ->test(AttendanceRequestsPage::class)
            ->set('filter_sector_id', 1)
            ->call('ensureFilterMetadataOptions')
            ->set('filter_designation', 'Senior Manager')
            ->call('applyFilters')
            ->assertSee('>100</td>', false)
            ->assertDontSee('>200</td>', false)
            ->call('clearFilterDesignation')
            ->assertSet('filter_designation', '');
    }

    public function test_department_combobox_clear_resets_draft_value(): void
    {
        config(['erp.enabled' => false]);

        $user = User::factory()->create(['is_super_admin' => true, 'is_admin' => true]);
        $user->assignRole('Super Admin');

        Livewire::actingAs($user, 'web')
            ->test(AttendanceRequestsPage::class)
            ->set('filter_department', 'Human Resources')
            ->call('clearFilterDepartment')
            ->assertSet('filter_department', '');
    }

    public function test_grid_presenter_resolves_pin_at_most_once_and_short_circuits_named_profiles(): void
    {
        config([
            'erp.enabled' => true,
            'erp.base_url' => 'http://erp.test',
            'erp.token' => 'service-token',
            'erp.ui_timeout' => 5,
            'erp.negative_cache_ttl' => 120,
        ]);

        Http::fake([
            'http://erp.test/api/v1/allsectors' => Http::response([
                'data' => [['id' => 1, 'name' => 'Head Office']],
            ], 200),
            'http://erp.test/api/v1/getEmployeeListSearchinfo*' => Http::response(['data' => []], 200),
            'http://erp.test/api/v1/getEmployeeListSearch*' => Http::response(['data' => []], 200),
            'http://erp.test/api/v1/getemployeelisturl' => Http::response(['data' => []], 200),
            'http://erp.test/api/v1/integration/zkteco/resolve-pin/4401' => Http::response([
                'data' => [
                    'employeeId' => 901,
                    'emp_id' => 'emp-4401',
                    'name' => 'Pin User',
                    'designation' => null,
                    'department' => null,
                    'sectorId' => 1,
                ],
            ], 200),
        ]);

        $request = AttendanceRequest::query()->create([
            'employee_id' => 4401,
            'sector_id' => 1,
            'device_type' => 'zkteco',
            'device_identifier' => 'SN4401',
            'request_date' => '2026-06-16',
            'requested_in_time' => '2026-06-16 08:30:00',
            'requested_out_time' => '2026-06-16 17:45:00',
            'workflow_stage' => 'Requested',
            'status' => 'pending',
        ]);

        $rows = AttendanceRequest::query()->whereKey($request->id)->paginate(20);
        $meta = app(\App\Services\Attendance\AttendanceRequestGridPresenter::class)
            ->forRows($rows, 'session-erp-token');

        $this->assertSame('Pin User', $meta[$request->id]['employee_name']);
        $this->assertSame('—', $meta[$request->id]['designation']);

        $resolveCalls = collect(Http::recorded())
            ->filter(fn ($pair) => str_contains((string) $pair[0]->url(), '/integration/zkteco/resolve-pin/4401'))
            ->count();

        $this->assertSame(1, $resolveCalls);

        // Second render should use the cached pin profile (no extra resolve-pin call).
        app(\App\Services\Attendance\AttendanceRequestGridPresenter::class)->forRows($rows, 'session-erp-token');

        $resolveCallsAfter = collect(Http::recorded())
            ->filter(fn ($pair) => str_contains((string) $pair[0]->url(), '/integration/zkteco/resolve-pin/4401'))
            ->count();

        $this->assertSame(1, $resolveCallsAfter);
    }
}
