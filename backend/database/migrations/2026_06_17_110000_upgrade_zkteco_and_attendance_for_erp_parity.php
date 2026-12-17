<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('zkteco_raw_logs', function (Blueprint $table): void {
            if (! Schema::hasColumn('zkteco_raw_logs', 'device_sn')) {
                $table->string('device_sn', 120)->nullable();
            }
            if (! Schema::hasColumn('zkteco_raw_logs', 'method')) {
                $table->string('method', 10)->nullable();
            }
            if (! Schema::hasColumn('zkteco_raw_logs', 'raw_body')) {
                $table->longText('raw_body')->nullable();
            }
            if (! Schema::hasColumn('zkteco_raw_logs', 'query_params')) {
                $table->json('query_params')->nullable();
            }
            if (! Schema::hasColumn('zkteco_raw_logs', 'form_params')) {
                $table->json('form_params')->nullable();
            }
            if (! Schema::hasColumn('zkteco_raw_logs', 'headers')) {
                $table->json('headers')->nullable();
            }
            if (! Schema::hasColumn('zkteco_raw_logs', 'ip')) {
                $table->string('ip', 45)->nullable();
            }
            if (! Schema::hasColumn('zkteco_raw_logs', 'user_agent')) {
                $table->text('user_agent')->nullable();
            }
            if (! Schema::hasColumn('zkteco_raw_logs', 'content_type')) {
                $table->string('content_type')->nullable();
            }
        });

        Schema::dropIfExists('zkteco_access_events');

        Schema::create('zkteco_access_events', function (Blueprint $table): void {
            $table->id();
            $table->string('event_hash', 64)->unique();
            $table->unsignedBigInteger('raw_log_id')->nullable()->index();
            $table->string('device_sn', 120)->index();
            $table->unsignedBigInteger('employee_id')->nullable()->index();
            $table->unsignedInteger('pin')->nullable()->index();
            $table->dateTime('event_time')->index();
            $table->unsignedSmallInteger('event_code')->default(0);
            $table->string('event_label', 120);
            $table->string('event_category', 20)->index();
            $table->unsignedSmallInteger('door_number')->default(1);
            $table->unsignedSmallInteger('in_out_status')->default(2);
            $table->string('in_out_label', 20)->default('n/a');
            $table->unsignedSmallInteger('verify_type')->default(0);
            $table->string('verify_label', 30)->default('Other');
            $table->unsignedInteger('event_index')->nullable();
            $table->boolean('mask_detected')->default(false);
            $table->string('mask_flag', 20)->nullable();
            $table->decimal('temperature', 5, 2)->nullable();
            $table->string('source', 20)->default('rtlog')->index();
            $table->json('payload')->nullable();
            $table->dateTime('recorded_at')->nullable()->index();
            $table->timestamps();
            $table->index(['device_sn', 'event_time']);
        });

        if (! Schema::hasTable('zkteco_device_commands')) {
            Schema::create('zkteco_device_commands', function (Blueprint $table): void {
                $table->id();
                $table->string('device_sn', 120)->index();
                $table->unsignedInteger('pin')->nullable()->index();
                $table->string('channel', 40)->default('getrequest');
                $table->text('command_template');
                $table->unsignedInteger('cmd_id')->nullable()->index();
                $table->string('status', 20)->default('pending')->index();
                $table->text('ack_payload')->nullable();
                $table->timestamp('sent_at')->nullable();
                $table->timestamp('acknowledged_at')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('zkteco_device_statuses')) {
            Schema::create('zkteco_device_statuses', function (Blueprint $table): void {
                $table->id();
                $table->string('status_hash', 64)->unique();
                $table->unsignedBigInteger('raw_log_id')->nullable()->index();
                $table->string('device_sn', 120)->index();
                $table->dateTime('status_time')->nullable()->index();
                $table->string('sensor', 40)->nullable();
                $table->string('relay', 40)->nullable();
                $table->string('alarm', 120)->nullable();
                $table->string('door', 40)->nullable();
                $table->string('source', 20)->default('rtstate')->index();
                $table->json('payload')->nullable();
                $table->dateTime('recorded_at')->nullable()->index();
                $table->timestamps();
            });
        }

        Schema::table('zkteco_device_users', function (Blueprint $table): void {
            if (! Schema::hasColumn('zkteco_device_users', 'sector_id')) {
                $table->unsignedBigInteger('sector_id')->nullable();
            }
            if (! Schema::hasColumn('zkteco_device_users', 'device_password')) {
                $table->string('device_password', 32)->nullable();
            }
            if (! Schema::hasColumn('zkteco_device_users', 'status')) {
                $table->string('status', 30)->default('active');
            }
        });

        Schema::table('new_attendance_requests', function (Blueprint $table): void {
            foreach ([
                'supervisor_remarks' => 'text',
                'hr_remarks' => 'text',
                'workflow_stage' => 'string:50',
                'request_type' => 'string:50',
                'device_identifier' => 'string:120',
            ] as $column => $type) {
                if (! Schema::hasColumn('new_attendance_requests', $column)) {
                    if (str_contains($type, ':')) {
                        [$kind, $len] = explode(':', $type);
                        $table->{$kind}($column, (int) $len)->nullable();
                    } else {
                        $table->{$type}($column)->nullable();
                    }
                }
            }
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('zkteco_device_statuses');
        Schema::dropIfExists('zkteco_device_commands');
    }
};
