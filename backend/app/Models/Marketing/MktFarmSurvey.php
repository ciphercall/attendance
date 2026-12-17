<?php

namespace App\Models\Marketing;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

class MktFarmSurvey extends Model
{
    use SoftDeletes;

    protected $table = 'mkt_farm_surveys';

    protected $fillable = [
        'public_id',
        'party_id',
        'dealer_party_id',
        'visit_id',
        'employee_id',
        'survey_date',
        'survey_type',
        'hatch_date',
        'receiving_date',
        'receiving_time',
        'breed',
        'doc_company',
        'feed_company',
        'farming_years',
        'farm_type',
        'age_days',
        'quantity',
        'quantity_unit_id',
        'chicks_product_id',
        'chicks_brand',
        'mortality_quantity',
        'total_mortality',
        'present_mortality',
        'mortality_percent',
        'rest_of_birds',
        'feed_product_id',
        'bird_capacity',
        'current_birds',
        'housing_type',
        'shed_design',
        'curtain_type',
        'floor_type',
        'feeder_qty',
        'drinker_qty',
        'avg_temperature',
        'space_note',
        'feed_brand',
        'total_feed_intake_kg',
        'avg_feed_intake_kg',
        'production_percent',
        'fcr',
        'avg_body_weight_kg',
        'total_body_weight_kg',
        'bag_weight_kg',
        'uniformity_percent',
        'biosecurity_rating',
        'management_rating',
        'disease_present',
        'disease_details',
        'technical_support_rating',
        'economic_solvency_rating',
        'problems',
        'recommendation',
        'notes',
        'comments',
        'territory',
        'zone',
        'extra_data',
        'status',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'survey_date' => 'date',
            'hatch_date' => 'date',
            'receiving_date' => 'date',
            'bird_capacity' => 'decimal:2',
            'current_birds' => 'decimal:2',
            'quantity' => 'decimal:4',
            'mortality_quantity' => 'decimal:4',
            'total_mortality' => 'decimal:4',
            'present_mortality' => 'decimal:4',
            'mortality_percent' => 'decimal:2',
            'rest_of_birds' => 'decimal:4',
            'farming_years' => 'decimal:2',
            'total_feed_intake_kg' => 'decimal:4',
            'avg_feed_intake_kg' => 'decimal:4',
            'production_percent' => 'decimal:2',
            'fcr' => 'decimal:4',
            'avg_body_weight_kg' => 'decimal:4',
            'total_body_weight_kg' => 'decimal:4',
            'bag_weight_kg' => 'decimal:4',
            'feeder_qty' => 'decimal:2',
            'drinker_qty' => 'decimal:2',
            'avg_temperature' => 'decimal:2',
            'uniformity_percent' => 'decimal:2',
            'disease_present' => 'boolean',
            'extra_data' => 'array',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (MktFarmSurvey $survey) {
            if (empty($survey->public_id)) {
                $survey->public_id = (string) Str::uuid();
            }
        });
    }

    public function party(): BelongsTo
    {
        return $this->belongsTo(MktParty::class, 'party_id');
    }

    public function dealerParty(): BelongsTo
    {
        return $this->belongsTo(MktParty::class, 'dealer_party_id');
    }

    public function visit(): BelongsTo
    {
        return $this->belongsTo(MktVisit::class, 'visit_id');
    }

    public function values(): HasMany
    {
        return $this->hasMany(MktSurveyValue::class, 'farm_survey_id');
    }

    public function surveyValues(): HasMany
    {
        return $this->values();
    }

    public function attachments(): MorphMany
    {
        return $this->morphMany(MktAttachment::class, 'attachable');
    }
}
