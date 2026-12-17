<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Retires the marketing organisational master.
 *
 * `mkt_zones` / `mkt_companies` / `mkt_sectors` / `mkt_zone_sectors` existed to
 * mirror the Sales org masters and to resolve a company and sector from the
 * employee's zone. The requirement changed: the officer picks the company,
 * then the sector cascades from it and the market from the sector. Zone is
 * now only a read-only fact about the record, so a persisted zone-to-sector
 * map has no consumer and the four tables go.
 *
 * Nothing is lost on the way out. `mkt_parties`, `mkt_markets` and `mkt_visits`
 * hold `zone_id` / `company_id` / `sector_id` as bare nullable integers with no
 * foreign key into the master, and `zone_name` is already stored as text, so
 * the columns survive the drop untouched.
 *
 * `company_name` and `sector_name` are added because those names were the one
 * thing the drop does cost: the report grids resolved them through the master.
 * Storing the name alongside the id keeps the reports readable with no master
 * to join against, and matches how `zone_name` was already handled.
 *
 * Ids stay opaque, which is how these columns behaved before the master
 * existed. A row written while the master was live carries a ZKTeco master id
 * in `company_id`; a row written now carries a Sales id. Neither is wrong, but
 * the two populations are not comparable — treat `company_id` as "an id from
 * wherever the officer picked it" and read the name for display.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Child-first: the pivot and the sectors table carry foreign keys into
        // the tables below them.
        Schema::dropIfExists('mkt_zone_sectors');
        Schema::dropIfExists('mkt_sectors');
        Schema::dropIfExists('mkt_companies');
        Schema::dropIfExists('mkt_zones');

        $this->addNameColumns('mkt_parties');
        $this->addNameColumns('mkt_markets');
    }

    public function down(): void
    {
        $this->dropNameColumns('mkt_parties');
        $this->dropNameColumns('mkt_markets');

        if (Schema::hasTable('mkt_zones')) {
            return;
        }

        Schema::create('mkt_zones', function (Blueprint $table) {
            $table->id();
            $table->string('name', 150);
            $table->unsignedBigInteger('source_id')->nullable()->index();
            $table->timestamp('synced_at')->nullable();
            $table->timestamps();

            $table->unique('name');
        });

        Schema::create('mkt_companies', function (Blueprint $table) {
            $table->id();
            $table->string('name', 190);
            $table->unsignedBigInteger('source_id')->nullable()->index();
            $table->timestamp('synced_at')->nullable();
            $table->timestamps();

            $table->unique('name');
        });

        Schema::create('mkt_sectors', function (Blueprint $table) {
            $table->id();
            $table->string('name', 190);
            $table->foreignId('company_id')
                ->nullable()
                ->constrained('mkt_companies')
                ->nullOnDelete();
            $table->unsignedBigInteger('source_id')->nullable()->index();
            $table->timestamp('synced_at')->nullable();
            $table->timestamps();

            $table->unique('name');
        });

        Schema::create('mkt_zone_sectors', function (Blueprint $table) {
            $table->foreignId('zone_id')->constrained('mkt_zones')->cascadeOnDelete();
            $table->foreignId('sector_id')->constrained('mkt_sectors')->cascadeOnDelete();
            $table->timestamps();

            $table->primary(['zone_id', 'sector_id']);
        });
    }

    private function addNameColumns(string $table): void
    {
        if (! Schema::hasTable($table)) {
            return;
        }

        Schema::table($table, function (Blueprint $blueprint) use ($table) {
            if (! Schema::hasColumn($table, 'company_name')) {
                $blueprint->string('company_name', 150)->nullable();
            }

            if (! Schema::hasColumn($table, 'sector_name')) {
                $blueprint->string('sector_name', 190)->nullable();
            }
        });
    }

    private function dropNameColumns(string $table): void
    {
        if (! Schema::hasTable($table)) {
            return;
        }

        $columns = array_values(array_filter(
            ['company_name', 'sector_name'],
            fn (string $column) => Schema::hasColumn($table, $column)
        ));

        if ($columns !== []) {
            Schema::table($table, fn (Blueprint $blueprint) => $blueprint->dropColumn($columns));
        }
    }
};
