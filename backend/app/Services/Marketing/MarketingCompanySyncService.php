<?php

namespace App\Services\Marketing;

use App\Models\Marketing\MktCompany;
use Illuminate\Support\Facades\Log;

/**
 * Fills gaps in the local company master from Sales.
 *
 * **The rule this exists to enforce: local wins.** A company this application
 * already holds is never touched by a sync — not its name, not its flags, and
 * not its `synced_at`. Only names it has never seen are inserted.
 *
 * That matters because the curated rows carry information Sales does not have.
 * The Bangladesh master records whether a company runs feed, a hatchery or a
 * breeder operation, and records `Unknown` honestly where the source research
 * was inconclusive. An upstream row knows only an id and a display name, so
 * letting one overwrite a curated row would silently replace real data with a
 * thinner version of it.
 *
 * Nothing is ever deleted either. A company present upstream but absent here
 * may already be referenced by a `company_id` the app wrote, and there is no
 * foreign key to catch that.
 *
 * Matching is by **normalised name**, because ids are assigned independently by
 * each system and a Sales id means nothing on its own.
 */
class MarketingCompanySyncService
{
    public function __construct(private readonly SalesApiClient $sales) {}

    /**
     * @return array{
     *     created: int,
     *     skipped_local: int,
     *     local_total: int,
     *     sales_total: int,
     *     conflicting: array<int, string>,
     *     sales_enabled: bool,
     *     sales_error: string|null,
     *     created_names: array<int, string>
     * }
     */
    public function sync(bool $pretend = false): array
    {
        $local = MktCompany::query()->get();

        // Keyed by the same normalisation the model and the Sales client use, so
        // all three agree on what "the same company" means.
        $known = [];
        foreach ($local as $company) {
            $known[MktCompany::normalise((string) $company->name)] = true;
        }

        $stats = [
            'created' => 0,
            'skipped_local' => 0,
            'local_total' => $local->count(),
            'sales_total' => 0,
            'conflicting' => [],
            'sales_enabled' => $this->sales->isEnabled(),
            'sales_error' => null,
            'created_names' => [],
        ];

        if (! $stats['sales_enabled']) {
            $stats['sales_error'] = 'Sales API is disabled; nothing was read.';

            return $stats;
        }

        try {
            ['companies' => $salesCompanies] = $this->sales->companiesAndSectors();
        } catch (\Throwable $exception) {
            // Reported rather than thrown: a failed upstream read must leave the
            // local master exactly as it was, and the caller decides whether
            // that is fatal.
            Log::error('Marketing company sync could not read Sales', [
                'message' => $exception->getMessage(),
            ]);

            $stats['sales_error'] = 'Sales could not be read: '.$exception->getMessage();

            return $stats;
        }

        $stats['sales_total'] = $salesCompanies->count();
        // Sales names already handled in this run. Seeded empty on purpose: a
        // name matching a local row is reported as protected rather than
        // skipped as a duplicate, and two upstream rows spelling one company
        // differently must not both insert — the unique index on `name` would
        // reject the second and abort the sync mid-loop.
        $seen = [];

        foreach ($salesCompanies as $row) {
            $name = trim((string) ($row['name'] ?? ''));
            $salesId = (int) ($row['id'] ?? 0);

            if ($name === '' || $salesId <= 0) {
                continue;
            }

            $key = MktCompany::normalise($name);

            // Already present locally — this is the conflict the feature is
            // built around. Reported so the run is auditable, then left alone.
            if (isset($known[$key])) {
                $stats['skipped_local']++;
                $stats['conflicting'][] = $name;
                continue;
            }

            // A second upstream row normalising to a name already handled in
            // this run.
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;

            $stats['created']++;
            $stats['created_names'][] = $name;

            if ($pretend) {
                continue;
            }

            MktCompany::query()->create([
                'name' => $name,
                'source' => 'sales',
                'source_id' => $salesId,
                'synced_at' => now(),
            ]);
        }

        return $stats;
    }

    /**
     * One line for an admin, or a flash banner.
     *
     * `skipped_local` is named explicitly because it is the number that proves
     * the local-wins rule held — a bare "synced" would say nothing about it.
     *
     * @param  array<string, mixed>  $stats
     */
    public function summary(array $stats): string
    {
        if (! empty($stats['sales_error'])) {
            return 'Company sync did not run. '.$stats['sales_error'];
        }

        return sprintf(
            'Companies synced: %d added from Sales, %d local kept unchanged (%d local, %d in Sales).',
            $stats['created'] ?? 0,
            $stats['skipped_local'] ?? 0,
            $stats['local_total'] ?? 0,
            $stats['sales_total'] ?? 0,
        );
    }
}