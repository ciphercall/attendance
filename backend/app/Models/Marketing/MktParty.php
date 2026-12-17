<?php

namespace App\Models\Marketing;

use App\Models\Concerns\HasNormalizedAddress;
use App\Support\Marketing\PhoneNormaliser;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

class MktParty extends Model
{
    use HasNormalizedAddress;
    use SoftDeletes;

    protected $table = 'mkt_parties';

    protected $fillable = [
        'public_id',
        'party_type',
        'name',
        'trade_name',
        'code',
        'contact_person',
        'owner_name',
        'phone',
        'alt_phone',
        'email',
        'nid_no',
        'trade_license_no',
        'address',
        'business_years',
        'farm_type',
        'visit_type',
        'capacity',
        'capacity_limit',
        'capacity_unit_id',
        'credit_limit',
        'payment_mode',
        'customer_type',
        'business_type',
        'gelender',
        'market_id',
        'zone_id',
        'zone_name',
        'parent_party_id',
        'existing_dealer_id',
        'company_id',
        'company_name',
        'sector_id',
        'sector_name',
        // HRM's portable sector code; `sector_id` and `sector_name` are the
        // officer's Sales pick and mean nothing outside this database.
        'sector_code',
        'owner_employee_id',
        'created_by_employee_id',
        'lat',
        'lng',
        'status',
        'lead_status',
        'notes',
        'extra_data',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'lat' => 'decimal:7',
            'lng' => 'decimal:7',
            'business_years' => 'decimal:2',
            'capacity' => 'decimal:4',
            'capacity_limit' => 'decimal:4',
            'credit_limit' => 'decimal:2',
            'extra_data' => 'array',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (MktParty $party) {
            if (empty($party->public_id)) {
                $party->public_id = (string) Str::uuid();
            }
            if (empty($party->owner_name) && ! empty($party->contact_person)) {
                $party->owner_name = $party->contact_person;
            }
        });

        // `phone` carries a unique index, and that index compares raw strings.
        // Normalising on every save is what makes it meaningful: otherwise
        // 01712345678 and +8801712345678 would both be accepted for the same
        // subscriber. `saving`, not `creating`, so a PUT that reformats the
        // number is normalised too.
        static::saving(function (MktParty $party) {
            PhoneNormaliser::applyTo($party);
        });
    }

    public function market(): BelongsTo
    {
        return $this->belongsTo(MktMarket::class, 'market_id');
    }

    public function parentParty(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_party_id');
    }

    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_party_id');
    }

    public function products(): HasMany
    {
        return $this->hasMany(MktPartyProduct::class, 'party_id');
    }

    public function visits(): HasMany
    {
        return $this->hasMany(MktVisit::class, 'party_id');
    }

    public function farmSurveys(): HasMany
    {
        return $this->hasMany(MktFarmSurvey::class, 'party_id');
    }

    public function followups(): HasMany
    {
        return $this->hasMany(MktFollowup::class, 'party_id');
    }

    public function attachments(): MorphMany
    {
        return $this->morphMany(MktAttachment::class, 'attachable');
    }
}
