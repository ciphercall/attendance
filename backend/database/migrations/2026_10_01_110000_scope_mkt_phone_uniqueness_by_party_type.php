<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Scope `mkt_parties.phone` uniqueness by party type.
 *
 * `2026_09_30_100000_marketing_codes_and_phone_uniqueness` added one global
 * partial unique index over `mkt_parties (phone) WHERE phone IS NOT NULL AND
 * deleted_at IS NULL`. That is too strict now that a farm phone is required:
 * it would stop a farm and a dealer from sharing a number, which is a
 * legitimate situation — the same person can run a farm and trade as a dealer.
 *
 * Uniqueness is therefore enforced **within a pool** instead:
 *
 *   farm pool    party_type IN ('farm','farmer')
 *   dealer pool  party_type IN ('dealer','outlet')
 *
 * `prospect` is deliberately in neither pool. It stays valid in the enum and
 * in existing rows, but the mobile forms never create one, so a unique index
 * over a pool nobody writes to would only constrain back-filled data.
 *
 * Each pool's index is created only when that pool is currently clean. Where
 * duplicates already exist the DDL is skipped rather than failing the deploy —
 * the API-level `unique` rule still keeps new rows correct, which is the same
 * trade-off the original migration made.
 *
 * `mkt_markets.phone` is untouched: markets are not parties and keep their own
 * unconditional unique index.
 */
return new class extends Migration
{
    /** Party types that share the farm phone pool. */
    private const FARM_POOL = "('farm','farmer')";

    /** Party types that share the dealer phone pool. */
    private const DEALER_POOL = "('dealer','outlet')";

    public function up(): void
    {
        // The global index has to go first: it would otherwise reject a
        // farm/dealer pair that shares a number, which is now allowed.
        DB::statement('DROP INDEX IF EXISTS mkt_parties_phone_uniq');

        if (! $this->hasDuplicatePhones(self::FARM_POOL)) {
            DB::statement('CREATE UNIQUE INDEX IF NOT EXISTS mkt_parties_farm_phone_uniq
                ON mkt_parties (phone)
                WHERE phone IS NOT NULL AND deleted_at IS NULL
                  AND party_type IN '.self::FARM_POOL);
        }

        if (! $this->hasDuplicatePhones(self::DEALER_POOL)) {
            DB::statement('CREATE UNIQUE INDEX IF NOT EXISTS mkt_parties_dealer_phone_uniq
                ON mkt_parties (phone)
                WHERE phone IS NOT NULL AND deleted_at IS NULL
                  AND party_type IN '.self::DEALER_POOL);
        }
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS mkt_parties_farm_phone_uniq');
        DB::statement('DROP INDEX IF EXISTS mkt_parties_dealer_phone_uniq');

        // Restore the global index only when it can actually be created —
        // re-adding it unconditionally would fail the rollback on exactly the
        // farm/dealer number sharing this migration exists to permit.
        if (! $this->hasDuplicatePhones(null)) {
            DB::statement('CREATE UNIQUE INDEX IF NOT EXISTS mkt_parties_phone_uniq
                ON mkt_parties (phone) WHERE phone IS NOT NULL AND deleted_at IS NULL');
        }
    }

    /**
     * True when a live row in the pool already carries a phone another live row
     * in that pool shares.
     *
     * @param  string|null  $pool  SQL list of party types, or null for every party.
     */
    private function hasDuplicatePhones(?string $pool): bool
    {
        return DB::table('mkt_parties')
            ->select('phone')
            ->whereNotNull('phone')
            ->whereNull('deleted_at')
            ->when($pool !== null, fn ($query) => $query->whereRaw("party_type IN {$pool}"))
            ->groupBy('phone')
            ->havingRaw('COUNT(*) > 1')
            ->limit(1)
            ->exists();
    }
};