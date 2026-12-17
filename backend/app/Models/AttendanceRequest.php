<?php

namespace App\Models;

use App\Models\Concerns\HasNormalizedAddress;
use Illuminate\Database\Eloquent\Model;

class AttendanceRequest extends Model
{
    use HasNormalizedAddress;

    protected $table = 'new_attendance_requests';

    protected $fillable = [
        'employee_id',
        'sector_id',
        'device_sector_id',
        'device_type',
        'device_identifier',
        'request_type',
        'workflow_stage',
        'request_date',
        'requested_in_time',
        'requested_out_time',
        'late_minutes',
        'outside_window',
        'time_source',
        'lat',
        'lng',
        'address',
        'requested_in_lat',
        'requested_in_lng',
        'requested_in_address',
        'requested_out_lat',
        'requested_out_lng',
        'requested_out_address',
        'face_verified',
        'reason',
        'status',
        'supervisor_status',
        'supervisor_remarks',
        'hr_status',
        'hr_remarks',
        'mirrored_at',
    ];

    protected function casts(): array
    {
        return [
            'request_date' => 'date',
            'requested_in_time' => 'datetime',
            'requested_out_time' => 'datetime',
            'late_minutes' => 'integer',
            'outside_window' => 'boolean',
            'lat' => 'float',
            'lng' => 'float',
            'requested_in_lat' => 'float',
            'requested_in_lng' => 'float',
            'requested_out_lat' => 'float',
            'requested_out_lng' => 'float',
            'face_verified' => 'boolean',
            'mirrored_at' => 'datetime',
        ];
    }
}
