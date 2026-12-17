<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MobileFcmToken extends Model
{
    protected $fillable = [
        'employee_id',
        'fcm_token',
        'device_id',
        'geo_tracking_enabled',
        'last_seen_at',
    ];

    protected function casts(): array
    {
        return [
            'geo_tracking_enabled' => 'boolean',
            'last_seen_at' => 'datetime',
        ];
    }
}
