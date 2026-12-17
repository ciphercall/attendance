<?php

namespace App\Console\Commands;

use App\Models\AttendanceDevice;
use App\Models\HikvisionDevice;
use App\Services\Hikvision\HikvisionCommandQueue;
use App\Services\Hikvision\HikvisionDeviceResolver;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

class HikvisionPullEvents extends Command
{
    protected $signature = 'hikvision:pull-events
        {--device= : Comma-separated Hikvision device ids (default: every approved device)}
        {--days= : Pull events from the last N days}
        {--from= : Window start (Y-m-d H:i:s or ISO-8601)}
        {--to= : Window end (Y-m-d H:i:s or ISO-8601)}
        {--pretend : Print the window without queueing anything}';

    protected $description = 'Queue an access-event pull from the device log (works when push is broken)';

    public function handle(HikvisionCommandQueue $queue): int
    {
        if (! config('hikvision.events.pull_enabled', true)) {
            $this->info('Hikvision event pull is disabled (hikvision.events.pull_enabled).');

            return self::SUCCESS;
        }

        $devices = $this->targets();

        if ($devices->isEmpty()) {
            $this->warn('No approved Hikvision device matched. Approve the device with a sector first.');

            return self::SUCCESS;
        }

        $pretend = (bool) $this->option('pretend');
        $queued = 0;

        foreach ($devices as $device) {
            [$start, $end] = $this->window($device);

            $this->line(sprintf(
                '%s %s window %s .. %s',
                $pretend ? '[pretend]' : 'pull',
                $device->device_id,
                $start->toDateTimeString(),
                $end->toDateTimeString()
            ));

            if ($pretend) {
                continue;
            }

            $queue->queueEventQuery($device, $start->toIso8601String(), $end->toIso8601String());

            $settings = (array) ($device->settings ?? []);
            $settings['last_event_pull_at'] = Carbon::now()->toIso8601String();
            $device->settings = $settings;
            $device->save();

            $queued++;
        }

        $this->info(sprintf(
            '%s: %d device(s), %d query(ies) queued',
            $pretend ? 'Preview' : 'Done',
            $devices->count(),
            $queued
        ));

        return self::SUCCESS;
    }

    /**
     * @return \Illuminate\Support\Collection<int, HikvisionDevice>
     */
    private function targets()
    {
        $query = HikvisionDevice::query()->orderBy('id');

        $ids = $this->option('device');
        if (is_string($ids) && trim($ids) !== '') {
            $list = array_values(array_filter(array_map('intval', explode(',', $ids))));

            return $query->whereIn('id', $list)->get();
        }

        $approved = AttendanceDevice::query()
            ->where('device_type', 'hikvision')
            ->where('status', 'approved')
            ->get();

        $resolver = app(HikvisionDeviceResolver::class);
        $deviceIds = [];
        foreach ($approved as $attendanceDevice) {
            $profile = $resolver->forAttendanceDevice($attendanceDevice);
            if ($profile !== null) {
                $deviceIds[] = $profile->device_id;
            }
        }

        if ($deviceIds === []) {
            return $query->whereRaw('1 = 0')->get();
        }

        return $query->whereIn('device_id', $deviceIds)->get();
    }

    /**
     * Cursor-based window: from the last successful pull (minus an overlap that
     * absorbs clock skew) up to now. Overlap is harmless because event_hash is
     * unique, so a re-read punch collapses onto the existing row.
     *
     * @return array{0: Carbon, 1: Carbon}
     */
    private function window(HikvisionDevice $device): array
    {
        $tz = (string) config('app.timezone');
        $end = $this->parseOption('to') ?? Carbon::now($tz);

        $from = $this->parseOption('from');
        if ($from !== null) {
            return [$from, $end];
        }

        $days = $this->option('days');
        if (is_numeric($days)) {
            return [Carbon::now($tz)->subDays(max(1, (int) $days)), $end];
        }

        $settings = (array) ($device->settings ?? []);
        $last = $settings['last_event_pull_at'] ?? null;

        if (is_string($last) && trim($last) !== '') {
            try {
                $overlap = max(0, (int) config('hikvision.events.pull_overlap_minutes', 5));

                return [Carbon::parse($last, $tz)->subMinutes($overlap), $end];
            } catch (\Throwable) {
                // fall through to the default window
            }
        }

        $defaultDays = max(1, (int) config('hikvision.events.pull_days', 1));

        return [Carbon::now($tz)->subDays($defaultDays), $end];
    }

    private function parseOption(string $name): ?Carbon
    {
        $value = $this->option($name);
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        try {
            return Carbon::parse($value, (string) config('app.timezone'));
        } catch (\Throwable) {
            return null;
        }
    }
}
