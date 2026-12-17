<?php

namespace App\Console\Commands;

use App\Models\HikvisionDeviceCommand;
use App\Models\HikvisionRawLog;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

class HikvisionPrune extends Command
{
    protected $signature = 'hikvision:prune
        {--days= : Raw-log retention in days}
        {--force : Run even when pruning is disabled in config}';

    protected $description = 'Prune Hikvision raw logs and expire stale device commands';

    public function handle(): int
    {
        if (! config('hikvision.raw_logs.prune_enabled', true) && ! $this->option('force')) {
            $this->info('Hikvision pruning is disabled (HIKVISION_PRUNE_ENABLED=false). Use --force to run once.');

            return self::SUCCESS;
        }

        $days = max(1, (int) ($this->option('days') ?: config('hikvision.raw_logs.retention_days', 30)));
        $cutoff = Carbon::now()->subDays($days);

        $logs = HikvisionRawLog::query()->where('created_at', '<', $cutoff)->delete();

        $ttl = max(1, (int) config('hikvision.commands.ttl_minutes', 120));
        $expired = HikvisionDeviceCommand::query()
            ->whereIn('status', ['pending', 'sent'])
            ->where('created_at', '<', Carbon::now()->subMinutes($ttl))
            ->update([
                'status' => 'failed',
                'error' => 'Expired before the device collected the command.',
                'updated_at' => Carbon::now(),
            ]);

        // Without this the failed bucket grows forever and the sync page reports a
        // six-figure backlog that no operator can act on.
        $commandRetention = max(1, (int) config('hikvision.commands.retention_days', 7));
        $prunedFailed = HikvisionDeviceCommand::query()
            ->where('status', 'failed')
            ->where('updated_at', '<', Carbon::now()->subDays($commandRetention))
            ->delete();
        $prunedAcked = HikvisionDeviceCommand::query()
            ->whereIn('status', ['acked'])
            ->where('updated_at', '<', Carbon::now()->subDays(30))
            ->delete();

        $this->info(sprintf(
            'Deleted %d raw log(s); expired %d command(s); pruned %d failed and %d old acked command(s).',
            $logs,
            $expired,
            $prunedFailed,
            $prunedAcked
        ));

        return self::SUCCESS;
    }
}
