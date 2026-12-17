<?php

namespace App\Console\Commands;

use App\Models\ZktecoDeviceCommand;
use Illuminate\Console\Command;

/**
 * Operator escape hatch for a jammed outbox.
 *
 * A terminal that keeps re-delivering the same command, or that has been
 * replaced, can leave thousands of rows pending. Nothing else can retire them:
 * the poll only delivers, and expiry only covers commands it knows are stale.
 * Retiring a stuck channel by hand is what lets the terminal start talking
 * again.
 */
class ZktecoPurgeDeviceCommands extends Command
{
    protected $signature = 'zkteco:device-commands:purge
        {--device= : Device serial number to purge (omit to purge every device)}
        {--channel= : Only this delivery channel (getrequest, service_control)}
        {--status=pending : pending, sent, or both as a comma-separated list}
        {--reason=purged-by-operator : Recorded on each retired command}
        {--dry-run : Report what would be retired without changing anything}';

    protected $description = 'Retire stuck ZKTeco device commands so a jammed terminal can resume polling';

    public function handle(): int
    {
        $device = trim((string) $this->option('device'));
        $channel = trim((string) $this->option('channel'));
        $reason = trim((string) $this->option('reason'));
        $dryRun = (bool) $this->option('dry-run');

        $statuses = array_values(array_filter(array_map(
            static fn (string $status): string => trim(strtolower($status)),
            explode(',', (string) $this->option('status'))
        )));

        $allowed = ['pending', 'sent'];

        foreach ($statuses as $status) {
            if (! in_array($status, $allowed, true)) {
                $this->error(sprintf('Unsupported status "%s". Allowed: %s.', $status, implode(', ', $allowed)));

                return self::FAILURE;
            }
        }

        if ($statuses === []) {
            $statuses = ['pending'];
        }

        $query = ZktecoDeviceCommand::query()
            ->whereIn('status', $statuses)
            ->when($device !== '', fn ($builder) => $builder->where('device_sn', $device))
            ->when($channel !== '', fn ($builder) => $builder->where('channel', $channel));

        $count = (clone $query)->count();

        if ($count === 0) {
            $this->info('No matching commands to purge.');

            return self::SUCCESS;
        }

        $breakdown = (clone $query)
            ->selectRaw('device_sn, channel, count(*) as total')
            ->groupBy('device_sn', 'channel')
            ->get();

        foreach ($breakdown as $row) {
            $this->line(sprintf('%s / %s: %d', $row->device_sn, $row->channel, $row->total));
        }

        if ($dryRun) {
            $this->info(sprintf('Dry run: %d command(s) would be retired.', $count));

            return self::SUCCESS;
        }

        $reason = $reason !== '' ? '['.$reason.']' : '[purged-by-operator]';

        $retired = $query->update([
            'status' => 'failed',
            'ack_payload' => $reason,
            'acknowledged_at' => now(),
        ]);

        $this->info(sprintf('Retired %d command(s). The terminal can now poll for new work.', $retired));

        return self::SUCCESS;
    }
}
