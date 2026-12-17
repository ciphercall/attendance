<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

class AttendanceDevice extends Model
{
    use SoftDeletes;

    protected $table = 'new_attendance_devices';

    protected $fillable = [
        'device_sn',
        'device_identifier',
        'device_name',
        'device_type',
        'model',
        'model_source',
        'model_registered_at',
        'model_registered_by',
        'sector_id',
        'status',
        'registered_users_count',
        'observed_user_high_water',
        'observed_user_high_water_at',
    ];

    protected function casts(): array
    {
        return [
            'sector_id' => 'integer',
            'registered_users_count' => 'integer',
            'model_registered_at' => 'datetime',
            'model_registered_by' => 'integer',
            'observed_user_high_water' => 'integer',
            'observed_user_high_water_at' => 'datetime',
        ];
    }

    public function scopeApproved(Builder $query): Builder
    {
        return $query->where('status', 'approved');
    }

    /**
     * Devices the sync layer can talk to (both vendors have a command queue).
     */
    public function scopeSyncable(Builder $query): Builder
    {
        return $query->whereIn('device_type', ['zkteco', 'hikvision']);
    }

    public function hikvisionDevice(): HasOne
    {
        return $this->hasOne(HikvisionDevice::class, 'attendance_device_id');
    }

    public function syncStates(): HasMany
    {
        return $this->hasMany(DeviceUserSyncState::class, 'attendance_device_id');
    }

    public function deviceLabel(): string
    {
        $name = trim((string) ($this->device_name ?? ''));
        if ($name !== '') {
            return $name;
        }

        $identifier = trim((string) ($this->device_identifier ?? $this->device_sn ?? ''));

        return $identifier !== '' ? $identifier : 'Device #'.$this->id;
    }
}
