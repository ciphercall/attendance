<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class HikvisionDeviceUser extends Model
{
    protected $table = 'hikvision_device_users';

    protected $fillable = [
        'device_id',
        'employee_no',
        'employee_id',
        'name',
        'sent_name',
        'name_confirmed_at',
        'card_no',
        'password',
        'privilege',
        'group_id',
        'disabled',
        'face_template',
        'face_template_format',
        'fingerprint_templates',
        'status',
        'synced_at',
    ];

    protected $hidden = [
        'password',
    ];

    protected function casts(): array
    {
        return [
            'disabled' => 'boolean',
            'fingerprint_templates' => 'array',
            'synced_at' => 'datetime',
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
}
