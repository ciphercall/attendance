<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('zkteco_device_users', function (Blueprint $table): void {
            if (! Schema::hasColumn('zkteco_device_users', 'deleted_at')) {
                $table->softDeletes();
            }
        });
    }

    public function down(): void
    {
        Schema::table('zkteco_device_users', function (Blueprint $table): void {
            if (Schema::hasColumn('zkteco_device_users', 'deleted_at')) {
                $table->dropSoftDeletes();
            }
        });
    }
};
