<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AttendanceSupervisorAssignment extends Model
{
    protected $fillable = [
        'sector_id',
        'leader_employee_id',
        'subordinate_employee_id',
        'is_active',
    ];

    protected $casts = [
        'is_active' => 'boolean',
    ];
}
