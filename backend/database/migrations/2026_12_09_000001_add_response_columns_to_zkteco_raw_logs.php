<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The raw log recorded the request but never our answer, so a 500 and a 200 were
 * indistinguishable in the only table that captures delivery. Without this a
 * stalled terminal cannot be told apart from a rejected upload.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('zkteco_raw_logs', function (Blueprint $table): void {
            if (! Schema::hasColumn('zkteco_raw_logs', 'response_status')) {
                $table->unsignedSmallInteger('response_status')->nullable();
            }

            if (! Schema::hasColumn('zkteco_raw_logs', 'response_preview')) {
                $table->text('response_preview')->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('zkteco_raw_logs', function (Blueprint $table): void {
            if (Schema::hasColumn('zkteco_raw_logs', 'response_preview')) {
                $table->dropColumn('response_preview');
            }

            if (Schema::hasColumn('zkteco_raw_logs', 'response_status')) {
                $table->dropColumn('response_status');
            }
        });
    }
};
