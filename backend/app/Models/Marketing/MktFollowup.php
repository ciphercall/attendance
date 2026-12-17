<?php

namespace App\Models\Marketing;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphMany;

class MktFollowup extends Model
{
    protected $table = 'mkt_followups';

    protected $fillable = [
        'party_id',
        'visit_id',
        'employee_id',
        'assigned_to_employee_id',
        'due_date',
        'action_type',
        'title',
        'description',
        'priority',
        'status',
        'notes',
        'completion_note',
        'completed_at',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'due_date' => 'date',
            'completed_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (MktFollowup $followup) {
            if (empty($followup->title)) {
                $followup->title = $followup->action_type ?: 'Follow-up';
            }
            if (empty($followup->priority)) {
                $followup->priority = 'medium';
            }
            if ($followup->priority === 'normal') {
                $followup->priority = 'medium';
            }
            if ($followup->status === 'done') {
                $followup->status = 'completed';
            }
        });
    }

    public function party(): BelongsTo
    {
        return $this->belongsTo(MktParty::class, 'party_id');
    }

    public function visit(): BelongsTo
    {
        return $this->belongsTo(MktVisit::class, 'visit_id');
    }

    public function attachments(): MorphMany
    {
        return $this->morphMany(MktAttachment::class, 'attachable');
    }
}
