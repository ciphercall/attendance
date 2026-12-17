<?php

namespace Tests\Feature;

use App\Services\Attendance\TeamAttendanceDetailsAggregator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

class TeamAttendanceProxyTest extends TestCase
{
    use RefreshDatabase;

    public function test_team_attendance_details_proxies_erp_response(): void
    {
        config([
            'erp.enabled' => true,
            'erp.base_url' => 'http://erp.test',
            'erp.token' => 'service-token',
        ]);

        Http::fake([
            'http://erp.test/api/v1/team-attendance-details*' => Http::response([
                'message' => 'Success!',
                'data' => [
                    'employees' => [],
                    'meta' => ['total' => 0, 'page' => 1, 'per_page' => 100, 'last_page' => 1],
                ],
            ], 200),
        ]);

        $response = $this->withHeaders([
            'Authorization' => 'Bearer user-token',
        ])->getJson('/api/v1/team-attendance-details?start_date=2026-06-01&end_date=2026-06-30&page=1&per_page=100');

        $response->assertOk()->assertJsonPath('message', 'Success!');
    }

    public function test_team_attendance_details_requires_bearer_token(): void
    {
        config([
            'erp.enabled' => true,
            'erp.base_url' => 'http://erp.test',
            'erp.token' => 'service-token',
        ]);

        $this->getJson('/api/v1/team-attendance-details?start_date=2026-06-01&end_date=2026-06-30&page=1&per_page=100')
            ->assertUnauthorized()
            ->assertJsonPath('message', 'Authorization Token not found');
    }

    public function test_team_attendance_details_returns_erp_grid_when_overlay_throws(): void
    {
        config([
            'erp.enabled' => true,
            'erp.base_url' => 'http://erp.test',
            'erp.token' => 'service-token',
        ]);

        Http::fake([
            'http://erp.test/api/v1/team-attendance-details*' => Http::response([
                'message' => 'Success!',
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
                    ]],
                    'meta' => ['total' => 1, 'page' => 1, 'per_page' => 100, 'last_page' => 1],
                ],
            ], 200),
        ]);

        $throwing = new class extends TeamAttendanceDetailsAggregator
        {
            public function __construct()
            {
            }

            public function mergeLocalAttendanceRequests(array $payload, Request $request): array
            {
                throw new RuntimeException('overlay exploded');
            }
        };
        $this->app->instance(TeamAttendanceDetailsAggregator::class, $throwing);

        $response = $this->withHeaders([
            'Authorization' => 'Bearer user-token',
        ])->getJson('/api/v1/team-attendance-details?start_date=2026-06-01&end_date=2026-06-01&page=1&per_page=100');

        $response->assertOk()
            ->assertJsonPath('data.employees.0.employeeId', 42)
            ->assertJsonPath('data.employees.0.dailyRows.0.attendanceType', 'present');
    }

    public function test_team_attendance_details_cors_preflight_allows_both_hrm_origins(): void
    {
        foreach (['https://hrm.ciphercall.dev', 'https://hrm.ciphercall.dev'] as $origin) {
            $response = $this->call(
                'OPTIONS',
                '/api/v1/team-attendance-details',
                [],
                [],
                [],
                [
                    'HTTP_ORIGIN' => $origin,
                    'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'GET',
                    'HTTP_AUTHORIZATION' => 'Bearer user-token',
                ]
            );

            $response->assertSuccessful();
            $this->assertSame($origin, $response->headers->get('Access-Control-Allow-Origin'), $origin);
        }
    }
}
