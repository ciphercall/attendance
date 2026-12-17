<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ErpSector extends Model
{
    protected $table = 'erp_sectors';

    public $incrementing = false;

    protected $keyType = 'int';

    protected $fillable = [
        'id',
        'sector_code',
        'name',
        'is_farm',
        'synced_at',
    ];

    protected function casts(): array
    {
        return [
            'id' => 'integer',
            'sector_code' => 'integer',
            'is_farm' => 'boolean',
            'synced_at' => 'datetime',
        ];
    }

    public function employees(): HasMany
    {
        return $this->hasMany(ErpEmployee::class, 'sector_id');
    }
}
