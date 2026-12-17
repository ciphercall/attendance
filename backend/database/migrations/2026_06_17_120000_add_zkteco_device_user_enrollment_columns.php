<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('zkteco_device_users', function (Blueprint $table): void {
            if (! Schema::hasColumn('zkteco_device_users', 'privilege')) {
                $table->unsignedTinyInteger('privilege')->default(0)->after('status');
            }
            if (! Schema::hasColumn('zkteco_device_users', 'card_no')) {
                $table->string('card_no', 64)->nullable()->after('privilege');
            }
            if (! Schema::hasColumn('zkteco_device_users', 'group_id')) {
                $table->unsignedTinyInteger('group_id')->default(1)->after('card_no');
            }
            if (! Schema::hasColumn('zkteco_device_users', 'disabled')) {
                $table->boolean('disabled')->default(false)->after('group_id');
            }
            if (! Schema::hasColumn('zkteco_device_users', 'face_template')) {
                $table->longText('face_template')->nullable()->after('disabled');
            }
            if (! Schema::hasColumn('zkteco_device_users', 'fingerprint_template')) {
                $table->longText('fingerprint_template')->nullable()->after('face_template');
            }
        });
    }

    public function down(): void
    {
        Schema::table('zkteco_device_users', function (Blueprint $table): void {
            foreach (['privilege', 'card_no', 'group_id', 'disabled', 'face_template', 'fingerprint_template'] as $column) {
                if (Schema::hasColumn('zkteco_device_users', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
