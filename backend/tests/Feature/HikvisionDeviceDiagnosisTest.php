<?php

namespace Tests\Feature;

use App\Models\AttendanceDevice;
use App\Models\HikvisionDevice;
use App\Services\Hikvision\HikvisionDeviceDiagnosis;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class HikvisionDeviceDiagnosisTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_reports_and_repairs_a_stale_registry_link(): void
    {
        $attendance = $this->approvedHikvision('GR-DIAG-9');
        $hikvision = HikvisionDevice::query()->create([
            'device_id' => 'GR-DIAG-9',
            'serial_no' => 'GR-DIAG-9',
            'attendance_device_id' => null,
            'status' => 'registered',
        ]);

        $report = app(HikvisionDeviceDiagnosis::class)->forAttendanceDevice($attendance);

        $this->assertSame('healed', $report['link']);
        $this->assertSame('GR-DIAG-9', $report['device_id']);
        $this->assertSame((int) $attendance->id, $report['registry_id']);
        $this->assertSame((int) $attendance->id, (int) $hikvision->fresh()->attendance_device_id);
    }

    public function test_it_reports_a_terminal_without_a_registry_row(): void
    {
        $attendance = $this->approvedHikvision('GR-DIAG-10');

        $report = app(HikvisionDeviceDiagnosis::class)->forAttendanceDevice($attendance);

        $this->assertSame('no_hikvision_row', $report['link']);
        $this->assertSame('No Hikvision registry row', $report['verdict']);
        $this->assertStringContainsString('AuthInfo', $report['action']);
    }

    public function test_a_linked_but_empty_terminal_points_at_the_user_sync(): void
    {
        $attendance = $this->approvedHikvision('GR-DIAG-11');
        HikvisionDevice::query()->create([
            'device_id' => 'GR-DIAG-11',
            'serial_no' => 'GR-DIAG-11',
            'attendance_device_id' => $attendance->id,
            'status' => 'registered',
        ]);

        $report = app(HikvisionDeviceDiagnosis::class)->forAttendanceDevice($attendance);

        $this->assertSame('ok', $report['link']);
        $this->assertSame(0, $report['roster']);
        $this->assertSame('Roster empty', $report['verdict']);
    }

    private function approvedHikvision(string $identifier): AttendanceDevice
    {
        return AttendanceDevice::query()->create([
            'device_type' => 'hikvision',
            'device_sn' => $identifier,
            'device_identifier' => $identifier,
            'device_name' => 'Diagnosis Fixture',
            'sector_id' => 1,
            'status' => 'approved',
            'model' => 'DS-K1T',
        ]);
    }
}
