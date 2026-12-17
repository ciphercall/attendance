<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Add zone tagging (markets/parties/visits) and market intelligence fields
 * (share %, dealer/farm counts, competitor companies) for the mobile
 * Farm & Dealer marketing module. Additive / nullable for compatibility.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('mkt_markets', function (Blueprint $table) {
            $table->unsignedBigInteger('zone_id')->nullable()->index()->after('sector_id');
            $table->string('zone_name', 150)->nullable()->after('zone_id');
            $table->decimal('feed_share_percent', 5, 2)->nullable()->after('notes');
            $table->decimal('chicks_share_percent', 5, 2)->nullable()->after('feed_share_percent');
            $table->json('product_types')->nullable()->after('chicks_share_percent');
            $table->unsignedInteger('feed_dealer_count')->nullable()->after('product_types');
            $table->unsignedInteger('chicks_dealer_count')->nullable()->after('feed_dealer_count');
            $table->unsignedInteger('broiler_farm_count')->nullable()->after('chicks_dealer_count');
            $table->unsignedInteger('layer_farm_count')->nullable()->after('broiler_farm_count');
            $table->unsignedInteger('color_farm_count')->nullable()->after('layer_farm_count');
            $table->unsignedInteger('cock_farm_count')->nullable()->after('color_farm_count');
            $table->json('competitor_companies')->nullable()->after('cock_farm_count');
            $table->unsignedBigInteger('updated_by_employee_id')->nullable()->index()->after('competitor_companies');
        });

        Schema::table('mkt_parties', function (Blueprint $table) {
            $table->unsignedBigInteger('zone_id')->nullable()->index()->after('market_id');
            $table->string('zone_name', 150)->nullable()->after('zone_id');
        });

        Schema::table('mkt_visits', function (Blueprint $table) {
            $table->unsignedBigInteger('zone_id')->nullable()->index()->after('market_id');
            $table->string('zone_name', 150)->nullable()->after('zone_id');
            $table->text('feed_findings')->nullable()->after('findings');
            $table->text('chicks_findings')->nullable()->after('feed_findings');
        });
    }

    public function down(): void
    {
        Schema::table('mkt_visits', function (Blueprint $table) {
            $table->dropColumn(['zone_id', 'zone_name', 'feed_findings', 'chicks_findings']);
        });

        Schema::table('mkt_parties', function (Blueprint $table) {
            $table->dropColumn(['zone_id', 'zone_name']);
        });

        Schema::table('mkt_markets', function (Blueprint $table) {
            $table->dropColumn([
                'zone_id', 'zone_name', 'feed_share_percent', 'chicks_share_percent',
                'product_types', 'feed_dealer_count', 'chicks_dealer_count',
                'broiler_farm_count', 'layer_farm_count', 'color_farm_count',
                'cock_farm_count', 'competitor_companies', 'updated_by_employee_id',
            ]);
        });
    }
};
