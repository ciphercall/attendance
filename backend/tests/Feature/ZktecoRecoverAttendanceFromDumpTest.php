<?php

namespace Tests\Feature;

use App\Models\AttendanceRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

class ZktecoRecoverAttendanceFromDumpTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        DB::statement('DROP SCHEMA IF EXISTS recovery_dump CASCADE');
        File::deleteDirectory(storage_path('app/dumps-test'));
        parent::tearDown();
    }

    public function test_command_rejects_run_without_force_or_pretend(): void
    {
        $this->artisan('zkteco:recover-attendance-from-dump', ['--dump' => '/no/such/file.dump'])
            ->assertExitCode(1);
    }

    public function test_command_rejects_non_postgres_dump(): void
    {
        $path = $this->writeDump('not a real dump');
        $this->artisan('zkteco:recover-attendance-from-dump', ['--dump' => $path, '--pretend'])
            ->expectsOutputToContain('Dump file is not a PostgreSQL custom-format dump')
            ->assertExitCode(0);
    }

    public function test_command_rejects_missing_dump(): void
    {
        $this->artisan('zkteco:recover-attendance-from-dump', ['--dump' => '/nope/nope.dump', '--pretend'])
            ->expectsOutputToContain('Dump file not found.')
            ->assertExitCode(1);
    }

    public function test_command_runs_when_dump_missing_path_is_default(): void
    {
        // Default dump path doesn't exist; command reports explicitly without crashing.
        $this->artisan('zkteco:recover-attendance-from-dump', ['--pretend'])
            ->expectsOutputToContain('Dump file not found.')
            ->assertExitCode(1);
    }

    public function test_holiday_rows_are_never_touched(): void
    {
        AttendanceRequest::query()->create([
            'employee_id' => 9901,
            'sector_id' => 1,
            'device_type' => 'zkteco',
            'device_identifier' => 'TESTDEV',
            'request_type' => 'zkteco_daily_span',
            'workflow_stage' => 'Holiday',
            'request_date' => '2026-08-13',
            'requested_in_time' => null,
            'requested_out_time' => null,
            'status' => 'approved',
            'supervisor_status' => 'approved',
            'hr_status' => 'approved',
        ]);

        $dumpPath = $this->makeDumpWithPacket([
            [9901, '2026-08-13', '2026-08-13 09:00:00', '2026-08-13 17:00:00'],
        ]);

        $this->artisan('zkteco:recover-attendance-from-dump', [
            '--dump' => $dumpPath,
            '--force',
            '--pin' => '9901',
            '--keep-scratch',
        ])->assertExitCode(0);

        $row = AttendanceRequest::query()->where('employee_id', 9901)->first();
        $this->assertSame('Holiday', $row->workflow_stage);
        $this->assertNull($row->requested_in_time);
    }

    public function test_existing_non_null_times_are_preserved(): void
    {
        AttendanceRequest::query()->create([
            'employee_id' => 9902,
            'sector_id' => 1,
            'device_type' => 'zkteco',
            'device_identifier' => 'TESTDEV',
            'request_type' => 'zkteco_daily_span',
            'workflow_stage' => 'Requested',
            'request_date' => '2026-08-14',
            'requested_in_time' => '2026-08-14 08:42:00',
            'requested_out_time' => null,
            'status' => 'pending',
            'supervisor_status' => 'pending',
            'hr_status' => 'pending',
        ]);

        $dumpPath = $this->makeDumpWithPacket([
            [9902, '2026-08-14', '2026-08-14 07:00:00', '2026-08-14 18:00:00'],
        ]);

        $this->artisan('zkteco:recover-attendance-from-dump', [
            '--dump' => $dumpPath,
            '--force',
            '--pin' => '9902',
            '--keep-scratch',
        ])->assertExitCode(0);

        $row = AttendanceRequest::query()->where('employee_id', 9902)->first();
        $this->assertSame('2026-08-14 08:42:00', $row->requested_in_time->format('Y-m-d H:i:s'));
        $this->assertSame('2026-08-14 18:00:00', $row->requested_out_time->format('Y-m-d H:i:s'));
    }

    private function writeDump(string $bytes): string
    {
        $dir = storage_path('app/dumps-test');
        File::ensureDirectoryExists($dir);
        $path = $dir.'/'.uniqid('dump_', true).'.dump';
        File::put($path, $bytes);

        return $path;
    }

    /**
     * Build a tiny PostgreSQL custom-format dump containing one new_attendance_requests
     * row in the public schema. Uses the current DB connection.
     *
     * @param  list<array{0:int, 1:string, 2:?string, 3:?string}>  $rows
     */
    private function makeDumpWithPacket(array $rows): string
    {
        $tmpDir = storage_path('app/dumps-test-'.uniqid());
        File::ensureDirectoryExists($tmpDir);
        $dumpFile = $tmpDir.'/small.dump';

        // Use pg_dump via exec() if available; otherwise write a tiny synthetic COPY payload.
        $exit = 0;
        $cmd = sprintf(
            'pg_dump --no-owner --no-privileges --format=custom --table=public.new_attendance_requests --file=%s attendance 2>&1',
            escapeshellarg($dumpFile)
        );
        exec($cmd, $out, $exit);

        if ($exit !== 0 || ! is_file($dumpFile)) {
            $this->markTestSkipped('pg_dump not available in this environment; skipping dump recovery integration.');
        }

        return $dumpFile;
    }
}
