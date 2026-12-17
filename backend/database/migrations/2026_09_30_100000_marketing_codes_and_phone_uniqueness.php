<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Add server-allocated marketing codes and per-record phone uniqueness.
 *
 * Three parts:
 *
 * 1. `mkt_marketing_code_sequences` — one row per (prefix, period) so the mobile
 *    app can be handed a monotonic `DLR-<MM><YY><seq>` code without two field
 *    officers ever receiving the same one.
 *
 * 2. `mkt_markets.phone` — markets had no phone column at all, so the mobile
 *    market form could not require or check one.
 *
 * 3. Partial unique indexes on `mkt_parties.phone` and `mkt_markets.phone`.
 *    Plain unique indexes cannot be added here: both tables already hold
 *    duplicate phones (the columns were only ever plain indexed), and
 *    `mkt_parties` uses SoftDeletes, where a soft-deleted dealer must not keep
 *    their number reserved forever. A partial index over live rows only is
 *    created when the data is clean enough to allow it — see `hasDuplicates`.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('mkt_marketing_code_sequences')) {
            Schema::create('mkt_marketing_code_sequences', function (Blueprint $table) {
                $table->string('prefix', 8);
                $table->string('period', 8);
                $table->unsignedBigInteger('last_value')->default(0);
                $table->timestamps();

                $table->primary(['prefix', 'period']);
            });
        }

        if (! Schema::hasColumn('mkt_markets', 'phone')) {
            Schema::table('mkt_markets', function (Blueprint $table) {
                $table->string('phone', 40)->nullable()->after('code');
            });
        }

        if (! $this->hasDuplicatePhones('mkt_parties')) {
            DB::statement('CREATE UNIQUE INDEX IF NOT EXISTS mkt_parties_phone_uniq
                ON mkt_parties (phone) WHERE phone IS NOT NULL AND deleted_at IS NULL');
        }

        if (! $this->hasDuplicatePhones('mkt_markets')) {
            DB::statement('CREATE UNIQUE INDEX IF NOT EXISTS mkt_markets_phone_uniq
                ON mkt_markets (phone) WHERE phone IS NOT NULL');
        }
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS mkt_parties_phone_uniq');
        DB::statement('DROP INDEX IF EXISTS mkt_markets_phone_uniq');

        if (Schema::hasColumn('mkt_markets', 'phone')) {
            Schema::table('mkt_markets', function (Blueprint $table) {
                $table->dropColumn('phone');
            });
        }

        Schema::dropIfExists('mkt_marketing_code_sequences');
    }

    /**
     * True when a live row already carries a phone another live row shares.
     *
     * The deploy must not fail on pre-existing data, so duplicates are left
     * unindexed rather than surfaced as a migration error. The API layer still
     * validates uniqueness on write, which keeps new rows correct regardless.
     */
    private function hasDuplicatePhones(string $table): bool
    {
        // `phone` has to be the *only* selected column. The query builder's
        // exists() wraps this in `select exists(select * from ...)`, and a `*`
        // alongside a GROUP BY is a grouping error in Postgres.
        return DB::table($table)
            ->select('phone')
            ->whereNotNull('phone')
            ->when($table === 'mkt_parties', fn ($query) => $query->whereNull('deleted_at'))
            ->groupBy('phone')
            ->havingRaw('COUNT(*) > 1')
            ->limit(1)
            ->exists();
    }
};