<?php

namespace App\Models\Marketing;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MktSurveyValue extends Model
{
    protected $table = 'mkt_survey_values';

    protected $fillable = [
        'farm_survey_id',
        'metric_code',
        'metric_key',
        'metric_label',
        'value_text',
        'value_number',
        'boolean_value',
        'date_value',
        'unit',
        'unit_id',
        'remarks',
    ];

    protected function casts(): array
    {
        return [
            'value_number' => 'decimal:3',
            'boolean_value' => 'boolean',
            'date_value' => 'date',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (MktSurveyValue $value) {
            if (empty($value->metric_code) && ! empty($value->metric_key)) {
                $value->metric_code = $value->metric_key;
            }
            if (empty($value->metric_key) && ! empty($value->metric_code)) {
                $value->metric_key = $value->metric_code;
            }
        });
    }

    public function farmSurvey(): BelongsTo
    {
        return $this->belongsTo(MktFarmSurvey::class, 'farm_survey_id');
    }
}
