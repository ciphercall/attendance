<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase-1 Farm & Dealer field collection (9 core tables).
 * External ERP/sales IDs are opaque unsignedBigInteger columns (no local masters).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mkt_markets', function (Blueprint $table) {
            $table->id();
            $table->string('name', 200);
            $table->string('code', 50)->nullable()->index();
            $table->unsignedBigInteger('company_id')->nullable()->index();
            $table->unsignedBigInteger('sector_id')->nullable()->index();
            $table->string('district', 120)->nullable();
            $table->string('upazila', 120)->nullable();
            $table->text('address')->nullable();
            $table->decimal('lat', 10, 7)->nullable();
            $table->decimal('lng', 10, 7)->nullable();
            $table->string('status', 30)->default('active')->index();
            $table->text('notes')->nullable();
            $table->timestamps();
            $table->index(['lat', 'lng']);
        });

        Schema::create('mkt_parties', function (Blueprint $table) {
            $table->id();
            $table->string('party_type', 30)->index(); // dealer|farm|farmer|outlet|prospect
            $table->string('name', 255);
            $table->string('trade_name', 255)->nullable();
            $table->string('code', 80)->nullable()->index();
            $table->string('contact_person', 150)->nullable();
            $table->string('phone', 40)->nullable()->index();
            $table->string('alt_phone', 40)->nullable();
            $table->text('address')->nullable();
            $table->unsignedBigInteger('market_id')->nullable()->index();
            $table->unsignedBigInteger('company_id')->nullable()->index();
            $table->unsignedBigInteger('sector_id')->nullable()->index();
            $table->unsignedBigInteger('owner_employee_id')->nullable()->index();
            $table->unsignedBigInteger('created_by_employee_id')->nullable()->index();
            $table->decimal('lat', 10, 7)->nullable();
            $table->decimal('lng', 10, 7)->nullable();
            $table->string('status', 30)->default('active')->index();
            $table->text('notes')->nullable();
            $table->timestamps();
            $table->index(['party_type', 'status']);
            $table->index(['lat', 'lng']);
            $table->foreign('market_id')->references('id')->on('mkt_markets')->nullOnDelete();
        });

        Schema::create('mkt_party_products', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('party_id')->index();
            $table->unsignedBigInteger('product_id')->nullable()->index();
            $table->string('product_name', 200);
            $table->string('category_name', 120)->nullable();
            $table->string('brand', 120)->nullable();
            $table->string('unit', 40)->nullable();
            $table->decimal('demand_qty', 14, 3)->nullable();
            $table->decimal('stock_qty', 14, 3)->nullable();
            $table->decimal('competitor_price', 14, 2)->nullable();
            $table->string('competitor_brand', 120)->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
            $table->foreign('party_id')->references('id')->on('mkt_parties')->cascadeOnDelete();
        });

        Schema::create('mkt_visits', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('party_id')->index();
            $table->unsignedBigInteger('employee_id')->index();
            $table->date('visit_date')->index();
            $table->timestamp('check_in_at')->nullable();
            $table->timestamp('check_out_at')->nullable();
            $table->decimal('check_in_lat', 10, 7)->nullable();
            $table->decimal('check_in_lng', 10, 7)->nullable();
            $table->decimal('check_out_lat', 10, 7)->nullable();
            $table->decimal('check_out_lng', 10, 7)->nullable();
            $table->string('purpose', 120)->nullable();
            $table->string('outcome', 120)->nullable();
            $table->string('status', 30)->default('draft')->index(); // draft|in_progress|completed|cancelled
            $table->text('notes')->nullable();
            $table->timestamps();
            $table->index(['employee_id', 'visit_date']);
            $table->foreign('party_id')->references('id')->on('mkt_parties')->cascadeOnDelete();
        });

        Schema::create('mkt_visit_products', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('visit_id')->index();
            $table->unsignedBigInteger('product_id')->nullable()->index();
            $table->string('product_name', 200);
            $table->string('unit', 40)->nullable();
            $table->decimal('observed_stock', 14, 3)->nullable();
            $table->decimal('order_qty', 14, 3)->nullable();
            $table->decimal('price', 14, 2)->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
            $table->foreign('visit_id')->references('id')->on('mkt_visits')->cascadeOnDelete();
        });

        Schema::create('mkt_farm_surveys', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('party_id')->index();
            $table->unsignedBigInteger('visit_id')->nullable()->index();
            $table->unsignedBigInteger('employee_id')->index();
            $table->date('survey_date')->index();
            $table->string('farm_type', 80)->nullable();
            $table->decimal('bird_capacity', 14, 2)->nullable();
            $table->decimal('current_birds', 14, 2)->nullable();
            $table->string('housing_type', 80)->nullable();
            $table->string('feed_brand', 120)->nullable();
            $table->text('notes')->nullable();
            $table->string('status', 30)->default('submitted')->index();
            $table->timestamps();
            $table->index(['employee_id', 'survey_date']);
            $table->foreign('party_id')->references('id')->on('mkt_parties')->cascadeOnDelete();
            $table->foreign('visit_id')->references('id')->on('mkt_visits')->nullOnDelete();
        });

        Schema::create('mkt_survey_values', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('farm_survey_id')->index();
            $table->string('metric_key', 80)->index();
            $table->string('metric_label', 160)->nullable();
            $table->string('value_text', 500)->nullable();
            $table->decimal('value_number', 14, 3)->nullable();
            $table->string('unit', 40)->nullable();
            $table->timestamps();
            $table->unique(['farm_survey_id', 'metric_key']);
            $table->foreign('farm_survey_id')->references('id')->on('mkt_farm_surveys')->cascadeOnDelete();
        });

        Schema::create('mkt_followups', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('party_id')->index();
            $table->unsignedBigInteger('visit_id')->nullable()->index();
            $table->unsignedBigInteger('employee_id')->index();
            $table->unsignedBigInteger('assigned_to_employee_id')->nullable()->index();
            $table->date('due_date')->nullable()->index();
            $table->string('action_type', 80)->nullable();
            $table->string('priority', 30)->default('normal')->index();
            $table->string('status', 30)->default('open')->index(); // open|done|cancelled
            $table->text('notes')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();
            $table->index(['employee_id', 'status']);
            $table->foreign('party_id')->references('id')->on('mkt_parties')->cascadeOnDelete();
            $table->foreign('visit_id')->references('id')->on('mkt_visits')->nullOnDelete();
        });

        Schema::create('mkt_attachments', function (Blueprint $table) {
            $table->id();
            $table->string('attachable_type', 80)->index();
            $table->unsignedBigInteger('attachable_id')->index();
            $table->unsignedBigInteger('uploaded_by_employee_id')->nullable()->index();
            $table->string('disk', 40)->default('public');
            $table->string('path', 500);
            $table->string('url', 500)->nullable();
            $table->string('original_name', 255)->nullable();
            $table->string('mime_type', 80)->nullable();
            $table->unsignedInteger('size_bytes')->nullable();
            $table->unsignedSmallInteger('width')->nullable();
            $table->unsignedSmallInteger('height')->nullable();
            $table->string('caption', 255)->nullable();
            $table->timestamps();
            $table->index(['attachable_type', 'attachable_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mkt_attachments');
        Schema::dropIfExists('mkt_followups');
        Schema::dropIfExists('mkt_survey_values');
        Schema::dropIfExists('mkt_farm_surveys');
        Schema::dropIfExists('mkt_visit_products');
        Schema::dropIfExists('mkt_visits');
        Schema::dropIfExists('mkt_party_products');
        Schema::dropIfExists('mkt_parties');
        Schema::dropIfExists('mkt_markets');
    }
};
