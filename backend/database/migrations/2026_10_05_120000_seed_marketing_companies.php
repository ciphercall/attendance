<?php

use Database\Seeders\MarketingCompanySeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

/**
 * Load the curated company master wherever this application runs.
 *
 * `mkt_companies` is reference data: the 93 rows live in the repository
 * (`database/seeders/data/marketing_companies.json`) and are not something
 * an operator curates through the UI. A table with committed, non-optional
 * contents belongs in a migration rather than only in a seeder, because
 * `db:seed` is not part of the production update path.
 *
 * Concretely: the production stack's updater container (`auto-update.sh`)
 * pulls `main` and runs `php artisan migrate --force` on every apply, and
 * nothing else. It never runs `db:seed`, so a seeder-only master reached
 * local development and every test suite while the live database answered
 * `/marketing/context` with zero curated companies. Routing the data
 * through a migration means the pipeline that already deploys code also
 * deploys this data — on the server, with no manual step.
 *
 * Re-running is safe and expected. The seeder upserts by name, only ever
 * writes `source = 'manual'` rows, never deletes, and never re-enables a
 * company that was retired — so a later correction to the sheet still
 * reaches the database by running `db:seed --class=MarketingCompanySeeder`,
 * and this migration cannot clobber a local decision.
 */
return new class extends Migration
{
    public function up(): void
    {
        // The sibling migration creates the table; if it was rolled back or
        // never ran, there is nothing to fill.
        if (! Schema::hasTable('mkt_companies')) {
            return;
        }

        // Deliberately invoked rather than duplicated: the seeder is the one
        // place the JSON is read and the upsert rules live, so a
        // migration-time load and a `db:seed` load cannot drift apart.
        $seeder = new MarketingCompanySeeder();
        $seeder->setContainer(app());
        $seeder->run();
    }

    public function down(): void
    {
        // Reference data, deliberately not removed. A row may be referenced
        // by a `company_id` an officer already filed against a farm, dealer
        // or market, and the table's own migration is the place that drops
        // it — losing the names while records point at them is worse than
        // leaving them.
    }
};
