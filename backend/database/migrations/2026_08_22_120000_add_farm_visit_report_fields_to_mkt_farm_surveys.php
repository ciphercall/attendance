<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('mkt_farm_surveys', function (Blueprint $table) {
            $table->date('hatch_date')->nullable()->after('survey_type');
            $table->date('receiving_date')->nullable()->after('hatch_date');
            $table->time('receiving_time')->nullable()->after('receiving_date');
            $table->string('breed', 120)->nullable()->after('receiving_time');
            $table->string('doc_company', 160)->nullable()->after('breed');
            $table->string('feed_company', 160)->nullable()->after('doc_company');
            $table->decimal('farming_years', 8, 2)->nullable()->after('feed_company');
            $table->decimal('total_mortality', 18, 4)->nullable()->after('mortality_quantity');
            $table->decimal('present_mortality', 18, 4)->nullable()->after('total_mortality');
            $table->decimal('mortality_percent', 8, 2)->nullable()->after('present_mortality');
            $table->decimal('rest_of_birds', 18, 4)->nullable()->after('mortality_percent');
            $table->decimal('total_body_weight_kg', 18, 4)->nullable()->after('avg_body_weight_kg');
            $table->decimal('bag_weight_kg', 10, 4)->nullable()->after('total_body_weight_kg');
            $table->string('shed_design', 80)->nullable()->after('housing_type');
            $table->string('curtain_type', 80)->nullable()->after('shed_design');
            $table->string('floor_type', 80)->nullable()->after('curtain_type');
            $table->decimal('feeder_qty', 12, 2)->nullable()->after('floor_type');
            $table->decimal('drinker_qty', 12, 2)->nullable()->after('feeder_qty');
            $table->decimal('avg_temperature', 8, 2)->nullable()->after('drinker_qty');
            $table->string('space_note', 160)->nullable()->after('avg_temperature');
            $table->text('comments')->nullable()->after('notes');
            $table->string('territory', 120)->nullable()->after('comments');
            $table->string('zone', 120)->nullable()->after('territory');
            $table->unsignedBigInteger('dealer_party_id')->nullable()->index()->after('party_id');
            $table->foreign('dealer_party_id')->references('id')->on('mkt_parties')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('mkt_farm_surveys', function (Blueprint $table) {
            $table->dropForeign(['dealer_party_id']);
            $table->dropColumn([
                'hatch_date',
                'receiving_date',
                'receiving_time',
                'breed',
                'doc_company',
                'feed_company',
                'farming_years',
                'total_mortality',
                'present_mortality',
                'mortality_percent',
                'rest_of_birds',
                'total_body_weight_kg',
                'bag_weight_kg',
                'shed_design',
                'curtain_type',
                'floor_type',
                'feeder_qty',
                'drinker_qty',
                'avg_temperature',
                'space_note',
                'comments',
                'territory',
                'zone',
                'dealer_party_id',
            ]);
        });
    }
};
