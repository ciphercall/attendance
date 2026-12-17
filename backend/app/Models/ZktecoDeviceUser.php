<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class ZktecoDeviceUser extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'device_sn',
        'sector_id',
        'employee_id',
        'pin',
        'name',
        'sent_name',
        'name_confirmed_at',
        'device_password',
        'status',
        'privilege',
        'card_no',
        'group_id',
        'disabled',
        'face_template',
        'fingerprint_template',
    ];

    protected function casts(): array
    {
        return [
            'disabled' => 'boolean',
            'name_confirmed_at' => 'datetime',
        ];
    }

    /**
     * Whether the terminal reports the name we last asked it to store.
     * null = never pushed, or pushed but the device has not reported a name yet.
     */
    public function nameApplied(): ?bool
    {
        if (blank($this->sent_name)) {
            return null;
        }

        // A queued rename sets sent_name but leaves `name` as whatever the device
        // last reported. With no report at all we cannot claim it was applied.
        if (blank($this->name)) {
            return null;
        }

        return trim((string) $this->name) === trim((string) $this->sent_name);
    }

    public function getEmployeeIdAttribute(): ?int
    {
        return isset($this->attributes['employee_id']) ? (int) $this->attributes['employee_id'] : null;
    }

    public function setEmployeeIdAttribute($value): void
    {
        $this->attributes['employee_id'] = $value;
    }

    public function isMarkedDeleted(): bool
    {
        return $this->trashed() || (string) ($this->status ?? '') === 'deleted';
    }
}
