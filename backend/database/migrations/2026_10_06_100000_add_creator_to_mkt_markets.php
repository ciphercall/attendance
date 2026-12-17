<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A market now records who created it, not just who last touched it.
 *
 * `mkt_parties` already carries `created_by_employee_id` and `owner_employee_id`
 * so the dealer / farm reports can show an owner and filter by employee. Markets
 * only had `updated_by_employee_id`, which is overwritten on every edit, so the
 * original field officer was lost. This brings markets to parity.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('mkt_markets', 'created_by_employee_id')) {
            return;
        }

        Schema::table('mkt_markets', function (Blueprint $table) {
            $table->unsignedBigInteger('created_by_employee_id')
                ->nullable()
                ->after('updated_by_employee_id');
            $table->index('created_by_employee_id');
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('mkt_markets', 'created_by_employee_id')) {
            return;
        }

        Schema::table('mkt_markets', function (Blueprint $table) {
            $table->dropIndex(['created_by_employee_id']);
            $table->dropColumn('created_by_employee_id');
        });
    }
};
