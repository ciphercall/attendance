<?php

namespace Tests\Feature;

use App\Models\ErpEmployee;
use App\Services\Erp\ErpApiClient;
use App\Services\Erp\ErpMasterDataSyncService;
use App\Services\Erp\ErpMasterSyncStatus;
use App\Support\SafeCache;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ErpEmployeeSweepTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'erp.enabled' => true,
            'erp.prune_missing_from_directory' => true,
            'erp.prune_missing_min_ratio' => 0.8,
        ]);
    }

    public function test_the_first_sweep_clears_a_backlog_larger_than_the_directory(): void
    {
        // The production situation: a 956-row mirror against a 738-employee
        // directory. The local table is bigger by design; that is the backlog.
        $this->localEmployee(101, 'Still Here');
        foreach ([201, 202, 203, 204, 205] as $id) {
            $this->localEmployee($id, 'Gone '.$id);
        }

        $stats = $this->syncWithDirectory([101]);

        $this->assertSame(5, $stats['terminated']);
        $this->assertSame(ErpEmployee::STATUS_APPROVED, ErpEmployee::query()->find(101)->employment_status);
        $this->assertSame(ErpEmployee::STATUS_TERMINATED, ErpEmployee::query()->find(201)->employment_status);
    }

    public function test_a_truncated_directory_does_not_wipe_the_roster(): void
    {
        // The last complete read saw 10 employees; this response carries 5.
        SafeCache::put('erp.directory.last_count', 10, now()->addDay());

        foreach (range(1, 10) as $id) {
            $this->localEmployee($id, 'Employee '.$id);
        }

        $stats = $this->syncWithDirectory([1, 2, 3, 4, 5]);

        $this->assertSame(0, $stats['terminated']);
        $this->assertSame(10, ErpEmployee::query()->where('employment_status', ErpEmployee::STATUS_APPROVED)->count());
    }

    public function test_pretend_previews_the_terminations_and_writes_nothing(): void
    {
        $this->localEmployee(101, 'Still Here');
        foreach ([201, 202, 203] as $id) {
            $this->localEmployee($id, 'Gone '.$id);
        }

        $stats = $this->syncWithDirectory([101], pretend: true);

        $this->assertSame(1, $stats['directory']);
        $this->assertSame(3, $stats['terminated']);
        // Nothing was flipped and no baseline was recorded.
        $this->assertSame(4, ErpEmployee::query()->where('employment_status', ErpEmployee::STATUS_APPROVED)->count());
        $this->assertNull(SafeCache::get('erp.directory.last_count'));
    }

    public function test_the_command_reports_directory_and_terminated_counts(): void
    {
        $this->localEmployee(101, 'Still Here');
        $this->localEmployee(201, 'Gone 201');

        $this->mockDirectory([101]);

        $exit = \Illuminate\Support\Facades\Artisan::call('zkteco:sync-erp-master-data', ['--force' => true]);
        $output = \Illuminate\Support\Facades\Artisan::output();

        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('directory=1', $output, $output);
        $this->assertStringContainsString('terminated=1', $output, $output);
    }

    public function test_a_normal_shrink_terminates_only_the_missing_employees(): void
    {
        SafeCache::put('erp.directory.last_count', 10, now()->addDay());

        foreach (range(1, 10) as $id) {
            $this->localEmployee($id, 'Employee '.$id);
        }

        // 9 of 10 still approved: above the 80% guard.
        $stats = $this->syncWithDirectory([1, 2, 3, 4, 5, 6, 7, 8, 9]);

        $this->assertSame(1, $stats['terminated']);
        $this->assertSame(ErpEmployee::STATUS_TERMINATED, ErpEmployee::query()->find(10)->employment_status);
        $this->assertSame(9, SafeCache::get('erp.directory.last_count'));
    }

    public function test_the_manual_job_records_the_outcome_for_the_page(): void
    {
        $this->localEmployee(101, 'Still Here');
        $this->localEmployee(201, 'Gone 201');

        $this->mockDirectory([101]);

        (new \App\Jobs\SyncErpMasterDataJob)->handle(
            app(ErpMasterDataSyncService::class),
            app(\App\Services\Erp\ErpMasterSyncStatus::class),
        );

        $snapshot = app(\App\Services\Erp\ErpMasterSyncStatus::class)->snapshot();
        $this->assertSame('done', $snapshot['status']);
        $this->assertSame(1, $snapshot['directory']);
        $this->assertSame(1, $snapshot['terminated']);
        $this->assertStringContainsString('ERP directory: 1', app(\App\Services\Erp\ErpMasterSyncStatus::class)->line());

        $this->assertSame(ErpEmployee::STATUS_TERMINATED, ErpEmployee::query()->find(201)->employment_status);
    }

    public function test_the_manual_job_reports_a_disabled_erp(): void
    {
        $this->mock(ErpApiClient::class, function ($mock): void {
            $mock->shouldReceive('isEnabled')->andReturnFalse();
        });

        (new \App\Jobs\SyncErpMasterDataJob)->handle(
            app(ErpMasterDataSyncService::class),
            app(\App\Services\Erp\ErpMasterSyncStatus::class),
        );

        $snapshot = app(\App\Services\Erp\ErpMasterSyncStatus::class)->snapshot();
        $this->assertSame('done', $snapshot['status']);
        $this->assertSame(0, $snapshot['directory']);
        $this->assertStringContainsString('disabled', (string) $snapshot['message']);
    }

    /**
     * @param  list<int>  $directoryIds
     * @return array<string, int>
     */
    private function syncWithDirectory(array $directoryIds, bool $pretend = false): array
    {
        $this->mockDirectory($directoryIds);

        return app(ErpMasterDataSyncService::class)->sync(null, $pretend);
    }

    /**
     * @param  list<int>  $directoryIds
     */
    private function mockDirectory(array $directoryIds): void
    {
        $this->mock(ErpApiClient::class, function ($mock) use ($directoryIds): void {
            $mock->shouldReceive('isEnabled')->andReturnTrue();
            $mock->shouldReceive('getApprovedSectorsWithToken')->andReturn(collect());
            $mock->shouldReceive('fetchApprovedEmployeeDirectory')->andReturn(collect(
                array_map(static fn (int $id): array => [
                    'erp_employee_id' => $id,
                    'emp_id' => 'emp-'.$id,
                    'pin' => $id,
                    'name' => 'Employee '.$id,
                ], $directoryIds)
            ));
            $mock->shouldReceive('fetchSectorEmployeeSearchInfo')->andReturn(collect());
            $mock->shouldReceive('warmEmployeeProfilesFromZktecoPinResults')->andReturn(0);
            $mock->shouldReceive('lastDirectoryError')->andReturnNull();
        });
    }

    public function test_a_failed_sync_line_carries_the_time_so_it_is_not_read_as_live(): void
    {
        $status = app(ErpMasterSyncStatus::class);
        $status->failed('Undefined constant App\\Models\\ErpEmployee::STATUS_TERMINATED');

        $line = $status->line();

        $this->assertStringContainsString('failed at', $line);
        $this->assertStringContainsString(now()->format('Y-m-d'), $line);
        $this->assertStringContainsString('STATUS_TERMINATED', $line);
    }

    private function localEmployee(int $id, string $name): ErpEmployee
    {
        return ErpEmployee::query()->create([
            'erp_employee_id' => $id,
            'emp_id' => 'emp-'.$id,
            'pin' => $id,
            'name' => $name,
            'sector_id' => 1,
            'employment_status' => ErpEmployee::STATUS_APPROVED,
            'synced_at' => now()->subDay(),
        ]);
    }
}
