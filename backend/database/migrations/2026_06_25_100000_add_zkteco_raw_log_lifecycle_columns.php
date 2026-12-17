<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('zkteco_raw_logs', function (Blueprint $table): void {
            if (! Schema::hasColumn('zkteco_raw_logs', 'log_tier')) {
                $table->string('log_tier', 20)->default('full')->after('endpoint');
            }
            if (! Schema::hasColumn('zkteco_raw_logs', 'processed_at')) {
                $table->timestamp('processed_at')->nullable()->index();
            }
            if (! Schema::hasColumn('zkteco_raw_logs', 'body_purged_at')) {
                $table->timestamp('body_purged_at')->nullable()->index();
            }
        });
    }

    public function down(): void
    {
        Schema::table('zkteco_raw_logs', function (Blueprint $table): void {
            foreach (['log_tier', 'processed_at', 'body_purged_at'] as $column) {
                if (Schema::hasColumn('zkteco_raw_logs', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
