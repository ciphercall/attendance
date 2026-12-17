<?php

namespace App\Console\Commands;

use App\Services\Marketing\MarketingCompanySyncService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Fills gaps in the local company master from the Sales master.
 *
 * Local rows always win — see {@see MarketingCompanySyncService}. `--pretend`
 * names the companies that were protected so the first real run can be reviewed
 * rather than trusted.
 */
class MarketingSyncCompanies extends Command
{
    protected $signature = 'marketing:sync-companies
        {--pretend : Show what would change without writing}
        {--force : Apply changes (required when not using --pretend)}';

    protected $description = 'Add Sales companies that the local company master does not already hold';

    public function handle(MarketingCompanySyncService $sync): int
    {
        $pretend = (bool) $this->option('pretend');
        $force = (bool) $this->option('force');

        if (! $pretend && ! $force) {
            $this->error('Refusing to write without --force. Use --pretend to preview first.');

            return self::FAILURE;
        }

        try {
            $stats = $sync->sync($pretend);
        } catch (Throwable $exception) {
            $this->error('Company sync failed: '.$exception->getMessage());

            return self::FAILURE;
        }

        $this->info(($pretend ? 'Pretend: ' : 'Applied: ').$sync->summary($stats));

        // Named rather than counted: "12 kept" does not let anyone check that
        // the right twelve were protected.
        if ($stats['conflicting'] !== []) {
            $this->line('Local rows kept unchanged:');
            foreach ($stats['conflicting'] as $name) {
                $this->line('  - '.$name);
            }
        }

        if ($stats['created_names'] !== []) {
            $this->line($pretend ? 'Would add:' : 'Added:');
            foreach ($stats['created_names'] as $name) {
                $this->line('  + '.$name);
            }
        }

        if (! $pretend) {
            Log::info('marketing:sync-companies finished', $stats);
        }

        return self::SUCCESS;
    }
}