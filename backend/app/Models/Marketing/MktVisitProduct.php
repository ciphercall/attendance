<?php

namespace App\Models\Marketing;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MktVisitProduct extends Model
{
    protected $table = 'mkt_visit_products';

    protected $fillable = [
        'visit_id',
        'product_category_id',
        'product_id',
        'observation_type',
        'product_name',
        'brand_name',
        'competitor_company',
        'unit',
        'quantity',
        'demand_quantity',
        'stock_quantity',
        'observed_stock',
        'order_qty',
        'unit_id',
        'unit_price',
        'price',
        'amount',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'observed_stock' => 'decimal:3',
            'order_qty' => 'decimal:3',
            'price' => 'decimal:2',
            'quantity' => 'decimal:4',
            'demand_quantity' => 'decimal:4',
            'stock_quantity' => 'decimal:4',
            'unit_price' => 'decimal:4',
            'amount' => 'decimal:2',
        ];
    }

    public function visit(): BelongsTo
    {
        return $this->belongsTo(MktVisit::class, 'visit_id');
    }
}
