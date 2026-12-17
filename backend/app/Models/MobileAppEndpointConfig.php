<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MobileAppEndpointConfig extends Model
{
    protected $fillable = [
        'category',
        'key',
        'label',
        'backend',
        'method',
        'path_or_value',
        'enabled',
        'sort_order',
        'notes',
        'meta',
    ];

    protected function casts(): array
    {
        return [
            'enabled' => 'boolean',
            'meta' => 'array',
        ];
    }

    public function isBase(): bool
    {
        return $this->category === 'base';
    }

    public function isFeature(): bool
    {
        return $this->category === 'feature';
    }

    public function isEndpoint(): bool
    {
        return $this->category === 'endpoint';
    }
}
