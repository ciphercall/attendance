<?php

namespace App\Http\Controllers\Api\Mobile\Marketing;

use App\Http\Controllers\Controller;
use App\Models\Marketing\MktParty;
use App\Models\Marketing\MktVisit;
use App\Models\Marketing\MktVisitProduct;
use App\Services\Marketing\MarketingSectorCodeResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Validator as ValidatorInstance;

class MarketingVisitController extends Controller
{
    private const VISIT_TYPES = [
        'regular',
        'survey',
        'order',
        'collection',
        'technical_support',
        'complaint',
        'dealer_opening',
        'other',
    ];

    public function index(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'employee_id' => 'nullable|integer|min:1',
            'party_id' => 'nullable|integer|min:1',
            'from' => 'nullable|date',
            'to' => 'nullable|date',
            'status' => 'nullable|string|max:30',
            'limit' => 'nullable|integer|min:1|max:500',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'errors' => $validator->errors(),
            ], 422);
        }

        $query = MktVisit::query()
            ->with(['party', 'products', 'attachments'])
            ->orderByDesc('visit_date')
            ->orderByDesc('id');

        if ($request->filled('employee_id')) {
            $query->where('employee_id', (int) $request->input('employee_id'));
        }

        if ($request->filled('party_id')) {
            $query->where('party_id', (int) $request->input('party_id'));
        }

        if ($request->filled('from') && $request->filled('to')) {
            $query->whereBetween('visit_date', [
                $request->input('from'),
                $request->input('to'),
            ]);
        } elseif ($request->filled('from')) {
            $query->whereDate('visit_date', '>=', $request->input('from'));
        } elseif ($request->filled('to')) {
            $query->whereDate('visit_date', '<=', $request->input('to'));
        }

        if ($request->filled('status')) {
            $query->where('status', $request->input('status'));
        }

        $records = $query
            ->limit((int) $request->input('limit', 100))
            ->get()
            ->map(fn (MktVisit $row) => $this->transform($row, true));

        return response()->json([
            'success' => true,
            'message' => 'Visits fetched successfully.',
            'records' => $records,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), $this->storeRules());
        $this->addCheckoutAfterCheckinRule($validator, $request);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'errors' => $validator->errors(),
            ], 422);
        }

        $visit = DB::transaction(function () use ($request) {
            $party = MktParty::query()->find((int) $request->input('party_id'));

            $visit = MktVisit::query()->create([
                'party_id' => (int) $request->input('party_id'),
                'employee_id' => (int) $request->input('employee_id'),
                'market_id' => $request->input('market_id'),
                'zone_id' => $request->input('zone_id') ?? $party?->zone_id,
                'zone_name' => $request->input('zone_name') ?? $party?->zone_name,
                'company_id' => $request->input('company_id'),
                'sector_id' => $request->input('sector_id'),
                // HRM's portable sector code. A visit carries no sector name of
                // its own, so when the app posts only the party's sector the
                // code is taken from the party rather than left null.
                'sector_code' => $request->input('sector_code')
                    ?? $party?->sector_code
                    ?? app(MarketingSectorCodeResolver::class)->resolve(
                        $request->filled('sector_id') ? (int) $request->input('sector_id') : null,
                    ),
                'client_uuid' => $request->input('client_uuid'),
                'visit_date' => $request->input('visit_date'),
                'visit_type' => $request->input('visit_type', 'regular'),
                'check_in_at' => $request->input('check_in_at', now()),
                'check_out_at' => $request->input('check_out_at'),
                'check_in_lat' => $request->input('check_in_lat'),
                'check_in_lng' => $request->input('check_in_lng'),
                'check_out_lat' => $request->input('check_out_lat'),
                'check_out_lng' => $request->input('check_out_lng'),
                'geo_verified' => $request->boolean('geo_verified'),
                'purpose' => $request->input('purpose'),
                'objective' => $request->input('objective', $request->input('purpose')),
                'findings' => $request->input('findings'),
                'feed_findings' => $request->input('feed_findings'),
                'chicks_findings' => $request->input('chicks_findings'),
                'result' => $request->input('result'),
                'outcome' => $request->input('outcome'),
                'next_plan' => $request->input('next_plan'),
                'next_visit_date' => $request->input('next_visit_date'),
                'order_amount' => $request->input('order_amount'),
                'collection_amount' => $request->input('collection_amount'),
                'status' => $request->input('status', 'in_progress'),
                'notes' => $request->input('notes'),
            ]);

            $this->syncProducts($visit, $request->input('products', []));

            return $visit->load(['party', 'products']);
        });

        return response()->json([
            'success' => true,
            'message' => 'Visit created successfully.',
            'data' => $this->transform($visit),
        ], 201);
    }

    public function show(int $id): JsonResponse
    {
        $visit = MktVisit::query()->with(['party', 'products', 'attachments'])->find($id);

        if (! $visit) {
            return response()->json([
                'success' => false,
                'message' => 'Visit not found.',
            ], 404);
        }

        return response()->json([
            'success' => true,
            'message' => 'Visit fetched successfully.',
            'data' => $this->transform($visit, true),
        ]);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $visit = MktVisit::query()->find($id);

        if (! $visit) {
            return response()->json([
                'success' => false,
                'message' => 'Visit not found.',
            ], 404);
        }

        $validator = Validator::make($request->all(), $this->updateRules());
        $this->addCheckoutAfterCheckinRule(
            $validator,
            $request,
            $request->input('check_in_at', $visit->check_in_at?->format('Y-m-d H:i:s')),
            $request->input('check_out_at', $visit->check_out_at?->format('Y-m-d H:i:s')),
        );

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'errors' => $validator->errors(),
            ], 422);
        }

        $visit = DB::transaction(function () use ($request, $visit) {
            if ($request->has('check_out_at') || $request->has('check_out_lat') || $request->has('check_out_lng')) {
                $visit->check_out_at = $request->input('check_out_at', $visit->check_out_at ?? now());
                $visit->check_out_lat = $request->exists('check_out_lat') ? $request->input('check_out_lat') : $visit->check_out_lat;
                $visit->check_out_lng = $request->exists('check_out_lng') ? $request->input('check_out_lng') : $visit->check_out_lng;
                if (! $request->filled('status') && $visit->status !== 'cancelled') {
                    $visit->status = 'completed';
                }
            }

            if (! $request->exists('sector_code') && $request->filled('sector_id')) {
                $resolved = app(MarketingSectorCodeResolver::class)->resolve(
                    (int) $request->input('sector_id'),
                );

                if ($resolved !== null) {
                    $request->merge(['sector_code' => $resolved]);
                }
            }

            foreach ([
                'market_id',
                'zone_id',
                'zone_name',
                'company_id',
                'sector_id',
                'sector_code',
                'client_uuid',
                'visit_date',
                'visit_type',
                'check_in_at',
                'check_in_lat',
                'check_in_lng',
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
            ] as $field) {
                if ($request->exists($field)) {
                    $visit->{$field} = $field === 'geo_verified'
                        ? $request->boolean('geo_verified')
                        : $request->input($field);
                }
            }

            $visit->save();

            if ($request->has('products')) {
                $visit->products()->delete();
                $this->syncProducts($visit, $request->input('products', []));
            }

            return $visit->load(['party', 'products']);
        });

        return response()->json([
            'success' => true,
            'message' => 'Visit updated successfully.',
            'data' => $this->transform($visit),
        ]);
    }

    public function checkIn(Request $request, int $id): JsonResponse
    {
        $visit = MktVisit::query()->find($id);

        if (! $visit) {
            return response()->json([
                'success' => false,
                'message' => 'Visit not found.',
            ], 404);
        }

        $validator = Validator::make($request->all(), [
            'check_in_at' => 'nullable|date',
            'check_in_lat' => 'nullable|numeric|between:-90,90',
            'check_in_lng' => 'nullable|numeric|between:-180,180',
            'geo_verified' => 'nullable|boolean',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'errors' => $validator->errors(),
            ], 422);
        }

        $visit->check_in_at = $request->input('check_in_at', now());
        if ($request->exists('check_in_lat')) {
            $visit->check_in_lat = $request->input('check_in_lat');
        }
        if ($request->exists('check_in_lng')) {
            $visit->check_in_lng = $request->input('check_in_lng');
        }
        if ($request->exists('geo_verified')) {
            $visit->geo_verified = $request->boolean('geo_verified');
        }
        if ($visit->status !== 'cancelled') {
            $visit->status = 'in_progress';
        }
        $visit->save();
        $visit->load(['party', 'products']);

        return response()->json([
            'success' => true,
            'message' => 'Visit checked in successfully.',
            'data' => $this->transform($visit),
        ]);
    }

    public function checkOut(Request $request, int $id): JsonResponse
    {
        $visit = MktVisit::query()->find($id);

        if (! $visit) {
            return response()->json([
                'success' => false,
                'message' => 'Visit not found.',
            ], 404);
        }

        $validator = Validator::make($request->all(), [
            'check_out_at' => 'nullable|date',
            'check_out_lat' => 'nullable|numeric|between:-90,90',
            'check_out_lng' => 'nullable|numeric|between:-180,180',
            'geo_verified' => 'nullable|boolean',
            'findings' => 'nullable|string',
            'feed_findings' => 'nullable|string',
            'chicks_findings' => 'nullable|string',
            'result' => 'nullable|string',
            'outcome' => 'nullable|string|max:120',
            'next_plan' => 'nullable|string',
            'next_visit_date' => 'nullable|date',
            'order_amount' => 'nullable|numeric|min:0',
            'collection_amount' => 'nullable|numeric|min:0',
            'notes' => 'nullable|string',
            'status' => 'nullable|string|in:draft,in_progress,completed,cancelled',
        ]);

        $checkOutAt = $request->input('check_out_at', now()->format('Y-m-d H:i:s'));
        $this->addCheckoutAfterCheckinRule(
            $validator,
            $request,
            $visit->check_in_at?->format('Y-m-d H:i:s'),
            $checkOutAt,
        );

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'errors' => $validator->errors(),
            ], 422);
        }

        $visit->check_out_at = $request->input('check_out_at', now());
        if ($request->exists('check_out_lat')) {
            $visit->check_out_lat = $request->input('check_out_lat');
        }
        if ($request->exists('check_out_lng')) {
            $visit->check_out_lng = $request->input('check_out_lng');
        }
        if ($request->exists('geo_verified')) {
            $visit->geo_verified = $request->boolean('geo_verified');
        }

        foreach (['findings', 'feed_findings', 'chicks_findings', 'result', 'outcome', 'next_plan', 'next_visit_date', 'order_amount', 'collection_amount', 'notes'] as $field) {
            if ($request->exists($field)) {
                $visit->{$field} = $request->input($field);
            }
        }

        if ($request->filled('status')) {
            $visit->status = $request->input('status');
        } elseif ($visit->status !== 'cancelled') {
            $visit->status = 'completed';
        }

        $visit->save();
        $visit->load(['party', 'products']);

        return response()->json([
            'success' => true,
            'message' => 'Visit checked out successfully.',
            'data' => $this->transform($visit),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function storeRules(): array
    {
        return array_merge([
            'employee_id' => 'required|integer|min:1',
            'party_id' => 'required|integer|min:1|exists:mkt_parties,id',
            'visit_date' => 'required|date',
            'market_id' => 'nullable|integer|min:1|exists:mkt_markets,id',
            'zone_id' => 'nullable|integer|min:1',
            'zone_name' => 'nullable|string|max:150',
            'company_id' => 'nullable|integer|min:1',
            'sector_id' => 'nullable|integer|min:1',
            // HRM's sector code, not a local id — so no `exists:`.
            'sector_code' => 'nullable|integer|min:1',
            'client_uuid' => 'nullable|string|max:64',
            'visit_type' => 'nullable|string|in:'.implode(',', self::VISIT_TYPES),
            'check_in_at' => 'nullable|date',
            'check_out_at' => 'nullable|date',
            'check_in_lat' => 'nullable|numeric|between:-90,90',
            'check_in_lng' => 'nullable|numeric|between:-180,180',
            'check_out_lat' => 'nullable|numeric|between:-90,90',
            'check_out_lng' => 'nullable|numeric|between:-180,180',
            'geo_verified' => 'nullable|boolean',
            'purpose' => 'nullable|string|max:120',
            'objective' => 'nullable|string',
            'findings' => 'nullable|string',
            'feed_findings' => 'nullable|string',
            'chicks_findings' => 'nullable|string',
            'result' => 'nullable|string',
            'outcome' => 'nullable|string|max:120',
            'next_plan' => 'nullable|string',
            'next_visit_date' => 'nullable|date',
            'order_amount' => 'nullable|numeric|min:0',
            'collection_amount' => 'nullable|numeric|min:0',
            'status' => 'nullable|string|in:draft,in_progress,completed,cancelled',
            'notes' => 'nullable|string',
            'products' => 'nullable|array',
        ], $this->productRules());
    }

    /**
     * @return array<string, mixed>
     */
    private function updateRules(): array
    {
        return array_merge([
            'market_id' => 'nullable|integer|min:1|exists:mkt_markets,id',
            'zone_id' => 'nullable|integer|min:1',
            'zone_name' => 'nullable|string|max:150',
            'company_id' => 'nullable|integer|min:1',
            'sector_id' => 'nullable|integer|min:1',
            // HRM's sector code, not a local id — so no `exists:`.
            'sector_code' => 'nullable|integer|min:1',
            'client_uuid' => 'nullable|string|max:64',
            'visit_date' => 'nullable|date',
            'visit_type' => 'nullable|string|in:'.implode(',', self::VISIT_TYPES),
            'check_in_at' => 'nullable|date',
            'check_out_at' => 'nullable|date',
            'check_in_lat' => 'nullable|numeric|between:-90,90',
            'check_in_lng' => 'nullable|numeric|between:-180,180',
            'check_out_lat' => 'nullable|numeric|between:-90,90',
            'check_out_lng' => 'nullable|numeric|between:-180,180',
            'geo_verified' => 'nullable|boolean',
            'purpose' => 'nullable|string|max:120',
            'objective' => 'nullable|string',
            'findings' => 'nullable|string',
            'feed_findings' => 'nullable|string',
            'chicks_findings' => 'nullable|string',
            'result' => 'nullable|string',
            'outcome' => 'nullable|string|max:120',
            'next_plan' => 'nullable|string',
            'next_visit_date' => 'nullable|date',
            'order_amount' => 'nullable|numeric|min:0',
            'collection_amount' => 'nullable|numeric|min:0',
            'status' => 'nullable|string|in:draft,in_progress,completed,cancelled',
            'notes' => 'nullable|string',
            'products' => 'nullable|array',
        ], $this->productRules());
    }

    /**
     * @return array<string, mixed>
     */
    private function productRules(): array
    {
        return [
            'products.*.product_id' => 'nullable|integer|min:1',
            'products.*.product_category_id' => 'nullable|integer|min:1',
            'products.*.product_name' => 'required_with:products|string|max:200',
            'products.*.observation_type' => 'nullable|string|max:40',
            'products.*.brand_name' => 'nullable|string|max:120',
            'products.*.competitor_company' => 'nullable|string|max:160',
            'products.*.unit' => 'nullable|string|max:40',
            'products.*.quantity' => 'nullable|numeric|min:0',
            'products.*.demand_quantity' => 'nullable|numeric|min:0',
            'products.*.stock_quantity' => 'nullable|numeric|min:0',
            'products.*.observed_stock' => 'nullable|numeric|min:0',
            'products.*.unit_id' => 'nullable|integer|min:1',
            'products.*.unit_price' => 'nullable|numeric|min:0',
            'products.*.amount' => 'nullable|numeric|min:0',
            'products.*.order_qty' => 'nullable|numeric|min:0',
            'products.*.price' => 'nullable|numeric|min:0',
            'products.*.notes' => 'nullable|string',
        ];
    }

    private function addCheckoutAfterCheckinRule(
        ValidatorInstance $validator,
        Request $request,
        mixed $checkInAt = null,
        mixed $checkOutAt = null,
    ): void {
        $validator->after(function (ValidatorInstance $v) use ($request, $checkInAt, $checkOutAt) {
            $in = $checkInAt ?? $request->input('check_in_at');
            $out = $checkOutAt ?? $request->input('check_out_at');

            if ($in && $out && strtotime((string) $out) < strtotime((string) $in)) {
                $v->errors()->add('check_out_at', 'The check out at must be a date after or equal to check in at.');
            }
        });
    }

    /**
     * @param  array<int, array<string, mixed>>  $products
     */
    private function syncProducts(MktVisit $visit, array $products): void
    {
        foreach ($products as $product) {
            if (empty($product['product_name'])) {
                continue;
            }

            $stockQuantity = $product['stock_quantity'] ?? $product['observed_stock'] ?? null;
            $observedStock = $product['observed_stock'] ?? $product['stock_quantity'] ?? null;
            $unitPrice = $product['unit_price'] ?? $product['price'] ?? null;
            $price = $product['price'] ?? $product['unit_price'] ?? null;

            MktVisitProduct::query()->create([
                'visit_id' => $visit->id,
                'product_category_id' => $product['product_category_id'] ?? null,
                'product_id' => $product['product_id'] ?? null,
                'observation_type' => $product['observation_type'] ?? 'stock',
                'product_name' => $product['product_name'],
                'brand_name' => $product['brand_name'] ?? null,
                'competitor_company' => $product['competitor_company'] ?? null,
                'unit' => $product['unit'] ?? null,
                'quantity' => $product['quantity'] ?? null,
                'demand_quantity' => $product['demand_quantity'] ?? null,
                'stock_quantity' => $stockQuantity,
                'observed_stock' => $observedStock,
                'order_qty' => $product['order_qty'] ?? null,
                'unit_id' => $product['unit_id'] ?? null,
                'unit_price' => $unitPrice,
                'price' => $price,
                'amount' => $product['amount'] ?? null,
                'notes' => $product['notes'] ?? null,
            ]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function transform(MktVisit $row, bool $withAttachments = false): array
    {
        $data = [
            'id' => $row->id,
            'publicId' => $row->public_id,
            'clientUuid' => $row->client_uuid,
            'visitNo' => $row->visit_no,
            'partyId' => $row->party_id,
            'partyName' => $row->party?->name,
            'employeeId' => $row->employee_id,
            'marketId' => $row->market_id,
            'zoneId' => $row->zone_id,
            'zoneName' => $row->zone_name,
            'companyId' => $row->company_id,
            'sectorId' => $row->sector_id,
            'sectorCode' => $row->sector_code !== null ? (int) $row->sector_code : null,
            'visitDate' => $row->visit_date?->format('Y-m-d'),
            'visitType' => $row->visit_type,
            'checkInAt' => $row->check_in_at?->format('Y-m-d H:i:s'),
            'checkOutAt' => $row->check_out_at?->format('Y-m-d H:i:s'),
            'checkInLat' => $row->check_in_lat !== null ? (float) $row->check_in_lat : null,
            'checkInLng' => $row->check_in_lng !== null ? (float) $row->check_in_lng : null,
            'checkOutLat' => $row->check_out_lat !== null ? (float) $row->check_out_lat : null,
            'checkOutLng' => $row->check_out_lng !== null ? (float) $row->check_out_lng : null,
            'geoVerified' => (bool) $row->geo_verified,
            'purpose' => $row->purpose,
            'objective' => $row->objective,
            'findings' => $row->findings,
            'feedFindings' => $row->feed_findings,
            'chicksFindings' => $row->chicks_findings,
            'result' => $row->result,
            'outcome' => $row->outcome,
            'nextPlan' => $row->next_plan,
            'nextVisitDate' => $row->next_visit_date?->format('Y-m-d'),
            'orderAmount' => $row->order_amount !== null ? (float) $row->order_amount : null,
            'collectionAmount' => $row->collection_amount !== null ? (float) $row->collection_amount : null,
            'status' => $row->status,
            'notes' => $row->notes,
            'products' => $row->relationLoaded('products')
                ? $row->products->map(fn (MktVisitProduct $p) => [
                    'id' => $p->id,
                    'productCategoryId' => $p->product_category_id,
                    'productId' => $p->product_id,
                    'observationType' => $p->observation_type,
                    'productName' => $p->product_name,
                    'brandName' => $p->brand_name,
                    'competitorCompany' => $p->competitor_company,
                    'unit' => $p->unit,
                    'quantity' => $p->quantity !== null ? (float) $p->quantity : null,
                    'demandQuantity' => $p->demand_quantity !== null ? (float) $p->demand_quantity : null,
                    'stockQuantity' => $p->stock_quantity !== null ? (float) $p->stock_quantity : null,
                    'observedStock' => $p->observed_stock !== null ? (float) $p->observed_stock : null,
                    'orderQty' => $p->order_qty !== null ? (float) $p->order_qty : null,
                    'unitId' => $p->unit_id,
                    'unitPrice' => $p->unit_price !== null ? (float) $p->unit_price : null,
                    'price' => $p->price !== null ? (float) $p->price : null,
                    'amount' => $p->amount !== null ? (float) $p->amount : null,
                    'notes' => $p->notes,
                ])->values()->all()
                : [],
            'createdAt' => $row->created_at?->format('Y-m-d H:i:s'),
            'updatedAt' => $row->updated_at?->format('Y-m-d H:i:s'),
        ];

        if ($withAttachments && $row->relationLoaded('attachments')) {
            $data['attachments'] = $row->attachments->map(fn ($a) => [
                'id' => $a->id,
                'fileType' => $a->file_type,
                'url' => $a->url,
                'path' => $a->path,
                'mimeType' => $a->mime_type,
                'caption' => $a->caption,
            ])->values()->all();
        }

        return $data;
    }
}
