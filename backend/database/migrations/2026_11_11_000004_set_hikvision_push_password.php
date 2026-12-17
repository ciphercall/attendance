<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('hikvision_devices')) {
            return;
        }

        $update = [
            'auth_challenge' => null,
            'auth_challenge_at' => null,
            'login_attempts' => 0,
            'locked_until' => null,
            'updated_at' => now(),
        ];

        if (Schema::hasColumn('hikvision_devices', 'push_username')) {
            $update['push_username'] = 'admin';
        }

        if (Schema::hasColumn('hikvision_devices', 'push_password')) {
            $update['push_password'] = Crypt::encryptString('HikPushKey2026');
        }

        DB::table('hikvision_devices')->update($update);
    }

    public function down(): void
    {
        // Data correction only; nothing to roll back.
    }
};
