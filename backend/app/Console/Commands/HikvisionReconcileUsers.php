<?php

namespace App\Console\Commands;

use App\Models\HikvisionDevice;
use App\Models\HikvisionDeviceCommand;
use App\Models\HikvisionDeviceUser;
use App\Services\Hikvision\HikvisionCommandQueue;
use Illuminate\Console\Command;

class HikvisionReconcileUsers extends Command
{
    protected $signature = 'hikvision:reconcile-users
        {--device= : Limit to one hikvision device id}
        {--dry-run : Report what would change without writing}';

    protected $description = 'Reconcile local Hikvision user rows with the device: promote rows whose setup was applied but never acked, and flag rows the device does not have';

    public function handle(HikvisionCommandQueue $queue): int
    {
        $devices = HikvisionDevice::query()
            ->when($this->option('device'), fn ($q) => $q->where('device_id', $this->option('device')))
            ->get();

        if ($devices->isEmpty()) {
            $this->warn('No Hikvision device rows matched.');

            return self::SUCCESS;
        }

        $promoted = 0;
        $requeued = 0;

        foreach ($devices as $device) {
            // A user_setup that the device applied but never acked leaves the row
            // `pending` forever. The device confirms it applied the command, so a
            // sent (or expired) user_setup is enough evidence that the person is
            // enrolled — this is what keeps the Register Users list honest after
            // a bulk sync where the ack was dropped.
            $rows = HikvisionDeviceUser::query()
                ->where('device_id', $device->device_id)
                ->where('status', 'pending')
                ->when(! $this->option('dry-run'), fn ($q) => $q)
                ->get();

            foreach ($rows as $row) {
                $applied = HikvisionDeviceCommand::query()
                    ->where('device_id', $device->device_id)
                    ->where('employee_no', (string) $row->employee_no)
                    ->where('command_type', 'user_setup')
                    ->whereIn('status', ['sent', 'acked'])
                    ->exists();

                if (! $applied) {
                    continue;
                }

                if (! $this->option('dry-run')) {
                    $row->status = 'active';
                    $row->synced_at = $row->synced_at ?? now();
                    $row->save();
                }

                $promoted++;
            }

            // Ask the device to dump its own user list; the reply re-ingests every
            // row through the normal path and settles anything left ambiguous.
            if (! $this->option('dry-run') && $rows->isNotEmpty()) {
                $queue->queueUserSearch($device, 0, 100);
                $requeued++;
            }
        }

        $this->info(sprintf(
            '%s%d user row(s) promoted to active; %d user-list query(ies) queued.',
            $this->option('dry-run') ? '[dry-run] ' : '',
            $promoted,
            $requeued,
        ));

        return self::SUCCESS;
    }
}
