<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class DeviceUserChangeBatch extends Model
{
    protected $table = 'device_user_change_batches';

    protected $fillable = [
        'request_id',
        'erp_employee_id',
        'action',
        'source',
        'summary',
    ];

    protected function casts(): array
    {
        return [
            'summary' => 'array',
            'erp_employee_id' => 'integer',
        ];
    }

    public function tasks(): HasMany
    {
        return $this->hasMany(DeviceUserChangeTask::class, 'batch_id');
    }
}
