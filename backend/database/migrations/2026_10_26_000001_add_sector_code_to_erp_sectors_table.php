<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Mirror HRM's integer sector code onto `erp_sectors`.
 *
 * HRM is the master of sectors, and `sectorCode` is the number the other apps
 * (SCM, Accounts) store when they reference one. Until now this table only had
 * the HRM row id, which is meaningful inside hrm and nowhere else, so a
 * sector could not be matched across systems. The column is additive and
 * nullable: an ERP build that has not shipped `sectorCode` yet simply leaves it
 * null until the next master-data sync fills it in.
 *
 * Backfilled from `id` because that is what every existing row already means to
 * the ERP — the two were the same number before this column existed — so every
 * mirrored row carries a usable code the moment this runs instead of waiting for
 * the next master-data sync.
 *
 * The unique index enforces one row per code, so a code resolves to exactly one
 * sector. A plain index is added under its own conventional name as well, so the
 * column stays cheap to look up if the unique constraint ever has to be dropped
 * to admit a duplicate code upstream.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('erp_sectors', 'sector_code')) {
            Schema::table('erp_sectors', function (Blueprint $table): void {
                $table->unsignedBigInteger('sector_code')->nullable()->after('id');
                $table->unique('sector_code');
                $table->index('sector_code');
            });
        }

        DB::table('erp_sectors')
            ->whereNull('sector_code')
            ->update(['sector_code' => DB::raw('id')]);
    }

    public function down(): void
    {
        if (! Schema::hasColumn('erp_sectors', 'sector_code')) {
            return;
        }

        Schema::table('erp_sectors', function (Blueprint $table): void {
            // Both indexes go before the column: a driver that rebuilds the
            // table to drop it must not be left holding an index on a column
            // that is already gone.
            $table->dropUnique(['sector_code']);
            $table->dropIndex(['sector_code']);
            $table->dropColumn('sector_code');
        });
    }
};
