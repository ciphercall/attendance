<?php

namespace App\Models\Marketing;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

class MktVisit extends Model
{
    use SoftDeletes;

    protected $table = 'mkt_visits';

    protected $fillable = [
        'public_id',
        'client_uuid',
        'visit_no',
        'party_id',
        'employee_id',
        'company_id',
        'sector_id',
        // HRM's portable sector code. A visit inherits the party's code when the
        // request does not carry one.
        'sector_code',
        'market_id',
        'zone_id',
        'zone_name',
        'visit_date',
        'visit_type',
        'check_in_at',
        'check_out_at',
        'check_in_lat',
        'check_in_lng',
        'check_out_lat',
        'check_out_lng',
        'geo_verified',
        'purpose',
        'objective',
        'findings',
        'feed_findings',
        'chicks_findings',
        'result',
        'outcome',
        'next_plan',
        'next_visit_date',
        'order_amount',
        'collection_amount',
        'status',
        'notes',
        'extra_data',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'visit_date' => 'date',
            'next_visit_date' => 'date',
            'check_in_at' => 'datetime',
            'check_out_at' => 'datetime',
            'check_in_lat' => 'decimal:7',
            'check_in_lng' => 'decimal:7',
            'check_out_lat' => 'decimal:7',
            'check_out_lng' => 'decimal:7',
            'geo_verified' => 'boolean',
            'order_amount' => 'decimal:2',
            'collection_amount' => 'decimal:2',
            'extra_data' => 'array',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (MktVisit $visit) {
            if (empty($visit->public_id)) {
                $visit->public_id = (string) Str::uuid();
            }
            if (empty($visit->visit_type)) {
                $visit->visit_type = 'regular';
            }
            if (empty($visit->objective) && ! empty($visit->purpose)) {
                $visit->objective = $visit->purpose;
            }
        });

        static::created(function (MktVisit $visit) {
            if (empty($visit->visit_no)) {
                $visit->visit_no = 'MV'.now()->format('ymd').str_pad((string) $visit->id, 6, '0', STR_PAD_LEFT);
                $visit->saveQuietly();
            }
        });
    }

    public function party(): BelongsTo
    {
        return $this->belongsTo(MktParty::class, 'party_id');
    }

    public function market(): BelongsTo
    {
        return $this->belongsTo(MktMarket::class, 'market_id');
    }

    public function products(): HasMany
    {
        return $this->hasMany(MktVisitProduct::class, 'visit_id');
    }

    public function farmSurveys(): HasMany
    {
        return $this->hasMany(MktFarmSurvey::class, 'visit_id');
    }

    public function followups(): HasMany
    {
        return $this->hasMany(MktFollowup::class, 'visit_id');
    }

    public function attachments(): MorphMany
    {
        return $this->morphMany(MktAttachment::class, 'attachable');
    }
}
