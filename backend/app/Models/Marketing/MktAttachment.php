<?php

namespace App\Models\Marketing;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;

class MktAttachment extends Model
{
    protected $table = 'mkt_attachments';

    protected $fillable = [
        'attachable_type',
        'attachable_id',
        'file_type',
        'uploaded_by_employee_id',
        'disk',
        'path',
        'url',
        'original_name',
        'mime_type',
        'size_bytes',
        'width',
        'height',
        'caption',
    ];

    protected function casts(): array
    {
        return [
            'size_bytes' => 'integer',
            'width' => 'integer',
            'height' => 'integer',
        ];
    }

    public function attachable(): MorphTo
    {
        return $this->morphTo();
    }
}
