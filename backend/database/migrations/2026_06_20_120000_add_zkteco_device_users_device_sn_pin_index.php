<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('zkteco_device_users', function (Blueprint $table): void {
            $table->index(['device_sn', 'pin'], 'zkteco_device_users_device_sn_pin_index');
        });
    }

    public function down(): void
    {
        Schema::table('zkteco_device_users', function (Blueprint $table): void {
            $table->dropIndex('zkteco_device_users_device_sn_pin_index');
        });
    }
};
