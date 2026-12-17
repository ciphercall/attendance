<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DeviceUserChangeTask extends Model
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_QUEUED = 'queued';

    public const STATUS_EXPIRED = 'expired';

    public const ACTION_ADD = 'add';

    public const ACTION_DELETE = 'delete';

    protected $table = 'device_user_change_tasks';

    protected $fillable = [
        'batch_id',
        'attendance_device_id',
        'device_sn',
        'device_type',
        'erp_employee_id',
        'pin',
        'action',
        'status',
        'attempts',
        'last_error',
        'available_at',
        'processed_at',
    ];

    protected function casts(): array
    {
        return [
            'batch_id' => 'integer',
            'attendance_device_id' => 'integer',
            'erp_employee_id' => 'integer',
            'attempts' => 'integer',
            'available_at' => 'datetime',
            'processed_at' => 'datetime',
        ];
    }

    public function batch(): BelongsTo
    {
        return $this->belongsTo(DeviceUserChangeBatch::class, 'batch_id');
    }

    public function device(): BelongsTo
    {
        return $this->belongsTo(AttendanceDevice::class, 'attendance_device_id');
    }
}
