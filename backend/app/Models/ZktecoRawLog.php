<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ZktecoRawLog extends Model
{
    protected $table = 'zkteco_raw_logs';

    protected $fillable = [
        'device_sn',
        'endpoint',
        'method',
        'log_tier',
        'ip',
        'user_agent',
        'content_type',
        'query_params',
        'form_params',
        'headers',
        'raw_body',
        'sn',
        'payload_preview',
        'processed_at',
        'body_purged_at',
        'response_status',
        'response_preview',
    ];

    protected function casts(): array
    {
        return [
            'query_params' => 'array',
            'form_params' => 'array',
            'headers' => 'array',
            'processed_at' => 'datetime',
            'body_purged_at' => 'datetime',
            'response_status' => 'integer',
        ];
    }
}
