<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Add the two columns the standalone Add Farm screen collects.
 *
 * Both are additive and nullable, so existing party rows — farms included — are
 * left valid with no backfill. `visit_type` is indexed because the farm list and
 * the web reports will want to split regular farms from model farms, and a
 * sequential scan over `mkt_parties` is what that would otherwise become.
 *
 * `visit_type` is stored as a string rather than a database enum for the same
 * reason `party_type` is: adding a fourth visit kind later is a code change, not
 * a `ALTER TYPE` on a live table. The allowed set is enforced by the API rule
 * (`in:regular_farm,model_farm,other_farm`).
 *
 * Note the length mismatch this avoids: `farm_type` is `string(30)` but is
 * still validated `max:80`, so a 40-character value passes validation and then
 * fails at the column. These two are declared and validated at the same width.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('mkt_parties', function (Blueprint $table) {
            $table->string('visit_type', 30)->nullable()->index();
            $table->decimal('capacity_limit', 18, 4)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('mkt_parties', function (Blueprint $table) {
            // Postgres drops the index with the column; naming it would fail on
            // a driver that does not.
            $table->dropColumn(['visit_type', 'capacity_limit']);
        });
    }
};