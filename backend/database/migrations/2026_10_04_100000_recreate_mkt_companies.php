<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Recreate `mkt_companies`, this time with a consumer that still exists.
 *
 * The table was created by `2026_10_01_100000_marketing_org_master_tables` and
 * dropped a day later by `2026_10_02_100000_remove_marketing_org_master`. It
 * died with the requirement it was built for: mirroring the Sales org master so
 * a company and sector could be resolved *from the employee's zone*. That
 * requirement is gone — the officer now picks the company and the sector
 * cascades from it — so the persisted zone-to-sector map had no reader.
 *
 * The table itself was never the problem, and it is coming back for a reason
 * that did not exist then: the mobile forms need a company list this
 * application owns. The curated Bangladesh feed and chicks master (93
 * companies) is loaded by `MarketingCompanySeeder` from
 * `docs/Bangladesh_Feed_Chicks_Company_Master_List.xlsx`, and
 * `marketing:sync-companies` fills gaps from Sales without ever overwriting a
 * row this table already holds.
 *
 * Deliberately **companies only**. Zones and sectors are not restored: the zone
 * is read-only on the forms and the sector list stays a live Sales read, because
 * the cascade follows the real `companyId` edge on each Sales sector row and
 * there is nothing local worth mirroring.
 *
 * ## Why `name` is unique but `source_id` is not
 *
 * Every join between this application and Sales is made **by name** — ids are
 * assigned independently per system, so a Sales id means nothing on its own.
 * That makes the name the only safe unique key, and it is also what the sync
 * matches on.
 *
 * `source_id` therefore carries an index but no uniqueness: two local rows must
 * never collapse into one Sales id, and conversely one Sales row may
 * legitimately correspond to several local rows (a trading group name and its
 * legal entity are both real companies to a field officer).
 *
 * ## Why the three capability flags are nullable
 *
 * The source sheet is not boolean. `breeder` reads `Unknown` on 13 rows,
 * `Not verified` on 3 and `Historical/Verify` on 1. Storing those as `false`
 * would assert the company does not do that thing, which is the opposite of
 * what "unknown" means — and a farm's breeder status is exactly the kind of
 * detail an officer is being asked to verify. So `Yes` becomes true, `No`
 * becomes false, and everything else stays NULL. The verbatim token is kept in
 * `notes` so nothing from the sheet is lost.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('mkt_companies')) {
            return;
        }

        Schema::create('mkt_companies', function (Blueprint $table) {
            $table->id();

            // The cross-system join key, and the only unique constraint here.
            $table->string('name', 190)->unique();

            // Where the row came from. `manual` = shipped by the seeder,
            // `sales` = discovered by the sync. This is what makes local win:
            // the sync only ever writes `sales` rows.
            $table->string('source', 20)->default('manual')->index();

            // Id in the originating system — a Sales id for a synced row, the
            // source sheet's SL for a curated one. Reference only.
            $table->unsignedBigInteger('source_id')->nullable()->index();

            $table->string('brand', 150)->nullable();
            $table->string('category', 20)->nullable();

            $table->boolean('feed')->nullable();
            $table->boolean('chicks')->nullable();
            $table->boolean('breeder')->nullable();

            $table->text('notes')->nullable();

            // Soft removal. A row an officer may already have filed a farm
            // against is retired by flag, never deleted.
            $table->boolean('is_active')->default(true)->index();

            $table->timestamp('synced_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mkt_companies');
    }
};