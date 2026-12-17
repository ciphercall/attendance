<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ErpDepartment extends Model
{
    protected $table = 'erp_departments';

    protected $fillable = [
        'name',
        'synced_at',
    ];

    protected function casts(): array
    {
        return [
            'synced_at' => 'datetime',
        ];
    }

    public function designations(): HasMany
    {
        return $this->hasMany(ErpDesignation::class, 'department_id');
    }
}
