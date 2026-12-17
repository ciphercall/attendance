<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Add the organisational master the marketing tables have always been missing.
 *
 * `mkt_parties` / `mkt_markets` / `mkt_visits` have carried `zone_id`,
 * `company_id` and `sector_id` since the marketing tables were created, but
 * this application has never had a master to validate them against. The local
 * `sectors` table was dropped in `2026_06_17_100000_drop_local_settings_tables`,
 * so all three columns were bare `unsignedBigInteger` with no FK, no `exists:`
 * rule and nothing to resolve a name from.
 *
 * That is why the mobile forms render "Unresolved from your profile". The app
 * could only guess, because nothing on this side held the relation.
 *
 * Nothing upstream links a zone to a company or sector either — Sales has two
 * disconnected islands (`zones -> districts` and `companies -> sectors`) with
 * no edge between them — so the mapping has to be persisted here rather than
 * derived. `mkt_zone_sectors` is that missing edge.
 *
 * `source_id` keeps the originating Sales id for reference and for upserts, but
 * is deliberately **not** unique or an FK: ids are assigned independently per
 * system, so a Sales id means nothing on its own. Every cross-system join in
 * this schema is made by **name**, which is the only portable key.
 *
 * These are master tables for reference and resolution only. Nothing in the
 * marketing API is backfilled from them by this migration: existing rows keep
 * their opaque ids, and new rows are written against the master once the app
 * resolves through it.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('mkt_zones')) {
            Schema::create('mkt_zones', function (Blueprint $table) {
                $table->id();
                $table->string('name', 150);
                // Id of the same zone in the Sales app. Not an FK and not unique.
                $table->unsignedBigInteger('source_id')->nullable()->index();
                $table->timestamp('synced_at')->nullable();
                $table->timestamps();

                // Name is the join key across systems, so it has to be the only
                // zone a record can be attributed to.
                $table->unique('name');
            });
        }

        if (! Schema::hasTable('mkt_companies')) {
            Schema::create('mkt_companies', function (Blueprint $table) {
                $table->id();
                $table->string('name', 190);
                $table->unsignedBigInteger('source_id')->nullable()->index();
                $table->timestamp('synced_at')->nullable();
                $table->timestamps();

                $table->unique('name');
            });
        }

        if (! Schema::hasTable('mkt_sectors')) {
            Schema::create('mkt_sectors', function (Blueprint $table) {
                $table->id();
                $table->string('name', 190);
                // The real relation the app used to guess by name-matching.
                $table->foreignId('company_id')
                    ->nullable()
                    ->constrained('mkt_companies')
                    ->nullOnDelete();
                $table->unsignedBigInteger('source_id')->nullable()->index();
                $table->timestamp('synced_at')->nullable();
                $table->timestamps();

                // Unique on name alone, not on (company_id, name): a sector's
                // company can change, and a composite key would make the sync
                // insert a second row instead of updating the existing one.
                // It would also silently permit duplicates, since Postgres
                // treats NULLs as distinct in a unique index — so a sector
                // whose company failed to sync could be inserted twice.
                $table->unique('name');
            });
        }

        if (! Schema::hasTable('mkt_zone_sectors')) {
            Schema::create('mkt_zone_sectors', function (Blueprint $table) {
                $table->foreignId('zone_id')
                    ->constrained('mkt_zones')
                    ->cascadeOnDelete();
                $table->foreignId('sector_id')
                    ->constrained('mkt_sectors')
                    ->cascadeOnDelete();
                $table->timestamps();

                $table->primary(['zone_id', 'sector_id']);
            });
        }
    }

    public function down(): void
    {
        // Dropped child-first: the pivots and the sectors table hold foreign
        // keys into the tables below them.
        Schema::dropIfExists('mkt_zone_sectors');
        Schema::dropIfExists('mkt_sectors');
        Schema::dropIfExists('mkt_companies');
        Schema::dropIfExists('mkt_zones');
    }
};