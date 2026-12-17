<?php

namespace App\Services\Hikvision;

use App\Models\AttendanceDevice;
use App\Models\HikvisionAccessEvent;
use App\Models\HikvisionDevice;
use App\Models\HikvisionDeviceCommand;

/**
 * Answers "why is this terminal not syncing / not producing attendance?".
 *
 * Shared by the `hikvision:doctor` command and the Device User Sync page, so the
 * console and the fix button can never disagree. Resolving the device through
 * the resolver also heals a stale registry pointer, which is the repair half.
 */
class HikvisionDeviceDiagnosis
{
    public function __construct(
        private HikvisionDeviceResolver $resolver,
        private HikvisionDeviceRegistryService $registry,
    ) {}

    /**
     * Diagnose a terminal as selected on the Device User Sync page.
     *
     * @return array<string, mixed>
     */
    public function forAttendanceDevice(AttendanceDevice $device, int $eventLimit = 5): array
    {
        $hikvision = $this->resolver->forAttendanceDevice($device);
        $healed = $this->resolver->healedOnForAttendanceDevice();

        if ($hikvision === null) {
            return [
                'device_id' => (string) ($device->device_identifier ?? $device->device_sn ?? ''),
                'hikvision_id' => null,
                'status' => (string) $device->status,
                'last_seen' => $device->last_seen_at?->format('Y-m-d H:i:s'),
                'registry_id' => (int) $device->id,
                'registry_status' => (string) $device->status,
                'sector_id' => $device->sector_id,
                'link' => 'no_hikvision_row',
                'approved' => false,
                'roster' => 0,
                'outbox' => [],
                'events' => [],
                'verdict' => 'No Hikvision registry row',
                'action' => 'The terminal has not completed PushSDK registration (AuthInfo). Check its server host and TLS, then look for AuthInfo rows in Hikvision Diagnostics.',
            ];
        }

        return $this->inspect($hikvision, $eventLimit, $healed);
    }

    /**
     * @return array<string, mixed>
     */
    public function inspect(HikvisionDevice $device, int $eventLimit = 5, ?bool $healed = null): array
    {
        $attendance = $this->resolver->attendanceDevice($device);
        $healedNow = $this->resolver->healedOnAttendanceDevice();
        $device->refresh();

        $link = $attendance === null
            ? 'missing'
            : (($healed ?? $healedNow) ? 'healed' : 'ok');

        $approved = $this->registry->approvedWithSector($device);
        $roster = $device->deviceUserCount();
        $outbox = $this->outbox($device->device_id);
        $events = $this->events($device->device_id, $eventLimit);

        [$verdict, $action] = $this->verdict($link, $approved, $roster, $outbox, $events);

        return [
            'device_id' => (string) $device->device_id,
            'hikvision_id' => (int) $device->id,
            'status' => (string) $device->status,
            'last_seen' => $device->last_seen_at?->format('Y-m-d H:i:s'),
            'registry_id' => $attendance?->id,
            'registry_status' => $attendance?->status,
            'sector_id' => $attendance?->sector_id,
            'link' => $link,
            'approved' => $approved,
            'roster' => $roster,
            'outbox' => $outbox,
            'events' => $events,
            'verdict' => $verdict,
            'action' => $action,
        ];
    }

    /**
     * @return array<string, int>
     */
    private function outbox(string $deviceId): array
    {
        return HikvisionDeviceCommand::query()
            ->where('device_id', $deviceId)
            ->selectRaw('status, count(*) as aggregate')
            ->groupBy('status')
            ->pluck('aggregate', 'status')
            ->map(static fn ($count): int => (int) $count)
            ->all();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function events(string $deviceId, int $limit): array
    {
        return HikvisionAccessEvent::query()
            ->where('device_id', $deviceId)
            ->orderByDesc('event_time')
            ->limit(max(1, $limit))
            ->get(['event_time', 'employee_no', 'employee_id', 'major_type', 'minor_type', 'event_category', 'in_out_status', 'skip_reason'])
            ->map(static fn (HikvisionAccessEvent $event): array => [
                'event_time' => (string) $event->event_time,
                'employee_no' => $event->employee_no,
                'employee_id' => $event->employee_id,
                'major_minor' => $event->major_type.'/'.$event->minor_type,
                'category' => (string) $event->event_category,
                'in_out' => $event->in_out_status === 0 ? 'In' : ($event->in_out_status === 1 ? 'Out' : 'Auto'),
                'skip_reason' => $event->skip_reason,
            ])
            ->all();
    }

    /**
     * @param  array<string, int>  $outbox
     * @param  list<array<string, mixed>>  $events
     * @return array{0: string, 1: string}
     */
    private function verdict(string $link, bool $approved, int $roster, array $outbox, array $events): array
    {
        if ($link === 'missing') {
            return ['No registry row', 'The attendance row is not linked to a Hikvision device and no serial match was found.'];
        }

        if (! $approved) {
            return ['Approval blocked', 'Approve the terminal and assign its sector.'];
        }

        if ($roster === 0) {
            if ((int) ($outbox['failed'] ?? 0) > 0) {
                return ['Roster empty, commands failing', 'The terminal rejected the queued users; read the command results, then sync again.'];
            }

            if ((int) ($outbox['pending'] ?? 0) + (int) ($outbox['sent'] ?? 0) > 0) {
                return ['Roster empty, commands waiting', 'The terminal has not polled its commands yet.'];
            }

            return ['Roster empty', 'Run the user sync for this device; if it stays 0, every push is failing before it queues.'];
        }

        if ($events === []) {
            return ['No events', 'The roster is in place but the terminal has delivered no punches; check its PushSDK event channel.'];
        }

        $mapped = array_filter($events, static fn (array $event): bool => $event['employee_id'] !== null);
        if ($mapped === []) {
            return ['Events unmapped', 'Punches arrive but no employee number matches the ERP master; sync the roster or fix the terminal numbering.'];
        }

        return ['Healthy', 'Roster in place and mapped punches are arriving.'];
    }
}
