<?php

namespace Database\Seeders;

use App\Models\Marketing\MktCompany;
use Illuminate\Support\Facades\Cache;
use Illuminate\Database\Seeder;

/**
 * Loads the curated Bangladesh feed and chicks company master.
 *
 * The 93 rows live in `database/seeders/data/marketing_companies.json`,
 * which is generated from `docs/Bangladesh_Feed_Chicks_Company_Master_List.xlsx`
 * in the workspace docs folder. The spreadsheet is a hand-maintained
 * research source; the JSON is committed so the data is reviewable in a
 * diff and the server never has to parse a spreadsheet at runtime.
 *
 * Every row is written as `source = 'manual'`, which is what tells
 * `marketing:sync-companies` to leave it alone. Re-running is safe and
 * expected: this seeder is how a corrected sheet reaches the database.
 */
class MarketingCompanySeeder extends Seeder
{
    public function run(): void
    {
        $path = database_path('seeders/data/marketing_companies.json');

        if (! is_file($path)) {
            $this->command?->error("Company master not found at {$path}");

            return;
        }

        $rows = json_decode((string) file_get_contents($path), true);

        if (! is_array($rows)) {
            $this->command?->error('Company master JSON is not readable.');

            return;
        }

        $written = 0;
        $restored = 0;

        foreach ($rows as $row) {
            $name = trim((string) ($row['name'] ?? ''));

            if ($name === '') {
                continue;
            }

            $existing = MktCompany::query()->where('name', $name)->first();

            // Re-running must not retire a company an officer stopped using.
            // `is_active` is deliberately left alone here: seeding is not the
            // place to decide whether a company is still offered.
            $company = MktCompany::query()->updateOrCreate(
                ['name' => $name],
                [
                    'source' => 'manual',
                    'source_id' => $row['sl'] ?? null,
                    'brand' => $row['brand'] ?? null,
                    'category' => $row['category'] ?? null,
                    'feed' => $row['feed'] ?? null,
                    'chicks' => $row['chicks'] ?? null,
                    'breeder' => $row['breeder'] ?? null,
                    'notes' => $row['notes'] ?? null,
                ],
            );

            $existing === null ? $written++ : $restored++;
        }

        $this->command?->info(sprintf(
            'Marketing companies: %d written, %d already present (of %d rows).',
            $written,
            $restored,
            count($rows),
        ));

        // The mobile context endpoint caches the merged company list, so a
        // fresh seed would otherwise stay invisible to phones for up to a
        // cache TTL. The same key the sync trigger forgets.
        Cache::forget('marketing.sales_organisations');
    }
}