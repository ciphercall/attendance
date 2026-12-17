<?php

namespace App\Models\Marketing;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MktPartyProduct extends Model
{
    protected $table = 'mkt_party_products';

    protected $fillable = [
        'party_id',
        'company_id',
        'product_category_id',
        'product_id',
        'relation_type',
        'product_name',
        'category_name',
        'brand',
        'brand_name',
        'unit',
        'demand_qty',
        'stock_qty',
        'competitor_price',
        'competitor_brand',
        'competitor_company',
        'monthly_quantity',
        'current_stock',
        'unit_id',
        'unit_price',
        'is_our_product',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'demand_qty' => 'decimal:3',
            'stock_qty' => 'decimal:3',
            'competitor_price' => 'decimal:2',
            'monthly_quantity' => 'decimal:4',
            'current_stock' => 'decimal:4',
            'unit_price' => 'decimal:4',
            'is_our_product' => 'boolean',
        ];
    }

    public function party(): BelongsTo
    {
        return $this->belongsTo(MktParty::class, 'party_id');
    }
}
