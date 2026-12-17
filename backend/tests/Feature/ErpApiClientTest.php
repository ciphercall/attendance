<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\UserManagesSector;
use App\Services\Erp\ErpApiClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ErpApiClientTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    private function enableErpBridge(): void
    {
        config([
            'erp.enabled' => true,
            'erp.base_url' => 'http://erp.test',
            'erp.token' => 'test-token',
            'erp.cache_ttl' => 60,
        ]);
    }

    public function test_sector_list_is_fetched_from_erp_api(): void
    {
        $this->enableErpBridge();

        Http::fake([
            'http://erp.test/api/v1/getsectorlisturl' => Http::response([
                'data' => [
                    ['id' => 10, 'name' => 'HQ'],
                    ['id' => 20, 'name' => 'Plant'],
                ],
            ], 200),
        ]);

        $sectors = app(ErpApiClient::class)->getSectorList();

        $this->assertCount(2, $sectors);
        $this->assertSame(10, $sectors->first()['id']);
        $this->assertSame('HQ', $sectors->first()['name']);
    }

    public function test_approved_sectors_are_fetched_from_erp_api(): void
    {
        $this->enableErpBridge();

        Http::fake([
            'http://erp.test/api/v1/allsectors' => Http::response([
                'data' => [
                    ['id' => 1, 'name' => 'Farm A', 'isFarm' => 1],
                ],
            ], 200),
        ]);

        $sectors = app(ErpApiClient::class)->getApprovedSectors();

        $this->assertCount(1, $sectors);
        $this->assertSame(1, $sectors->first()['id']);
        $this->assertSame('Farm A', $sectors->first()['name']);
    }

    public function test_approved_sectors_ignore_corrupt_cache_and_refetch(): void
    {
        $this->enableErpBridge();
        Cache::put('erp.sectors.approved', 'corrupt-cache-value', 60);

        Http::fake([
            'http://erp.test/api/v1/allsectors' => Http::response([
                'data' => [
                    ['id' => 5, 'name' => 'Recovered Sector'],
                ],
            ], 200),
        ]);

        $sectors = app(ErpApiClient::class)->getApprovedSectors();

        $this->assertInstanceOf(\Illuminate\Support\Collection::class, $sectors);
        $this->assertCount(1, $sectors);
        $this->assertSame(5, $sectors->first()['id']);
        $this->assertSame('Recovered Sector', $sectors->first()['name']);
    }

    public function test_approved_sectors_can_be_fetched_with_session_token(): void
    {
        $this->enableErpBridge();

        Http::fake([
            'http://erp.test/api/v1/allsectors' => Http::response([
                'data' => [
                    ['id' => 101, 'name' => 'Sector One'],
                ],
            ], 200),
        ]);

        $sectors = app(ErpApiClient::class)->getApprovedSectorsWithToken('session-token-abc');

        $this->assertCount(1, $sectors);
        $this->assertSame(101, $sectors->first()['id']);
        $this->assertSame('Sector One', $sectors->first()['name']);
    }

    public function test_sector_exists_uses_token_scoped_sector_list_when_token_is_provided(): void
    {
        $this->enableErpBridge();

        Http::fake([
            'http://erp.test/api/v1/allsectors' => Http::response([
                'data' => [
                    ['id' => 7, 'name' => 'Scoped Sector'],
                ],
            ], 200),
        ]);

        $this->assertTrue(app(ErpApiClient::class)->sectorExists(7, 'session-token-abc'));
        $this->assertFalse(app(ErpApiClient::class)->sectorExists(99, 'session-token-abc'));
    }

    public function test_employee_search_uses_get_employee_list_searchinfo_endpoint(): void
    {
        $this->enableErpBridge();

        Http::fake([
            'http://erp.test/api/v1/getEmployeeListSearchinfo*' => Http::response([
                'data' => [
                    [
                        'emp_id' => 'emp-1904',
                        'first_name' => 'Parsed',
                        'last_name' => 'Pin',
                        'designation' => 'GM',
                    ],
                ],
            ], 200),
        ]);

        $client = app(ErpApiClient::class);
        $employees = $client->searchEmployeesWithToken('session-token', '', 1, 10);

        $this->assertCount(1, $employees);
        $this->assertSame(1904, $employees->first()['id']);
        $this->assertSame('Parsed Pin', $employees->first()['name']);
        $this->assertSame('emp-1904', $employees->first()['emp_code']);
        $this->assertSame('searchinfo', $client->lastEmployeeSearchSource());
    }

    public function test_searchinfo_response_is_client_filtered_when_term_provided(): void
    {
        $this->enableErpBridge();

        Http::fake([
            'http://erp.test/api/v1/getEmployeeListSearchinfo*' => Http::response([
                'data' => [
                    ['emp_id' => 'emp-100', 'first_name' => 'Alice', 'last_name' => 'One'],
                    ['emp_id' => 'emp-102', 'first_name' => 'Bob', 'last_name' => 'Two'],
                    ['emp_id' => 'emp-200', 'first_name' => 'Saif', 'last_name' => 'Khan', 'department' => 'Ops'],
                ],
            ], 200),
        ]);

        $employees = app(ErpApiClient::class)->searchEmployeesWithToken('session-token', 'saif', 1, 50);

        $this->assertCount(1, $employees);
        $this->assertSame('Saif Khan', $employees->first()['name']);
    }

    public function test_parse_emp_id_pin_extracts_numeric_suffix(): void
    {
        $this->assertSame(1904, ErpApiClient::parseEmpIdPin('emp-1904'));
        $this->assertSame(100, ErpApiClient::parseEmpIdPin('emp-100'));
        $this->assertSame(0, ErpApiClient::parseEmpIdPin(''));
    }

    public function test_approved_directory_is_read_from_the_employee_facility_list(): void
    {
        $this->enableErpBridge();

        Http::fake([
            'http://erp.test/api/v1/empfacility*' => Http::response([
                'data' => [
                    [
                        'employeeId' => 94,
                        'employeeIdString' => 'emp-193',
                        'employeeName' => 'Abu Hanif (emp-193)',
                        'sector' => ['id' => 3, 'name' => 'Farm A'],
                        'department' => ['id' => 1, 'name' => 'Production'],
                        'designation' => ['id' => 2, 'name' => 'Supervisor'],
                        'status' => 'approved',
                    ],
                    // A facility row whose employee was deleted: no id, skipped.
                    ['employeeId' => null, 'employeeName' => null],
                ],
                'meta' => ['current_page' => 1, 'last_page' => 1, 'per_page' => 1000, 'total' => 1],
            ], 200),
        ]);

        $directory = app(ErpApiClient::class)->fetchApprovedEmployeeDirectory();

        $this->assertCount(1, $directory);
        $this->assertSame(94, $directory->first()['erp_employee_id']);
        $this->assertSame('emp-193', $directory->first()['emp_id']);
        $this->assertSame('Abu Hanif', $directory->first()['name']);
        $this->assertSame(94, $directory->first()['pin']);
        $this->assertSame(3, $directory->first()['sector_id']);
        $this->assertSame('Production', $directory->first()['department']);
        $this->assertSame('Supervisor', $directory->first()['designation']);

        Http::assertSent(fn ($request): bool => str_contains($request->url(), '/api/v1/empfacility')
            && str_contains($request->url(), 'status=approved'));
    }

    public function test_approved_directory_follows_every_facility_page(): void
    {
        $this->enableErpBridge();

        Http::fake([
            'http://erp.test/api/v1/empfacility*' => function ($request) {
                parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
                $page = (int) ($query['page'] ?? 1);

                return Http::response([
                    'data' => [[
                        'employeeId' => $page,
                        'employeeIdString' => 'emp-'.$page,
                        'employeeName' => 'Employee '.$page.' (emp-'.$page.')',
                        'sector' => ['id' => 1, 'name' => 'HQ'],
                    ]],
                    'meta' => ['current_page' => $page, 'last_page' => 2, 'per_page' => 1000, 'total' => 2],
                ], 200);
            },
        ]);

        $directory = app(ErpApiClient::class)->fetchApprovedEmployeeDirectory();

        $this->assertSame([1, 2], $directory->pluck('erp_employee_id')->all());
    }

    public function test_employee_search_uses_get_employee_list_search_endpoint(): void
    {
        $this->enableErpBridge();

        Http::fake([
            'http://erp.test/api/v1/getEmployeeListSearchinfo*' => Http::response([], 404),
            'http://erp.test/api/v1/getEmployeeListSearch*' => Http::response([
                'data' => [
                    ['id' => 42, 'name' => 'Jane Doe', 'emp_code' => 'emp-042'],
                ],
            ], 200),
        ]);

        $client = app(ErpApiClient::class);
        $employees = $client->searchEmployeesWithToken('session-token', 'jane', 1, 10);

        $this->assertCount(1, $employees);
        $this->assertSame(42, $employees->first()['id']);
        $this->assertSame('Jane Doe', $employees->first()['name']);
        $this->assertSame('search_endpoint', $client->lastEmployeeSearchSource());
        $this->assertFalse($client->lastEmployeeSearchUsedFallback());
    }

    public function test_employee_search_maps_legacy_first_last_name_shape(): void
    {
        $this->enableErpBridge();

        Http::fake([
            'http://erp.test/api/v1/getEmployeeListSearchinfo*' => Http::response([
                'data' => [
                    ['id' => 5, 'first_name' => 'Legacy', 'last_name' => 'Shape', 'emp_id' => 'emp-005'],
                ],
            ], 200),
        ]);

        $employees = app(ErpApiClient::class)->searchEmployeesWithToken('session-token', '', 1);

        $this->assertSame('Legacy Shape', $employees->first()['name']);
        $this->assertSame('emp-005', $employees->first()['emp_code']);
    }

    public function test_employee_search_returns_empty_when_erp_disabled(): void
    {
        config(['erp.enabled' => false]);

        $employees = app(ErpApiClient::class)->searchEmployees('john');

        $this->assertTrue($employees->isEmpty());
    }

    public function test_employee_search_returns_empty_on_erp_error(): void
    {
        $this->enableErpBridge();

        Http::fake([
            'http://erp.test/api/v1/getEmployeeListSearchinfo*' => Http::response([], 404),
            'http://erp.test/api/v1/getEmployeeListSearch*' => Http::response([], 500),
            'http://erp.test/api/v1/employee/list*' => Http::response([], 500),
            'http://erp.test/api/v1/getemployeelisturl' => Http::response([], 500),
        ]);

        $client = app(ErpApiClient::class);
        $employees = $client->searchEmployeesWithToken('session-token', 'john', 1);

        $this->assertTrue($employees->isEmpty());
        $this->assertNull($client->lastEmployeeSearchSource());
    }

    public function test_employee_search_falls_back_to_legacy_list(): void
    {
        $this->enableErpBridge();

        Http::fake([
            'http://erp.test/api/v1/getEmployeeListSearchinfo*' => Http::response([], 404),
            'http://erp.test/api/v1/getEmployeeListSearch*' => Http::response([], 404),
            'http://erp.test/api/v1/employee/list*' => Http::response([], 404),
            'http://erp.test/api/v1/getemployeelisturl' => Http::response([
                'data' => [
                    ['id' => 99, 'emp_id' => 'emp-099', 'first_name' => 'Legacy', 'last_name' => 'User'],
                ],
            ], 200),
        ]);

        $client = app(ErpApiClient::class);
        $employees = $client->searchEmployeesWithToken('session-token');

        $this->assertCount(1, $employees);
        $this->assertSame(99, $employees->first()['id']);
        $this->assertSame('Legacy User', $employees->first()['name']);
        $this->assertTrue($client->lastEmployeeSearchUsedFallback());
    }

    public function test_legacy_employee_search_matches_each_search_token(): void
    {
        $this->enableErpBridge();

        Http::fake([
            'http://erp.test/api/v1/getEmployeeListSearchinfo*' => Http::response([], 404),
            'http://erp.test/api/v1/getEmployeeListSearch*' => Http::response([], 404),
            'http://erp.test/api/v1/employee/list*' => Http::response([], 404),
            'http://erp.test/api/v1/getemployeelisturl' => Http::response([
                'data' => [
                    ['id' => 1, 'emp_id' => 'emp-001', 'first_name' => 'Test', 'last_name' => 'Employee'],
                    ['id' => 2, 'emp_id' => 'emp-002', 'first_name' => 'Other', 'last_name' => 'Person'],
                ],
            ], 200),
        ]);

        $employees = app(ErpApiClient::class)->searchEmployeesWithToken('session-token', 'test employee');

        $this->assertCount(1, $employees);
        $this->assertSame(1, $employees->first()['id']);
    }

    public function test_employee_search_with_contract_endpoint_when_search_endpoint_missing(): void
    {
        $this->enableErpBridge();

        Http::fake([
            'http://erp.test/api/v1/getEmployeeListSearchinfo*' => Http::response([], 404),
            'http://erp.test/api/v1/getEmployeeListSearch*' => Http::response([], 404),
            'http://erp.test/api/v1/employee/list*' => Http::response([
                'data' => [
                    ['id' => 7, 'name' => 'Token User', 'emp_code' => 'emp-007'],
                ],
            ], 200),
        ]);

        $client = app(ErpApiClient::class);
        $employees = $client->searchEmployeesWithToken('user-jwt', 'token', 1, 10);

        $this->assertCount(1, $employees);
        $this->assertSame('Token User', $employees->first()['name']);
        $this->assertSame('contract', $client->lastEmployeeSearchSource());
    }

    public function test_find_employee_with_token_searches_by_id(): void
    {
        $this->enableErpBridge();

        Http::fake([
            'http://erp.test/api/v1/getEmployeeListSearchinfo*' => Http::response([
                'data' => [
                    ['emp_id' => 'emp-2006', 'first_name' => 'Khokan', 'last_name' => 'Das'],
                ],
            ], 200),
        ]);

        $employee = app(ErpApiClient::class)->findEmployeeWithToken('session-token', 2006, 1);

        $this->assertNotNull($employee);
        $this->assertSame('Khokan Das', $employee['name']);
    }

    public function test_erp_request_survives_connection_exception(): void
    {
        $this->enableErpBridge();

        Http::fake(function () {
            throw new \Illuminate\Http\Client\ConnectionException('Connection refused');
        });

        $sectors = app(ErpApiClient::class)->getApprovedSectorsWithToken('session-token');

        $this->assertTrue($sectors->isEmpty());
    }

    public function test_managed_sector_ids_fetched_from_erp_when_erp_user_id_set(): void
    {
        $this->enableErpBridge();

        $user = User::factory()->create(['erp_user_id' => 99]);

        Http::fake([
            'http://erp.test/api/v1/users/99/managed-sector-ids' => Http::response([
                'managed_sector_ids' => [1, 3, 7],
            ], 200),
        ]);

        $ids = app(ErpApiClient::class)->getManagedSectorIdsForUser($user);

        $this->assertSame([1, 3, 7], $ids);
    }

    public function test_managed_sector_ids_fall_back_to_local_table_without_erp_user_id(): void
    {
        $this->enableErpBridge();

        $user = User::factory()->create(['erp_user_id' => null]);
        UserManagesSector::query()->create(['user_id' => $user->id, 'sector_id' => 5]);
        UserManagesSector::query()->create(['user_id' => $user->id, 'sector_id' => 8]);

        Http::fake();

        $ids = app(ErpApiClient::class)->getManagedSectorIdsForUser($user);

        $this->assertEqualsCanonicalizing([5, 8], $ids);
        Http::assertNothingSent();
    }

    public function test_managed_sector_ids_fall_back_to_local_when_erp_request_fails(): void
    {
        $this->enableErpBridge();

        $user = User::factory()->create(['erp_user_id' => 12]);
        UserManagesSector::query()->create(['user_id' => $user->id, 'sector_id' => 2]);

        Http::fake([
            'http://erp.test/api/v1/users/12/managed-sector-ids' => Http::response([], 404),
        ]);

        $ids = app(ErpApiClient::class)->getManagedSectorIdsForUser($user);

        $this->assertSame([2], $ids);
    }

    public function test_lookup_employee_profiles_by_ids_uses_cache_and_targeted_search(): void
    {
        $this->enableErpBridge();

        Http::fake([
            'http://erp.test/api/v1/getEmployeeListSearchinfo*' => Http::response([
                'data' => [
                    ['emp_id' => 'emp-1904', 'first_name' => 'Jane', 'last_name' => 'Doe', 'designation' => 'GM', 'department' => 'Ops'],
                ],
            ], 200),
        ]);

        $client = app(ErpApiClient::class);
        $profiles = $client->lookupEmployeeProfilesByIds('session-token', [
            ['id' => 1904, 'sector_id' => 1],
        ]);

        $this->assertSame('Jane Doe', $profiles[1904]['name']);
        $this->assertSame('GM', $profiles[1904]['designation']);
        $this->assertSame('Ops', $profiles[1904]['department']);

        Http::preventStrayRequests();

        $cached = $client->lookupEmployeeProfilesByIds('session-token', [
            ['id' => 1904, 'sector_id' => 1],
        ]);

        $this->assertSame('Jane Doe', $cached[1904]['name']);
    }

    public function test_distinct_metadata_values_from_search_returns_unique_sorted_values(): void
    {
        $this->enableErpBridge();

        Http::fake([
            'http://erp.test/api/v1/getEmployeeListSearchinfo*' => Http::response([
                'data' => [
                    ['emp_id' => 'emp-100', 'first_name' => 'Alice', 'last_name' => 'One', 'designation' => 'Senior Manager', 'department' => 'HR'],
                    ['emp_id' => 'emp-200', 'first_name' => 'Bob', 'last_name' => 'Two', 'designation' => 'Manager', 'department' => 'HR'],
                    ['emp_id' => 'emp-300', 'first_name' => 'Carol', 'last_name' => 'Three', 'designation' => 'Staff', 'department' => 'Ops'],
                ],
            ], 200),
        ]);

        $client = app(ErpApiClient::class);
        $designations = $client->distinctMetadataValuesFromSearch('session-token', 'man', 1, 'designation');

        $this->assertSame(['Manager', 'Senior Manager'], $designations->all());

        $departments = $client->distinctMetadataValuesFromSearch('session-token', 'hr', 1, 'department');

        $this->assertSame(['HR'], $departments->all());
    }

    public function test_lookup_low_pin_uses_emp_prefix_search(): void
    {
        $this->enableErpBridge();

        Http::fake([
            'http://erp.test/api/v1/getEmployeeListSearchinfo*' => function ($request) {
                parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
                $search = (string) ($query['search'] ?? '');

                if ($search === '23') {
                    return Http::response([
                        'data' => [
                            ['emp_id' => 'emp-1823', 'first_name' => 'Other', 'last_name' => 'Person', 'designation' => 'Staff', 'department' => 'Ops'],
                            ['emp_id' => 'emp-2300', 'first_name' => 'Another', 'last_name' => 'Match', 'designation' => 'Staff', 'department' => 'Ops'],
                        ],
                    ], 200);
                }

                if ($search === 'emp-23') {
                    return Http::response([
                        'data' => [
                            ['emp_id' => 'emp-23', 'first_name' => 'Joynal', 'last_name' => 'Abedin', 'designation' => 'Officer', 'department' => 'HR & Admin'],
                        ],
                    ], 200);
                }

                return Http::response(['data' => []], 200);
            },
        ]);

        $profiles = app(ErpApiClient::class)->lookupEmployeeProfilesByIds('session-token', [
            ['id' => 23, 'sector_id' => 1],
        ]);

        $this->assertSame('Joynal Abedin', $profiles[23]['name']);
        $this->assertSame('Officer', $profiles[23]['designation']);
        $this->assertSame('HR & Admin', $profiles[23]['department']);
    }

    public function test_lookup_does_not_use_unscoped_compact_fallback_when_sector_set(): void
    {
        $this->enableErpBridge();

        Http::fake([
            'http://erp.test/api/v1/getEmployeeListSearchinfo*' => Http::response([
                'data' => [
                    ['emp_id' => 'emp-29', 'first_name' => 'Hosneara', 'last_name' => 'Akter', 'designation' => 'Jr. Officer', 'department' => 'HR & Admin'],
                ],
            ], 200),
        ]);

        app(ErpApiClient::class)->lookupEmployeeProfilesByIds('session-token', [
            ['id' => 29, 'sector_id' => 1],
        ]);

        $compactCalls = collect(Http::recorded())
            ->filter(fn (array $pair) => str_contains($pair[0]->url(), 'getEmployeeListSearch')
                && ! str_contains($pair[0]->url(), 'getEmployeeListSearchinfo'))
            ->count();

        $this->assertSame(0, $compactCalls);
    }

    public function test_incomplete_profiles_are_partially_cached(): void
    {
        $this->enableErpBridge();

        Http::fake([
            'http://erp.test/api/v1/getEmployeeListSearchinfo*' => function ($request) {
                parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
                $search = (string) ($query['search'] ?? '');

                if ($search === '') {
                    return Http::response([
                        'data' => [
                            ['emp_id' => 'emp-23', 'first_name' => 'Joynal', 'last_name' => 'Abedin'],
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

        $client = app(ErpApiClient::class);
        $first = $client->lookupEmployeeProfilesByIds('session-token', [
            ['id' => 23, 'sector_id' => 1],
        ]);

        $this->assertSame('Joynal Abedin', $first[23]['name']);
        $this->assertSame('Officer', $first[23]['designation']);
        $this->assertSame('HR & Admin', $first[23]['department']);
        $this->assertTrue(Cache::has('erp.employee_profile.23'));

        Http::preventStrayRequests();

        $second = $client->lookupEmployeeProfilesByIds('session-token', [
            ['id' => 23, 'sector_id' => 1],
        ]);

        $this->assertSame('Officer', $second[23]['designation']);
        $this->assertSame('HR & Admin', $second[23]['department']);
    }

    public function test_lookup_maps_designation_and_department_name_aliases(): void
    {
        $this->enableErpBridge();

        Http::fake([
            'http://erp.test/api/v1/getEmployeeListSearchinfo*' => Http::response([
                'data' => [
                    [
                        'emp_id' => 'emp-50',
                        'first_name' => 'Alias',
                        'last_name' => 'User',
                        'designationName' => 'Manager',
                        'departmentName' => 'IT Department',
                    ],
                ],
            ], 200),
        ]);

        $profiles = app(ErpApiClient::class)->lookupEmployeeProfilesByIds('session-token', [
            ['id' => 50, 'sector_id' => 1],
        ]);

        $this->assertSame('Manager', $profiles[50]['designation']);
        $this->assertSame('IT Department', $profiles[50]['department']);
    }

    public function test_enrich_employee_profiles_by_names_fills_metadata_from_sector_list(): void
    {
        $this->enableErpBridge();

        Http::fake([
            'http://erp.test/api/v1/getEmployeeListSearchinfo*' => Http::response([
                'data' => [
                    ['emp_id' => 'emp-1523', 'first_name' => 'Rejaur', 'last_name' => 'Rahman Juwel', 'designation' => 'Officer', 'department' => 'HR & Admin'],
                ],
            ], 200),
        ]);

        $profiles = [
            3 => ['name' => 'Rejaur Rahman Juwel', 'designation' => null, 'department' => null],
        ];

        app(ErpApiClient::class)->enrichEmployeeProfilesByNames('session-token', [
            ['pin' => 3, 'sector_id' => 1, 'name' => 'Rejaur Rahman Juwel'],
        ], $profiles);

        $this->assertSame('Officer', $profiles[3]['designation']);
        $this->assertSame('HR & Admin', $profiles[3]['department']);
    }

    public function test_enrich_employee_profiles_by_names_fetches_sector_list_once_for_multiple_hints(): void
    {
        $this->enableErpBridge();

        Http::fake([
            'http://erp.test/api/v1/getEmployeeListSearchinfo*' => Http::response([
                'data' => [
                    ['emp_id' => 'emp-100', 'first_name' => 'Alice', 'last_name' => 'One', 'designation' => 'Staff', 'department' => 'Ops'],
                    ['emp_id' => 'emp-200', 'first_name' => 'Bob', 'last_name' => 'Two', 'designation' => 'Lead', 'department' => 'Ops'],
                ],
            ], 200),
        ]);

        $profiles = [
            100 => ['name' => 'Alice One', 'designation' => null, 'department' => null],
            200 => ['name' => 'Bob Two', 'designation' => null, 'department' => null],
        ];

        app(ErpApiClient::class)->enrichEmployeeProfilesByNames('session-token', [
            ['pin' => 100, 'sector_id' => 1, 'name' => 'Alice One'],
            ['pin' => 200, 'sector_id' => 1, 'name' => 'Bob Two'],
        ], $profiles);

        $this->assertSame('Staff', $profiles[100]['designation']);
        $this->assertSame('Lead', $profiles[200]['designation']);

        $sectorListCalls = collect(Http::recorded())
            ->filter(function (array $pair) {
                $url = $pair[0]->url();
                if (! str_contains($url, 'getEmployeeListSearchinfo')) {
                    return false;
                }

                parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

                return ! isset($query['search']) || $query['search'] === '';
            })
            ->count();

        $this->assertSame(1, $sectorListCalls);
    }

    public function test_employees_for_filter_uses_sector_list_when_sector_selected(): void
    {
        $this->enableErpBridge();

        Http::fake([
            'http://erp.test/api/v1/getEmployeeListSearchinfo*' => Http::response([
                'data' => [
                    ['emp_id' => 'emp-100', 'first_name' => 'Alice', 'last_name' => 'One', 'designation' => 'Manager', 'department' => 'HR'],
                ],
            ], 200),
        ]);

        $employees = app(ErpApiClient::class)->employeesForFilter('session-token', 1);

        $this->assertCount(1, $employees);
        $this->assertSame(100, $employees->first()['id']);
    }

    public function test_distinct_metadata_from_employees(): void
    {
        $employees = collect([
            ['id' => 1, 'name' => 'Alice', 'designation' => 'Manager', 'department' => 'HR'],
            ['id' => 2, 'name' => 'Bob', 'designation' => 'Staff', 'department' => 'HR'],
            ['id' => 3, 'name' => 'Carol', 'designation' => 'Manager', 'department' => 'Ops'],
        ]);

        $client = app(ErpApiClient::class);

        $this->assertSame(['Manager', 'Staff'], $client->distinctMetadataFromEmployees($employees, 'designation')->all());
        $this->assertSame(['HR', 'Ops'], $client->distinctMetadataFromEmployees($employees, 'department')->all());
    }

    public function test_employee_shift_window_is_fetched_and_cached_per_pin(): void
    {
        $this->enableErpBridge();

        Http::fake([
            'http://erp.test/api/v1/integration/employee-shift-window*' => Http::response([
                'success' => true,
                'pin' => '1904',
                'employee_id' => 12,
                'employee_name' => 'Shift User',
                'shift' => [
                    'id' => 4,
                    'name' => 'General',
                    'start_time' => '09:00:00',
                    'end_time' => '18:00:00',
                    'sector_id' => 2,
                ],
                'grace_minutes' => 15,
                'internet_time' => '2026-08-03T09:34:00+06:00',
                'timezone' => 'Asia/Dhaka',
                'window' => [
                    'in' => ['state' => 'late', 'deadline' => '2026-08-03T09:15:00+06:00', 'late_minutes' => 19, 'grace_minutes' => 15],
                    'out' => ['state' => 'open', 'deadline' => null, 'late_minutes' => 0, 'grace_minutes' => 15],
                ],
            ], 200),
        ]);

        $client = app(ErpApiClient::class);
        $window = $client->employeeShiftWindow('1904');

        $this->assertIsArray($window);
        $this->assertSame(1904, $window['pin']);
        $this->assertSame('General', $window['shift']['name']);
        $this->assertSame('09:00:00', $window['shift']['start_time']);
        $this->assertSame(15, $window['grace_minutes']);
        $this->assertSame('late', $window['window']['in']['state']);
        $this->assertSame(19, $window['window']['in']['late_minutes']);

        Http::preventStrayRequests();
        $cached = $client->employeeShiftWindow('1904');

        $this->assertSame('General', $cached['shift']['name']);
    }

    public function test_employee_shift_window_requires_a_successful_envelope(): void
    {
        $this->enableErpBridge();

        Http::fake([
            'http://erp.test/api/v1/integration/employee-shift-window*' => Http::response([
                'success' => false,
                'message' => 'Employee not found',
            ], 200),
        ]);

        $this->assertNull(app(ErpApiClient::class)->employeeShiftWindow('9999'));
    }

    public function test_employee_shift_window_returns_null_when_erp_is_unreachable(): void
    {
        $this->enableErpBridge();

        Http::fake([
            'http://erp.test/api/v1/integration/employee-shift-window*' => Http::response([], 503),
        ]);

        $this->assertNull(app(ErpApiClient::class)->employeeShiftWindow('1904'));
    }

    public function test_internet_time_is_read_from_the_public_time_endpoint(): void
    {
        $this->enableErpBridge();

        Http::fake([
            'http://erp.test/api/v1/time' => Http::response([
                'success' => true,
                'internet_time' => '2026-08-03T09:34:00+06:00',
                'source' => 'ntp',
                'healthy' => true,
                'timezone' => 'Asia/Dhaka',
            ], 200),
        ]);

        $time = app(ErpApiClient::class)->internetTime();

        $this->assertIsArray($time);
        $this->assertSame('2026-08-03T09:34:00+06:00', $time['internet_time']);
        $this->assertTrue($time['healthy']);
        $this->assertSame('Asia/Dhaka', $time['timezone']);
    }

    public function test_shift_window_and_internet_time_are_null_when_erp_is_disabled(): void
    {
        config(['erp.enabled' => false]);
        Http::fake();

        $client = app(ErpApiClient::class);

        $this->assertNull($client->employeeShiftWindow('1904'));
        $this->assertNull($client->internetTime());
        Http::assertNothingSent();
    }
}
