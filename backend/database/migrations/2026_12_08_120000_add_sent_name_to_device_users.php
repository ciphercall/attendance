<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Separate what we asked a terminal to store from what it reports back.
 *
 * `name` is the terminal's truth: both importers overwrite it with whatever the
 * device returns. Without a second column the panel therefore cannot show
 * whether a rename was ever applied, which is why two rounds of name fixes could
 * not be verified. `sent_name` records the last name we queued;
 * `name_confirmed_at` is stamped when the device reports that exact value back.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('zkteco_device_users', function (Blueprint $table): void {
            $table->string('sent_name')->nullable()->after('name');
            $table->timestamp('name_confirmed_at')->nullable()->after('sent_name');
        });

        Schema::table('hikvision_device_users', function (Blueprint $table): void {
            $table->string('sent_name')->nullable()->after('name');
            $table->timestamp('name_confirmed_at')->nullable()->after('sent_name');
        });
    }

    public function down(): void
    {
        Schema::table('zkteco_device_users', function (Blueprint $table): void {
            $table->dropColumn(['sent_name', 'name_confirmed_at']);
        });

        Schema::table('hikvision_device_users', function (Blueprint $table): void {
            $table->dropColumn(['sent_name', 'name_confirmed_at']);
        });
    }
};
