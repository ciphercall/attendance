<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('erp_employees', 'employment_status')) {
            Schema::table('erp_employees', function (Blueprint $table): void {
                // Only approved employees belong on the terminals. HRM's directory
                // feed is already approved-only, but local rows were never pruned,
                // so terminated staff lingered on every device forever. This
                // column is the local truth the sync scope filters on.
                $table->string('employment_status', 20)->default('approved')->after('name');
                $table->index('employment_status');
            });
        }

        if (! Schema::hasColumn('erp_employees', 'status_changed_at')) {
            Schema::table('erp_employees', function (Blueprint $table): void {
                $table->timestamp('status_changed_at')->nullable()->after('employment_status');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('erp_employees', 'status_changed_at')) {
            Schema::table('erp_employees', function (Blueprint $table): void {
                $table->dropColumn('status_changed_at');
            });
        }

        if (Schema::hasColumn('erp_employees', 'employment_status')) {
            Schema::table('erp_employees', function (Blueprint $table): void {
                $table->dropIndex(['employment_status']);
                $table->dropColumn('employment_status');
            });
        }
    }
};
