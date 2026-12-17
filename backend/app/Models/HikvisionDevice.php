<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class HikvisionDevice extends Model
{
    protected $table = 'hikvision_devices';

    protected $fillable = [
        'attendance_device_id',
        'device_id',
        'serial_no',
        'model',
        'firmware',
        'protocol_version',
        'push_username',
        'push_password',
        'auth_salt',
        'auth_iterations',
        'auth_challenge',
        'auth_challenge_at',
        'login_attempts',
        'locked_until',
        'data_encryption',
        'status',
        'last_registered_at',
        'last_seen_at',
        'capabilities',
        'settings',
    ];

    protected $hidden = [
        'push_password',
    ];

    protected function casts(): array
    {
        return [
            'push_password' => 'encrypted',
            'data_encryption' => 'boolean',
            'auth_iterations' => 'integer',
            'auth_challenge_at' => 'datetime',
            'locked_until' => 'datetime',
            'last_registered_at' => 'datetime',
            'last_seen_at' => 'datetime',
            'capabilities' => 'array',
            'settings' => 'array',
        ];
    }

    public function attendanceDevice(): BelongsTo
    {
        return $this->belongsTo(AttendanceDevice::class, 'attendance_device_id');
    }

    public function users(): HasMany
    {
        return $this->hasMany(HikvisionDeviceUser::class, 'device_id', 'device_id');
    }

    public function commands(): HasMany
    {
        return $this->hasMany(HikvisionDeviceCommand::class, 'device_id', 'device_id');
    }

    public function deviceUserCount(): int
    {
        // Rows we marked deleted are no longer on the terminal; counting them
        // is what kept a purged device's roster number at its old value.
        return $this->users()
            ->where(function ($query): void {
                $query->whereNull('status')->orWhere('status', '!=', 'deleted');
            })
            ->count();
    }
}
