<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SmsConfig extends Model
{
    protected $table = 'sms_configs';

    protected $fillable = [
        'provider',
        'api_key',
        'sender',
        'is_active',
    ];

    protected $casts = [
        'is_active' => 'boolean',
    ];
}
