<?php

namespace App\Console\Commands;

use App\Models\AttendanceDevice;
use App\Models\HikvisionAccessEvent;
use App\Models\HikvisionDevice;
use App\Models\HikvisionDeviceCommand;
use App\Services\Hikvision\HikvisionDeviceRegistryService;
use App\Services\Hikvision\HikvisionDeviceResolver;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * One screen that answers "why is this terminal not producing attendance?".
 * Every gate the ingestion path applies is printed with its current value.
 */
class HikvisionDoctor extends Command
{
    protected $signature = 'hikvision:doctor
        {--device= : Device devid or serial (omit for every Hikvision device)}
        {--events=10 : Recent events to show per device}';

    protected $description = 'Explain why a Hikvision terminal is or is not producing attendance';

    public function handle(HikvisionDeviceResolver $resolver, HikvisionDeviceRegistryService $registry): int
    {
        $devices = $this->devices();

        if ($devices->isEmpty()) {
            $this->error('No Hikvision device matched.');

            return self::FAILURE;
        }

        $eventLimit = max(1, (int) $this->option('events'));

        foreach ($devices as $device) {
            $this->renderDevice($device, $resolver, $registry, $eventLimit);
        }

        return self::SUCCESS;
    }

    private function renderDevice(
        HikvisionDevice $device,
        HikvisionDeviceResolver $resolver,
        HikvisionDeviceRegistryService $registry,
        int $eventLimit
    ): void {
        $pointerBefore = $device->attendance_device_id;
        $attendance = $resolver->attendanceDevice($device);
        $device->refresh();

        $this->newLine();
        $this->info('Device '.$device->device_id);

        $this->table(['Check', 'Value'], [
            ['hikvision row', 'id='.$device->id.' status='.$device->status.' last_seen='.($device->last_seen_at ?? '—')],
            ['registry link', $this->linkState($attendance, $pointerBefore, $device)],
            ['approval gate', $registry->approvedWithSector($device) ? 'OPEN — punches become attendance' : 'BLOCKED — device_not_approved'],
            ['roster', $device->deviceUserCount().' user(s) in hikvision_device_users'],
            ['outbox', $this->outboxSummary($device->device_id)],
        ]);

        $events = HikvisionAccessEvent::query()
            ->where('device_id', $device->device_id)
            ->orderByDesc('event_time')
            ->limit($eventLimit)
            ->get(['event_time', 'employee_no', 'employee_id', 'major_type', 'minor_type', 'event_category', 'in_out_status', 'skip_reason']);

        if ($events->isEmpty()) {
            $this->warn('No events received from this terminal in the retained window.');

            return;
        }

        $this->line('Last '.$events->count().' event(s):');
        $this->table(
            ['Time', 'Employee No', 'Employee ID', 'Major/Minor', 'Category', 'In/Out', 'Skip reason'],
            $events->map(fn (HikvisionAccessEvent $event): array => [
                (string) $event->event_time,
                (string) ($event->employee_no ?? '—'),
                $event->employee_id !== null ? (string) $event->employee_id : 'unmapped',
                $event->major_type.'/'.$event->minor_type,
                (string) $event->event_category,
                $event->in_out_status === 0 ? 'In' : ($event->in_out_status === 1 ? 'Out' : 'Auto'),
                (string) ($event->skip_reason ?? 'recorded'),
            ])->all()
        );

        $this->renderAttendance($events);

        foreach ($this->diagnostics($device, $attendance, $events) as $warning) {
            $this->warn($warning);
        }
    }

    private function linkState(?AttendanceDevice $attendance, mixed $pointerBefore, HikvisionDevice $device): string
    {
        if ($attendance === null) {
            return 'NO registry row for '.$device->device_id.' (pointer='.($pointerBefore ?? 'null').')';
        }

        $healed = (int) $pointerBefore !== (int) $attendance->id ? ' (pointer healed)' : '';

        return 'id='.$attendance->id.' status='.$attendance->status.' sector='.($attendance->sector_id ?? '—').$healed;
    }

    private function outboxSummary(string $deviceId): string
    {
        $counts = HikvisionDeviceCommand::query()
            ->where('device_id', $deviceId)
            ->selectRaw('status, count(*) as aggregate')
            ->groupBy('status')
            ->pluck('aggregate', 'status');

        if ($counts->isEmpty()) {
            return 'no commands ever queued';
        }

        return collect($counts)->map(fn ($count, $status): string => $status.'='.$count)->implode(' ');
    }

    private function renderAttendance($events): void
    {
        $employeeIds = $events->pluck('employee_id')->filter()->unique()->values()->all();

        if ($employeeIds === []) {
            $this->warn('Every shown event is unmapped — no attendance can exist for them.');

            return;
        }

        $rows = DB::table('new_attendance_requests')
            ->whereIn('employee_id', $employeeIds)
            ->orderByDesc('request_date')
            ->limit(5)
            ->get(['request_date', 'employee_id', 'requested_in_time', 'requested_out_time', 'device_identifier', 'device_type', 'sector_id', 'device_sector_id']);

        if ($rows->isEmpty()) {
            $this->warn('No attendance rows for the mapped employee(s).');

            return;
        }

        $this->line('Latest attendance rows for the mapped employee(s):');
        $this->table(
            ['Date', 'Employee', 'In', 'Out', 'Device', 'Type', 'Sector', 'Device sector'],
            $rows->map(fn (object $row): array => [
                (string) $row->request_date,
                (string) $row->employee_id,
                (string) ($row->requested_in_time ?? '—'),
                (string) ($row->requested_out_time ?? '—'),
                (string) ($row->device_identifier ?? '—'),
                (string) ($row->device_type ?? '—'),
                (string) ($row->sector_id ?? '—'),
                (string) ($row->device_sector_id ?? '—'),
            ])->all()
        );
    }

    /**
     * @return list<string>
     */
    private function diagnostics(HikvisionDevice $device, ?AttendanceDevice $attendance, $events): array
    {
        $warnings = [];

        if ($attendance === null) {
            $warnings[] = 'No attendance registry row: the terminal cannot be approved, so every punch is dropped.';
        } elseif ($attendance->status !== 'approved') {
            $warnings[] = 'Registry status is '.$attendance->status.': approve it on Attendance Devices.';
        } elseif ((int) $attendance->sector_id <= 0) {
            $warnings[] = 'Registry row has no sector: re-approve the device with a sector.';
        }

        if ($device->deviceUserCount() === 0) {
            $warnings[] = 'No users are enrolled through this app. Push them from Device User Sync; until then the terminal only emits unbound auth events.';
        }

        $skipped = $events->whereNotNull('skip_reason')->groupBy('skip_reason');
        foreach ($skipped as $reason => $group) {
            $warnings[] = $group->count().' recent event(s) skipped: '.$reason;
        }

        $unmapped = $events->whereNull('employee_id')->count();
        if ($unmapped > 0) {
            $warnings[] = $unmapped.' recent event(s) have no employee number — the user is not enrolled on this terminal or was enrolled with a number that is not an ERP employee.';
        }

        return $warnings;
    }

    /**
     * @return \Illuminate\Support\Collection<int, HikvisionDevice>
     */
    private function devices()
    {
        $query = HikvisionDevice::query()->orderBy('device_id');
        $needle = trim((string) $this->option('device'));

        if ($needle !== '') {
            $query->where(function ($builder) use ($needle): void {
                $builder->where('device_id', $needle)->orWhere('serial_no', $needle);
            });
        }

        return $query->get();
    }
}
