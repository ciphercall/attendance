<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('hikvision_devices') || ! Schema::hasColumn('hikvision_devices', 'push_password')) {
            return;
        }

        // Read the config file directly: the updater runs migrations before it
        // rebuilds the config cache, so config() can still hold the old key.
        $config = require config_path('hikvision.php');
        $password = (string) ($config['auth']['password'] ?? '');
        $username = (string) ($config['auth']['username'] ?? 'admin');

        $update = [
            'auth_challenge' => null,
            'auth_challenge_at' => null,
            'login_attempts' => 0,
            'locked_until' => null,
            'updated_at' => now(),
        ];

        if ($username !== '') {
            $update['push_username'] = $username;
        }

        if ($password !== '') {
            $update['push_password'] = Crypt::encryptString($password);
        }

        DB::table('hikvision_devices')->update($update);
    }

    public function down(): void
    {
        // Data correction only; nothing to roll back.
    }
};
