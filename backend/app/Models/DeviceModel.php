<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One entry in the terminal-model catalogue. `name_key` is the normalised
 * grouping value; `name` is what the operator sees.
 */
class DeviceModel extends Model
{
    protected $fillable = [
        'vendor',
        'name',
        'name_key',
        'notes',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'created_by' => 'integer',
        ];
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
