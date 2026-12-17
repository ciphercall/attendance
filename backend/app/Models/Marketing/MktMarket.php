<?php

namespace App\Models\Marketing;

use App\Models\Concerns\HasNormalizedAddress;
use App\Support\Marketing\PhoneNormaliser;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Support\Str;

class MktMarket extends Model
{
    use HasNormalizedAddress;

    protected $table = 'mkt_markets';

    protected $fillable = [
        'name',
        'code',
        'phone',
        'company_id',
        'company_name',
        'sector_id',
        'sector_name',
        // HRM's portable sector code; `sector_id` and `sector_name` are the
        // officer's Sales pick and mean nothing outside this database.
        'sector_code',
        'zone_id',
        'zone_name',
        'division_name',
        'district',
        'upazila',
        'union_name',
        'village_name',
        'address',
        'lat',
        'lng',
        'status',
        'notes',
        'feed_share_percent',
        'chicks_share_percent',
        'product_types',
        'feed_dealer_count',
        'chicks_dealer_count',
        'broiler_farm_count',
        'layer_farm_count',
        'color_farm_count',
        'cock_farm_count',
        'competitor_companies',
        'created_by_employee_id',
        'updated_by_employee_id',
    ];

    protected function casts(): array
    {
        return [
            'lat' => 'decimal:7',
            'lng' => 'decimal:7',
            'feed_share_percent' => 'decimal:2',
            'chicks_share_percent' => 'decimal:2',
            'product_types' => 'array',
            'competitor_companies' => 'array',
        ];
    }

    protected static function booted(): void
    {
        // `phone` carries a unique index and that index compares raw strings.
        // Normalising on save is what stops the same number being registered
        // twice by writing it differently. `saving` covers PUT edits too.
        static::saving(function (MktMarket $market) {
            PhoneNormaliser::applyTo($market);
        });
    }

    public function parties(): HasMany
    {
        return $this->hasMany(MktParty::class, 'market_id');
    }

    public function visits(): HasMany
    {
        return $this->hasMany(MktVisit::class, 'market_id');
    }

    public function attachments(): MorphMany
    {
        return $this->morphMany(MktAttachment::class, 'attachable');
    }
}
