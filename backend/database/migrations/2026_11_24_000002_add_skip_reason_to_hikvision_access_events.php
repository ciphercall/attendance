<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('hikvision_access_events', 'skip_reason')) {
            return;
        }

        Schema::table('hikvision_access_events', function (Blueprint $table): void {
            $table->string('skip_reason', 40)->nullable()->index();
            $table->string('mapping_source', 40)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('hikvision_access_events', function (Blueprint $table): void {
            $table->dropIndex(['skip_reason']);
            $table->dropColumn(['skip_reason', 'mapping_source']);
        });
    }
};
