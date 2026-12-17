<?php

namespace Tests\Feature;

use App\Models\ZktecoRawLog;
use App\Services\ZKTeco\ZktecoDashboardService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ZktecoDashboardStatsTest extends TestCase
{
    use RefreshDatabase;

    private const DEVICE_SN = 'TEST-SN-HEARTBEAT';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
    }

    public function test_stats_last_heartbeat_uses_ping_endpoint_with_relative_time(): void
    {
        ZktecoRawLog::query()->create([
            'device_sn' => self::DEVICE_SN,
            'endpoint' => '/iclock/ping',
            'method' => 'GET',
            'ip' => '127.0.0.1',
            'query_params' => ['SN' => self::DEVICE_SN],
            'created_at' => now()->subSeconds(30),
            'updated_at' => now()->subSeconds(30),
        ]);

        $stats = app(ZktecoDashboardService::class)->stats();

        $this->assertNotNull($stats['last_heartbeat']);
        $this->assertStringContainsString('ago', (string) $stats['last_heartbeat']);
    }

    public function test_endpoint_stats_parses_string_last_hit_from_sql_aggregate(): void
    {
        ZktecoRawLog::query()->create([
            'device_sn' => self::DEVICE_SN,
            'endpoint' => '/iclock/getrequest',
            'method' => 'GET',
            'ip' => '127.0.0.1',
            'query_params' => ['SN' => self::DEVICE_SN],
            'created_at' => now()->subMinute(),
            'updated_at' => now()->subMinute(),
        ]);

        $stats = app(ZktecoDashboardService::class)->stats();
        $getrequest = collect($stats['endpoint_stats'])->first(
            fn (array $row) => ($row['endpoint'] ?? '') === '/iclock/getrequest'
        );

        $this->assertNotNull($getrequest);
        $this->assertNotNull($getrequest['last_hit']);
        $this->assertMatchesRegularExpression('/\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}/', (string) $getrequest['last_hit']);
    }
}
