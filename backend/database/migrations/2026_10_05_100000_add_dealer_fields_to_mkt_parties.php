<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Adds dealer form fields that replaced Payment Mode and Lead Status on the
 * mobile dealer form, plus the Gelender / known-person column.
 *
 * Additive and nullable: existing rows are untouched, and the old
 * `payment_mode` / `lead_status` columns are retained so older clients and
 * reports that still read them keep working.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('mkt_parties', function (Blueprint $table) {
            $table->string('gelender', 150)->nullable()->after('trade_license_no');
            $table->string('customer_type', 30)->nullable()->after('payment_mode');
            $table->string('business_type', 30)->nullable()->after('customer_type');
        });
    }

    public function down(): void
    {
        Schema::table('mkt_parties', function (Blueprint $table) {
            $table->dropColumn(['business_type', 'customer_type', 'gelender']);
        });
    }
};
