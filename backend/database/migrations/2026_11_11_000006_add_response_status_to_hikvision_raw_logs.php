<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('hikvision_raw_logs') || Schema::hasColumn('hikvision_raw_logs', 'response_status')) {
            return;
        }

        Schema::table('hikvision_raw_logs', function (Blueprint $table) {
            $table->unsignedSmallInteger('response_status')->nullable();
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('hikvision_raw_logs') || ! Schema::hasColumn('hikvision_raw_logs', 'response_status')) {
            return;
        }

        Schema::table('hikvision_raw_logs', function (Blueprint $table) {
            $table->dropColumn('response_status');
        });
    }
};
