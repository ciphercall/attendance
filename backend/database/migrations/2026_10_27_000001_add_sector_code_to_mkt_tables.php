<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Store the portable sector code on the marketing rows.
 *
 * `mkt_markets`, `mkt_parties` and `mkt_visits` have always carried `sector_id`
 * and (for markets and parties) `sector_name`, and both are what the officer's
 * picker handed them: the id is assigned by the Sales app, the name is text.
 * Neither can be matched against another system — Sales ids are local to Sales,
 * and a name is a label that upstream is free to reword.
 *
 * `sector_code` is HRM's integer sector code, the one number every other app
 * stores when it references a sector. It is additive and nullable: a row
 * written before this column existed, or one posted by a client that has not
 * been updated yet, keeps `null` until
 * `php artisan marketing:backfill-sector-codes` matches it against the Sales
 * master by `sector_id` (then by normalised `sector_name`).
 *
 * Deliberately **not unique and not a foreign key**. Many rows share one sector,
 * and there is no local table holding these codes — the only sector master is
 * live in Sales/HRM. A plain index is added because every marketing report
 * groups and filters by sector.
 */
return new class extends Migration
{
    /**
     * Table => the column the new one should follow.
     *
     * @var array<string, string>
     */
    private array $tables = [
        'mkt_markets' => 'sector_name',
        'mkt_parties' => 'sector_name',
        // Visits have no `sector_name` — the name was never stored on a visit,
        // only the id. Do not add one here; a visit reads its sector through
        // the party it belongs to.
        'mkt_visits' => 'sector_id',
    ];

    public function up(): void
    {
        foreach ($this->tables as $table => $after) {
            if (! Schema::hasTable($table) || Schema::hasColumn($table, 'sector_code')) {
                continue;
            }

            Schema::table($table, function (Blueprint $blueprint) use ($after): void {
                $blueprint->unsignedBigInteger('sector_code')->nullable()->after($after);
                $blueprint->index('sector_code');
            });
        }
    }

    public function down(): void
    {
        foreach (array_keys($this->tables) as $table) {
            if (! Schema::hasTable($table) || ! Schema::hasColumn($table, 'sector_code')) {
                continue;
            }

            Schema::table($table, function (Blueprint $blueprint): void {
                // The index goes before the column: a driver that rebuilds the
                // table to drop it must not be left holding an index on a
                // column that is already gone.
                $blueprint->dropIndex(['sector_code']);
                $blueprint->dropColumn('sector_code');
            });
        }
    }
};
