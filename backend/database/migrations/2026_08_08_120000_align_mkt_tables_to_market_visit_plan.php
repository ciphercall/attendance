<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Align Phase-1 mkt_* tables with Market Visit Module.md field set.
 * Additive / nullable for backward compatibility with existing rows.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('mkt_markets', function (Blueprint $table) {
            $table->string('division_name', 100)->nullable()->after('sector_id');
            $table->string('union_name', 100)->nullable()->after('upazila');
            $table->string('village_name', 150)->nullable()->after('union_name');
        });

        Schema::table('mkt_parties', function (Blueprint $table) {
            $table->uuid('public_id')->nullable()->unique()->after('id');
            $table->unsignedBigInteger('parent_party_id')->nullable()->index()->after('market_id');
            $table->unsignedBigInteger('existing_dealer_id')->nullable()->index()->after('parent_party_id');
            $table->string('owner_name', 150)->nullable()->after('contact_person');
            $table->string('email', 150)->nullable()->after('alt_phone');
            $table->string('nid_no', 50)->nullable()->after('email');
            $table->string('trade_license_no', 100)->nullable()->after('nid_no');
            $table->decimal('business_years', 8, 2)->nullable()->after('address');
            $table->string('farm_type', 30)->nullable()->after('business_years');
            $table->decimal('capacity', 18, 4)->nullable()->after('farm_type');
            $table->unsignedBigInteger('capacity_unit_id')->nullable()->after('capacity');
            $table->decimal('credit_limit', 18, 2)->nullable()->after('capacity_unit_id');
            $table->string('payment_mode', 30)->nullable()->after('credit_limit');
            $table->string('lead_status', 20)->nullable()->index()->after('status');
            $table->jsonb('extra_data')->nullable()->after('notes');
            $table->unsignedBigInteger('created_by')->nullable()->after('extra_data');
            $table->unsignedBigInteger('updated_by')->nullable()->after('created_by');
            $table->softDeletes();
            $table->index(['party_type', 'market_id']);
            $table->foreign('parent_party_id')->references('id')->on('mkt_parties')->nullOnDelete();
        });

        // Backfill public_id and owner_name from contact_person
        foreach (DB::table('mkt_parties')->whereNull('public_id')->orderBy('id')->cursor() as $row) {
            DB::table('mkt_parties')->where('id', $row->id)->update([
                'public_id' => (string) \Illuminate\Support\Str::uuid(),
                'owner_name' => $row->owner_name ?? $row->contact_person,
            ]);
        }

        Schema::table('mkt_party_products', function (Blueprint $table) {
            $table->unsignedBigInteger('company_id')->nullable()->index()->after('party_id');
            $table->unsignedBigInteger('product_category_id')->nullable()->index()->after('company_id');
            $table->string('relation_type', 20)->nullable()->index()->after('product_id');
            $table->string('brand_name', 150)->nullable()->after('brand');
            $table->string('competitor_company', 150)->nullable()->after('competitor_brand');
            $table->decimal('monthly_quantity', 18, 4)->nullable()->after('competitor_company');
            $table->decimal('current_stock', 18, 4)->nullable()->after('monthly_quantity');
            $table->unsignedBigInteger('unit_id')->nullable()->after('unit');
            $table->decimal('unit_price', 18, 4)->nullable()->after('unit_id');
            $table->boolean('is_our_product')->nullable()->after('unit_price');
            $table->index(['product_id', 'product_category_id']);
        });

        DB::statement('UPDATE mkt_party_products SET brand_name = brand WHERE brand_name IS NULL AND brand IS NOT NULL');
        DB::statement('UPDATE mkt_party_products SET current_stock = stock_qty WHERE current_stock IS NULL AND stock_qty IS NOT NULL');
        DB::statement("UPDATE mkt_party_products SET relation_type = 'stock' WHERE relation_type IS NULL");

        Schema::table('mkt_visits', function (Blueprint $table) {
            $table->uuid('public_id')->nullable()->unique()->after('id');
            $table->uuid('client_uuid')->nullable()->index()->after('public_id');
            $table->string('visit_no', 40)->nullable()->unique()->after('client_uuid');
            $table->unsignedBigInteger('company_id')->nullable()->index()->after('employee_id');
            $table->unsignedBigInteger('sector_id')->nullable()->index()->after('company_id');
            $table->unsignedBigInteger('market_id')->nullable()->index()->after('sector_id');
            $table->string('visit_type', 30)->nullable()->index()->after('party_id');
            $table->text('objective')->nullable()->after('purpose');
            $table->text('findings')->nullable()->after('objective');
            $table->text('result')->nullable()->after('findings');
            $table->text('next_plan')->nullable()->after('outcome');
            $table->date('next_visit_date')->nullable()->after('next_plan');
            $table->decimal('order_amount', 18, 2)->nullable()->after('next_visit_date');
            $table->decimal('collection_amount', 18, 2)->nullable()->after('order_amount');
            $table->boolean('geo_verified')->nullable()->after('check_out_lng');
            $table->jsonb('extra_data')->nullable()->after('notes');
            $table->unsignedBigInteger('created_by')->nullable()->after('extra_data');
            $table->unsignedBigInteger('updated_by')->nullable()->after('created_by');
            $table->softDeletes();
            $table->index(['party_id', 'visit_date']);
            $table->index(['company_id', 'sector_id', 'visit_date']);
            $table->foreign('market_id')->references('id')->on('mkt_markets')->nullOnDelete();
        });

        foreach (DB::table('mkt_visits')->whereNull('public_id')->orderBy('id')->cursor() as $row) {
            $created = $row->created_at ? date('ymd', strtotime((string) $row->created_at)) : date('ymd');
            DB::table('mkt_visits')->where('id', $row->id)->update([
                'public_id' => (string) \Illuminate\Support\Str::uuid(),
                'visit_no' => $row->visit_no ?: ('MV'.$created.str_pad((string) $row->id, 6, '0', STR_PAD_LEFT)),
                'objective' => $row->objective ?? $row->purpose,
                'visit_type' => $row->visit_type ?: 'regular',
            ]);
        }

        Schema::table('mkt_visit_products', function (Blueprint $table) {
            $table->unsignedBigInteger('product_category_id')->nullable()->after('visit_id');
            $table->string('observation_type', 20)->nullable()->index()->after('product_id');
            $table->string('brand_name', 150)->nullable()->after('product_name');
            $table->string('competitor_company', 150)->nullable()->after('brand_name');
            $table->decimal('quantity', 18, 4)->nullable()->after('unit');
            $table->decimal('demand_quantity', 18, 4)->nullable()->after('quantity');
            $table->decimal('stock_quantity', 18, 4)->nullable()->after('demand_quantity');
            $table->unsignedBigInteger('unit_id')->nullable()->after('stock_quantity');
            $table->decimal('unit_price', 18, 4)->nullable()->after('unit_id');
            $table->decimal('amount', 18, 2)->nullable()->after('unit_price');
        });

        DB::statement('UPDATE mkt_visit_products SET stock_quantity = observed_stock WHERE stock_quantity IS NULL AND observed_stock IS NOT NULL');
        DB::statement('UPDATE mkt_visit_products SET unit_price = price WHERE unit_price IS NULL AND price IS NOT NULL');
        DB::statement("UPDATE mkt_visit_products SET observation_type = 'stock' WHERE observation_type IS NULL");

        Schema::table('mkt_farm_surveys', function (Blueprint $table) {
            $table->uuid('public_id')->nullable()->unique()->after('id');
            $table->string('survey_type', 40)->nullable()->after('survey_date');
            $table->integer('age_days')->nullable()->after('farm_type');
            $table->decimal('quantity', 18, 4)->nullable()->after('age_days');
            $table->unsignedBigInteger('quantity_unit_id')->nullable()->after('quantity');
            $table->unsignedBigInteger('chicks_product_id')->nullable()->after('quantity_unit_id');
            $table->string('chicks_brand', 120)->nullable()->after('chicks_product_id');
            $table->decimal('mortality_quantity', 18, 4)->nullable()->after('chicks_brand');
            $table->unsignedBigInteger('feed_product_id')->nullable()->after('mortality_quantity');
            $table->decimal('total_feed_intake_kg', 18, 4)->nullable()->after('feed_brand');
            $table->decimal('avg_feed_intake_kg', 18, 4)->nullable()->after('total_feed_intake_kg');
            $table->decimal('production_percent', 8, 2)->nullable()->after('avg_feed_intake_kg');
            $table->decimal('fcr', 10, 4)->nullable()->after('production_percent');
            $table->decimal('avg_body_weight_kg', 10, 4)->nullable()->after('fcr');
            $table->decimal('uniformity_percent', 8, 2)->nullable()->after('avg_body_weight_kg');
            $table->unsignedTinyInteger('biosecurity_rating')->nullable()->after('uniformity_percent');
            $table->unsignedTinyInteger('management_rating')->nullable()->after('biosecurity_rating');
            $table->boolean('disease_present')->nullable()->after('management_rating');
            $table->text('disease_details')->nullable()->after('disease_present');
            $table->unsignedTinyInteger('technical_support_rating')->nullable()->after('disease_details');
            $table->unsignedTinyInteger('economic_solvency_rating')->nullable()->after('technical_support_rating');
            $table->text('problems')->nullable()->after('economic_solvency_rating');
            $table->text('recommendation')->nullable()->after('problems');
            $table->jsonb('extra_data')->nullable()->after('notes');
            $table->unsignedBigInteger('created_by')->nullable()->after('extra_data');
            $table->unsignedBigInteger('updated_by')->nullable()->after('created_by');
            $table->softDeletes();
            $table->index(['party_id', 'survey_date']);
        });

        foreach (DB::table('mkt_farm_surveys')->whereNull('public_id')->orderBy('id')->cursor() as $row) {
            DB::table('mkt_farm_surveys')->where('id', $row->id)->update([
                'public_id' => (string) \Illuminate\Support\Str::uuid(),
            ]);
        }

        Schema::table('mkt_survey_values', function (Blueprint $table) {
            $table->string('metric_code', 80)->nullable()->index()->after('farm_survey_id');
            $table->boolean('boolean_value')->nullable()->after('value_number');
            $table->date('date_value')->nullable()->after('boolean_value');
            $table->unsignedBigInteger('unit_id')->nullable()->after('unit');
            $table->text('remarks')->nullable()->after('unit_id');
        });

        DB::statement('UPDATE mkt_survey_values SET metric_code = metric_key WHERE metric_code IS NULL');

        Schema::table('mkt_followups', function (Blueprint $table) {
            $table->string('title', 200)->nullable()->after('action_type');
            $table->text('description')->nullable()->after('title');
            $table->text('completion_note')->nullable()->after('notes');
            $table->unsignedBigInteger('created_by')->nullable()->after('completion_note');
            $table->index(['assigned_to_employee_id', 'status', 'due_date']);
        });

        DB::statement("UPDATE mkt_followups SET title = COALESCE(NULLIF(action_type, ''), 'Follow-up') WHERE title IS NULL");
        DB::statement("UPDATE mkt_followups SET status = 'completed' WHERE status = 'done'");
        DB::statement("UPDATE mkt_followups SET priority = CASE WHEN priority IN ('low','medium','high','urgent') THEN priority WHEN priority = 'normal' THEN 'medium' ELSE 'medium' END");

        Schema::table('mkt_attachments', function (Blueprint $table) {
            $table->string('file_type', 30)->nullable()->index()->after('attachable_id');
        });

        DB::statement("UPDATE mkt_attachments SET file_type = 'photo' WHERE file_type IS NULL");
    }

    public function down(): void
    {
        Schema::table('mkt_attachments', function (Blueprint $table) {
            $table->dropColumn('file_type');
        });

        Schema::table('mkt_followups', function (Blueprint $table) {
            $table->dropIndex(['assigned_to_employee_id', 'status', 'due_date']);
            $table->dropColumn(['title', 'description', 'completion_note', 'created_by']);
        });

        Schema::table('mkt_survey_values', function (Blueprint $table) {
            $table->dropColumn(['metric_code', 'boolean_value', 'date_value', 'unit_id', 'remarks']);
        });

        Schema::table('mkt_farm_surveys', function (Blueprint $table) {
            $table->dropSoftDeletes();
            $table->dropIndex(['party_id', 'survey_date']);
            $table->dropColumn([
                'public_id', 'survey_type', 'age_days', 'quantity', 'quantity_unit_id',
                'chicks_product_id', 'chicks_brand', 'mortality_quantity', 'feed_product_id',
                'total_feed_intake_kg', 'avg_feed_intake_kg', 'production_percent', 'fcr',
                'avg_body_weight_kg', 'uniformity_percent', 'biosecurity_rating',
                'management_rating', 'disease_present', 'disease_details',
                'technical_support_rating', 'economic_solvency_rating', 'problems',
                'recommendation', 'extra_data', 'created_by', 'updated_by',
            ]);
        });

        Schema::table('mkt_visit_products', function (Blueprint $table) {
            $table->dropColumn([
                'product_category_id', 'observation_type', 'brand_name', 'competitor_company',
                'quantity', 'demand_quantity', 'stock_quantity', 'unit_id', 'unit_price', 'amount',
            ]);
        });

        Schema::table('mkt_visits', function (Blueprint $table) {
            $table->dropForeign(['market_id']);
            $table->dropSoftDeletes();
            $table->dropIndex(['party_id', 'visit_date']);
            $table->dropIndex(['company_id', 'sector_id', 'visit_date']);
            $table->dropColumn([
                'public_id', 'client_uuid', 'visit_no', 'company_id', 'sector_id', 'market_id',
                'visit_type', 'objective', 'findings', 'result', 'next_plan', 'next_visit_date',
                'order_amount', 'collection_amount', 'geo_verified', 'extra_data',
                'created_by', 'updated_by',
            ]);
        });

        Schema::table('mkt_party_products', function (Blueprint $table) {
            $table->dropIndex(['product_id', 'product_category_id']);
            $table->dropColumn([
                'company_id', 'product_category_id', 'relation_type', 'brand_name',
                'competitor_company', 'monthly_quantity', 'current_stock', 'unit_id',
                'unit_price', 'is_our_product',
            ]);
        });

        Schema::table('mkt_parties', function (Blueprint $table) {
            $table->dropForeign(['parent_party_id']);
            $table->dropSoftDeletes();
            $table->dropIndex(['party_type', 'market_id']);
            $table->dropColumn([
                'public_id', 'parent_party_id', 'existing_dealer_id', 'owner_name', 'email',
                'nid_no', 'trade_license_no', 'business_years', 'farm_type', 'capacity',
                'capacity_unit_id', 'credit_limit', 'payment_mode', 'lead_status',
                'extra_data', 'created_by', 'updated_by',
            ]);
        });

        Schema::table('mkt_markets', function (Blueprint $table) {
            $table->dropColumn(['division_name', 'union_name', 'village_name']);
        });
    }
};
