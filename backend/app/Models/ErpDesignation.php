<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ErpDesignation extends Model
{
    protected $table = 'erp_designations';

    protected $fillable = [
        'name',
        'department_id',
        'synced_at',
    ];

    protected function casts(): array
    {
        return [
            'department_id' => 'integer',
            'synced_at' => 'datetime',
        ];
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(ErpDepartment::class, 'department_id');
    }

    public function employees(): HasMany
    {
        return $this->hasMany(ErpEmployee::class, 'designation_id');
    }
}
