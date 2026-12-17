<?php

namespace App\Models;

use App\Models\Concerns\HasNormalizedAddress;
use Illuminate\Database\Eloquent\Model;

class MobileLocationPing extends Model
{
    use HasNormalizedAddress;

    protected $fillable = [
        'employee_id',
        'lat',
        'lng',
        'address',
        'accuracy_m',
        'captured_at',
        'device_id',
        'source',
    ];

    protected function casts(): array
    {
        return [
            'lat' => 'float',
            'lng' => 'float',
            'accuracy_m' => 'float',
            'captured_at' => 'datetime',
        ];
    }
}
