<?php

namespace App\Models;

use App\Support\Devices\DeviceUserSyncStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DeviceUserSyncState extends Model
{
    protected $table = 'device_user_sync_states';

    protected $fillable = [
        'employee_id',
        'attendance_device_id',
        'vendor',
        'pin_synced_at',
        'card_synced_at',
        'password_synced_at',
        'face_synced_at',
        'fingerprint_synced_at',
        'last_synced_at',
        'last_attempted_at',
        'last_status',
        'last_error',
    ];

    protected function casts(): array
    {
        return [
            'employee_id' => 'integer',
            'attendance_device_id' => 'integer',
            'pin_synced_at' => 'datetime',
            'card_synced_at' => 'datetime',
            'password_synced_at' => 'datetime',
            'face_synced_at' => 'datetime',
            'fingerprint_synced_at' => 'datetime',
            'last_synced_at' => 'datetime',
            'last_attempted_at' => 'datetime',
        ];
    }

    public function device(): BelongsTo
    {
        return $this->belongsTo(AttendanceDevice::class, 'attendance_device_id');
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(ErpEmployee::class, 'employee_id', 'erp_employee_id');
    }

    public function statusLabel(): string
    {
        $status = (string) ($this->last_status ?? DeviceUserSyncStatus::NOT_SYNCED);

        return match ($status) {
            'queued' => DeviceUserSyncStatus::label(DeviceUserSyncStatus::PENDING),
            default => DeviceUserSyncStatus::label($status),
        };
    }
}
