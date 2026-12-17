<?php

namespace App\Console\Commands;

use App\Services\Marketing\SalesApiClient;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Throwable;

/**
 * Fills `mkt_*.sector_code` on rows written before the column existed.
 *
 * The mobile app now posts HRM's `sectorCode` beside the Sales sector id and
 * name, so new rows arrive with it. Everything already in the tables does not,
 * and a report that groups by sector code cannot see those rows at all.
 *
 * The only sector master this application can read is the Sales list that
 * `/context` already serves, so that is the source. Ids are mapped first
 * because the officer picked the sector from that very list, which makes the id
 * the exact match; the normalised name is the fallback for a row whose id no
 * longer appears upstream (a sector renumbered or retired since).
 *
 * **Never** join `mkt_*.sector_id` to `erp_sectors.id`: those are two different
 * id spaces. `erp_sectors` here is HRM's mirror and its ids say nothing about
 * what Sales handed the officer — only `sector_code` is comparable.
 *
 * Only rows with `sector_code IS NULL` are touched, so the command is
 * idempotent and can be re-run after the Sales master grows. `--dry-run` writes
 * nothing at all and prints the same counts.
 *
 * Visits are matched by id only: `mkt_visits` stores no sector name, and
 * guessing one from the party would write a code the visit never recorded.
 *
 * Soft-deleted parties and visits are included on purpose — a restored row must
 * not come back with a code it should already have had. The update is a single
 * `sector_code` write through the query builder, so no model events fire and no
 * timestamp or phone-normalisation side effect is introduced.
 */
class BackfillMarketingSectorCodes extends Command
{
    protected $signature = 'marketing:backfill-sector-codes
        {--dry-run : Report what would change without writing}';

    protected $description = 'Fill the marketing sector_code columns from the Sales sector master';

    public function handle(SalesApiClient $sales): int
    {
        if (! $sales->isEnabled()) {
            $this->warn('Sales API is disabled; nothing to backfill.');

            return self::SUCCESS;
        }

        foreach (['mkt_markets', 'mkt_parties', 'mkt_visits'] as $table) {
            if (! Schema::hasTable($table) || ! Schema::hasColumn($table, 'sector_code')) {
                $this->error("{$table} has no sector_code column. Run the migrations first.");

                return self::FAILURE;
            }
        }

        try {
            $sectors = $sales->companiesAndSectors()['sectors'];
        } catch (Throwable $exception) {
            $this->error('Sales sector master could not be read: '.$exception->getMessage());

            return self::FAILURE;
        }

        [$byId, $byName] = $this->sectorLookups($sectors);

        if ($byId === []) {
            // An empty list is "unavailable", not "no sectors" — writing nothing
            // and saying so beats reporting every row as unmatched.
            $this->error('Sales returned no usable sectors; nothing to backfill.');

            return self::FAILURE;
        }

        $dryRun = (bool) $this->option('dry-run');

        $this->info(sprintf(
            '%s: %d sector ids, %d sector names from Sales.',
            $dryRun ? 'Dry run (nothing will be written)' : 'Backfilling sector codes',
            count($byId),
            count($byName)
        ));

        $failed = false;

        foreach ([
            'mkt_markets' => true,
            'mkt_parties' => true,
            'mkt_visits' => false,
        ] as $table => $matchByName) {
            if (! $this->backfillTable($table, $matchByName, $byId, $byName, $dryRun)) {
                $failed = true;
            }
        }

        if ($dryRun) {
            $this->line('Dry run complete. Re-run without --dry-run to write.');
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    /**
     * @param  array<int, int>  $byId
     * @param  array<string, int>  $byName
     */
    private function backfillTable(
        string $table,
        bool $matchByName,
        array $byId,
        array $byName,
        bool $dryRun
    ): bool {
        $columns = ['id', 'sector_id'];

        // `mkt_visits` stores no sector name; only look for one where the column
        // actually exists so the same method serves all three tables.
        if ($matchByName && Schema::hasColumn($table, 'sector_name')) {
            $columns[] = 'sector_name';
        } else {
            $matchByName = false;
        }

        $counts = [
            'pending' => 0,
            'by_id' => 0,
            'by_name' => 0,
            'unmatched' => 0,
            'updated' => 0,
        ];

        try {
            DB::table($table)
                ->whereNull('sector_code')
                ->select($columns)
                ->chunkById(500, function (Collection $rows) use (
                    $matchByName,
                    $byId,
                    $byName,
                    $dryRun,
                    &$counts
                ): void {
                    foreach ($rows as $row) {
                        $counts['pending']++;

                        $code = null;
                        $matchedBy = null;

                        $sectorId = (int) ($row->sector_id ?? 0);

                        if ($sectorId > 0 && isset($byId[$sectorId])) {
                            $code = $byId[$sectorId];
                            $matchedBy = 'by_id';
                        } elseif ($matchByName) {
                            $key = $this->normalise((string) ($row->sector_name ?? ''));

                            if ($key !== '' && isset($byName[$key])) {
                                $code = $byName[$key];
                                $matchedBy = 'by_name';
                            }
                        }

                        if ($code === null) {
                            $counts['unmatched']++;

                            continue;
                        }

                        $counts[$matchedBy]++;

                        if ($dryRun) {
                            continue;
                        }

                        DB::table($table)
                            ->where('id', $row->id)
                            ->whereNull('sector_code')
                            ->update(['sector_code' => $code]);

                        $counts['updated']++;
                    }
                });
        } catch (Throwable $exception) {
            $this->error("{$table}: ".$exception->getMessage());

            return false;
        }

        $this->line(sprintf(
            '%s: %d pending — %d by sector_id, %d by sector name, %d unmatched, %d %s',
            $table,
            $counts['pending'],
            $counts['by_id'],
            $counts['by_name'],
            $counts['unmatched'],
            $dryRun ? $counts['by_id'] + $counts['by_name'] : $counts['updated'],
            $dryRun ? 'would be updated (dry run)' : 'updated'
        ));

        if (! $dryRun && $counts['updated'] > 0) {
            Log::info('marketing:backfill-sector-codes updated rows', [
                'table' => $table,
                'updated' => $counts['updated'],
                'unmatched' => $counts['unmatched'],
            ]);
        }

        return true;
    }

    /**
     * Two lookups from the Sales sector list: by Sales id, by normalised name.
     *
     * A sector with no `sectorCode` yet is skipped — there is nothing to write.
     * Duplicate names keep the first code seen, mirroring how
     * {@see SalesApiClient::companiesAndSectors()} already de-duplicates its
     * lists by name.
     *
     * @param  Collection<int, array{id: int, name: string, sectorCode: int|null, company_id: int|null, is_sales_point: bool}>  $sectors
     * @return array{0: array<int, int>, 1: array<string, int>}
     */
    private function sectorLookups(Collection $sectors): array
    {
        $byId = [];
        $byName = [];

        foreach ($sectors as $sector) {
            $code = $sector['sectorCode'] ?? null;

            if ($code === null || (int) $code <= 0) {
                continue;
            }

            $code = (int) $code;
            $id = (int) ($sector['id'] ?? 0);

            if ($id > 0 && ! isset($byId[$id])) {
                $byId[$id] = $code;
            }

            $key = $this->normalise((string) ($sector['name'] ?? ''));

            if ($key !== '' && ! isset($byName[$key])) {
                $byName[$key] = $code;
            }
        }

        return [$byId, $byName];
    }

    private function normalise(string $value): string
    {
        return Str::of($value)->trim()->lower()->replaceMatches('/\s+/u', ' ')->value();
    }
}
