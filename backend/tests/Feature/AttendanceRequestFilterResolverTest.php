<?php

namespace Tests\Feature;

use App\Models\AttendanceRequest;
use App\Services\Attendance\AttendanceRequestFilterResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AttendanceRequestFilterResolverTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        \Illuminate\Support\Facades\Cache::flush();
    }

    public function test_applies_db_only_filters(): void
    {
        $matching = AttendanceRequest::query()->create([
            'employee_id' => 100,
            'sector_id' => 1,
            'device_type' => 'zkteco',
            'request_date' => '2026-06-10',
            'status' => 'pending',
        ]);

        AttendanceRequest::query()->create([
            'employee_id' => 200,
            'sector_id' => 2,
            'device_type' => 'zkteco',
            'request_date' => '2026-06-20',
            'status' => 'approved',
        ]);

        $resolver = app(AttendanceRequestFilterResolver::class);
        $result = $resolver->apply(
            AttendanceRequest::query(),
            [
                'employee_id' => 100,
                'sector_id' => 1,
                'date_from' => '2026-06-01',
                'date_to' => '2026-06-15',
                'status' => 'pending',
            ],
            'session-token'
        );

        $ids = $result['query']->pluck('id')->all();

        $this->assertSame([], $result['warnings']);
        $this->assertSame([$matching->id], $ids);
    }

    public function test_designation_filter_resolves_employee_ids_from_erp(): void
    {
        config([
            'erp.enabled' => true,
            'erp.base_url' => 'http://erp.test',
            'erp.token' => 'service-token',
        ]);

        Http::fake([
            'http://erp.test/api/v1/getEmployeeListSearchinfo*' => Http::response([
                'data' => [
                    ['emp_id' => 'emp-88010', 'first_name' => 'Alice', 'last_name' => 'One', 'designation' => 'Senior Manager', 'department' => 'HR'],
                    ['emp_id' => 'emp-88020', 'first_name' => 'Bob', 'last_name' => 'Two', 'designation' => 'Staff', 'department' => 'Ops'],
                ],
            ], 200),
        ]);

        $match = AttendanceRequest::query()->create([
            'employee_id' => 88010,
            'sector_id' => 1,
            'device_type' => 'zkteco',
            'request_date' => '2026-06-16',
            'status' => 'pending',
        ]);

        AttendanceRequest::query()->create([
            'employee_id' => 88020,
            'sector_id' => 1,
            'device_type' => 'zkteco',
            'request_date' => '2026-06-16',
            'status' => 'pending',
        ]);

        $resolver = app(AttendanceRequestFilterResolver::class);
        $result = $resolver->apply(
            AttendanceRequest::query()->whereIn('employee_id', [88010, 88020]),
            ['designation' => 'manager', 'sector_id' => 1],
            'session-token'
        );

        $this->assertSame([$match->id], $result['query']->pluck('id')->all());
        $this->assertSame([], $result['warnings']);
    }

    public function test_designation_and_department_filters_intersect_employee_ids(): void
    {
        config([
            'erp.enabled' => true,
            'erp.base_url' => 'http://erp.test',
            'erp.token' => 'service-token',
        ]);

        Http::fake([
            'http://erp.test/api/v1/getEmployeeListSearchinfo*' => function ($request) {
                parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
                $search = strtolower((string) ($query['search'] ?? ''));

                if (str_contains($search, 'manager')) {
                    return Http::response([
                        'data' => [
                            ['emp_id' => 'emp-88010', 'first_name' => 'Alice', 'last_name' => 'One', 'designation' => 'Manager', 'department' => 'HR'],
                            ['emp_id' => 'emp-88030', 'first_name' => 'Carol', 'last_name' => 'Three', 'designation' => 'Manager', 'department' => 'Ops'],
                        ],
                    ], 200);
                }

                return Http::response([
                    'data' => [
                        ['emp_id' => 'emp-88010', 'first_name' => 'Alice', 'last_name' => 'One', 'designation' => 'Manager', 'department' => 'HR'],
                        ['emp_id' => 'emp-88020', 'first_name' => 'Bob', 'last_name' => 'Two', 'designation' => 'Staff', 'department' => 'HR'],
                    ],
                ], 200);
            },
        ]);

        $match = AttendanceRequest::query()->create([
            'employee_id' => 88010,
            'sector_id' => 1,
            'device_type' => 'zkteco',
            'request_date' => '2026-06-16',
            'status' => 'pending',
        ]);

        foreach ([88020, 88030] as $employeeId) {
            AttendanceRequest::query()->create([
                'employee_id' => $employeeId,
                'sector_id' => 1,
                'device_type' => 'zkteco',
                'request_date' => '2026-06-16',
                'status' => 'pending',
            ]);
        }

        $resolver = app(AttendanceRequestFilterResolver::class);
        $result = $resolver->apply(
            AttendanceRequest::query()->whereIn('employee_id', [88010, 88020, 88030]),
            ['designation' => 'manager', 'department' => 'hr', 'sector_id' => 1],
            'session-token'
        );

        $this->assertSame([$match->id], $result['query']->pluck('id')->all());
    }

    public function test_metadata_filters_return_no_rows_when_erp_has_no_matches(): void
    {
        config([
            'erp.enabled' => true,
            'erp.base_url' => 'http://erp.test',
            'erp.token' => 'service-token',
        ]);

        Http::fake([
            'http://erp.test/api/v1/getEmployeeListSearchinfo*' => Http::response(['data' => []], 200),
        ]);

        AttendanceRequest::query()->create([
            'employee_id' => 100,
            'sector_id' => 1,
            'device_type' => 'zkteco',
            'request_date' => '2026-06-16',
            'status' => 'pending',
        ]);

        $resolver = app(AttendanceRequestFilterResolver::class);
        $result = $resolver->apply(
            AttendanceRequest::query(),
            ['department' => 'finance'],
            'session-token'
        );

        $this->assertCount(0, $result['query']->get());
    }

    public function test_metadata_filters_warn_when_erp_session_missing(): void
    {
        config(['erp.enabled' => true]);

        AttendanceRequest::query()->create([
            'employee_id' => 88001,
            'sector_id' => 1,
            'device_type' => 'zkteco',
            'request_date' => '2026-06-16',
            'status' => 'pending',
        ]);

        $resolver = app(AttendanceRequestFilterResolver::class);
        $result = $resolver->apply(
            AttendanceRequest::query()->where('employee_id', 88001),
            ['designation' => 'manager'],
            null
        );

        $this->assertNotEmpty($result['warnings']);
        $this->assertCount(1, $result['query']->get(), 'Missing ERP session should skip metadata filters');
    }

    public function test_does_not_issue_empty_term_erp_search(): void
    {
        config([
            'erp.enabled' => true,
            'erp.base_url' => 'http://erp.test',
            'erp.token' => 'service-token',
        ]);

        Http::fake([
            'http://erp.test/api/v1/getEmployeeListSearchinfo*' => Http::response(['data' => []], 200),
        ]);

        app(AttendanceRequestFilterResolver::class)->apply(
            AttendanceRequest::query(),
            ['designation' => 'lead'],
            'session-token'
        );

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

        $this->assertSame(0, $emptySearchCalls);
    }
}
