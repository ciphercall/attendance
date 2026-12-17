<?php

namespace App\Http\Controllers\Api\Mobile\Marketing;

use App\Http\Controllers\Controller;
use App\Models\Marketing\MktParty;
use App\Models\Marketing\MktPartyProduct;
use App\Services\Marketing\MarketingSectorCodeResolver;
use App\Support\Marketing\PhoneNormaliser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class MarketingPartyController extends Controller
{
    /**
     * Set by store()/update() so phoneRules() can see the submitted party type
     * and, on update, ignore the row being edited. Null until a request arrives.
     */
    private ?Request $currentRequest = null;

    private ?int $editingId = null;

    /**
     * The stored party_type of the row being edited, so a partial update that
     * omits `party_type` still validates `phone` against the right pool.
     */
    private ?string $editingType = null;

    public function index(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'employee_id' => 'nullable|integer|min:1',
            'party_type' => 'nullable|string|in:dealer,farm,farmer,outlet,prospect',
            'status' => 'nullable|string|max:30',
            'q' => 'nullable|string|max:200',
            'market_id' => 'nullable|integer|min:1|exists:mkt_markets,id',
            'zone_id' => 'nullable|integer|min:1',
            'limit' => 'nullable|integer|min:1|max:500',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'errors' => $validator->errors(),
            ], 422);
        }

        $query = MktParty::query()
            ->with(['market', 'products', 'parentParty', 'attachments'])
            ->orderByDesc('id');

        if ($request->filled('employee_id')) {
            $employeeId = (int) $request->input('employee_id');
            $query->where(function ($builder) use ($employeeId) {
                $builder->where('created_by_employee_id', $employeeId)
                    ->orWhere('owner_employee_id', $employeeId);
            });
        }

        if ($request->filled('party_type')) {
            $query->where('party_type', $request->input('party_type'));
        }

        if ($request->filled('status')) {
            $query->where('status', $request->input('status'));
        }

        if ($request->filled('market_id')) {
            $query->where('market_id', (int) $request->input('market_id'));
        }

        if ($request->filled('zone_id')) {
            $query->where('zone_id', (int) $request->input('zone_id'));
        }

        if ($request->filled('q')) {
            $q = '%'.$request->input('q').'%';
            $query->where(function ($builder) use ($q) {
                $builder->where('name', 'like', $q)
                    ->orWhere('trade_name', 'like', $q)
                    ->orWhere('code', 'like', $q)
                    ->orWhere('phone', 'like', $q)
                    ->orWhere('contact_person', 'like', $q)
                    ->orWhere('owner_name', 'like', $q);
            });
        }

        $records = $query
            ->limit((int) $request->input('limit', 100))
            ->get()
            ->map(fn (MktParty $row) => $this->transform($row, true));

        return response()->json([
            'success' => true,
            'message' => 'Parties fetched successfully.',
            'records' => $records,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->currentRequest = $request;
        $this->normalisePhoneInput($request);

        $validator = Validator::make($request->all(), $this->rules());

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'errors' => $validator->errors(),
            ], 422);
        }

        $party = DB::transaction(function () use ($request) {
            $employeeId = (int) $request->input('employee_id');

            $party = MktParty::query()->create([
                'party_type' => $request->input('party_type'),
                'name' => $request->input('name'),
                'trade_name' => $request->input('trade_name'),
                'code' => $request->input('code'),
                'contact_person' => $request->input('contact_person'),
                'owner_name' => $request->input('owner_name', $request->input('contact_person')),
                'phone' => $request->input('phone'),
                'alt_phone' => $request->input('alt_phone'),
                'email' => $request->input('email'),
                'nid_no' => $request->input('nid_no'),
                'trade_license_no' => $request->input('trade_license_no'),
                'gelender' => $request->input('gelender'),
                'address' => $request->input('address'),
                'business_years' => $request->input('business_years'),
                'farm_type' => $request->input('farm_type'),
                'visit_type' => $request->input('visit_type'),
                'capacity' => $request->input('capacity'),
                'capacity_limit' => $request->input('capacity_limit'),
                'capacity_unit_id' => $request->input('capacity_unit_id'),
                'credit_limit' => $request->input('credit_limit'),
                'payment_mode' => $request->input('payment_mode'),
                'customer_type' => $request->input('customer_type'),
                'business_type' => $request->input('business_type'),
                'market_id' => $request->input('market_id'),
                'zone_id' => $request->input('zone_id'),
                'zone_name' => $request->input('zone_name'),
                'parent_party_id' => $request->input('parent_party_id'),
                'existing_dealer_id' => $request->input('existing_dealer_id'),
                'company_id' => $request->input('company_id'),
                'company_name' => $request->input('company_name'),
                'sector_id' => $request->input('sector_id'),
                'sector_name' => $request->input('sector_name'),
                // HRM's portable code for the same sector. Optional: an older
                // client posts only the Sales id/name, and the backfill command
                // fills it in.
                'sector_code' => $request->input('sector_code')
                    ?? app(MarketingSectorCodeResolver::class)->resolve(
                        $request->filled('sector_id') ? (int) $request->input('sector_id') : null,
                        $request->input('sector_name'),
                    ),
                'owner_employee_id' => $request->input('owner_employee_id', $employeeId),
                'created_by_employee_id' => $employeeId,
                'lat' => $request->input('lat'),
                'lng' => $request->input('lng'),
                'status' => $request->input('status', 'active'),
                'lead_status' => $request->input('lead_status'),
                'notes' => $request->input('notes'),
                'extra_data' => $request->input('extra_data'),
            ]);

            $this->syncProducts($party, $request->input('products', []));

            return $party->load(['market', 'products', 'parentParty']);
        });

        return response()->json([
            'success' => true,
            'message' => 'Party created successfully.',
            'data' => $this->transform($party),
        ], 201);
    }

    public function show(int $id): JsonResponse
    {
        $party = MktParty::query()->with(['market', 'products', 'attachments', 'parentParty'])->find($id);

        if (! $party) {
            return response()->json([
                'success' => false,
                'message' => 'Party not found.',
            ], 404);
        }

        return response()->json([
            'success' => true,
            'message' => 'Party fetched successfully.',
            'data' => $this->transform($party, true),
        ]);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $party = MktParty::query()->find($id);

        if (! $party) {
            return response()->json([
                'success' => false,
                'message' => 'Party not found.',
            ], 404);
        }

        // Set before rules() so phoneRules() can see the submitted party type and
        // ignore this row when checking uniqueness.
        $this->currentRequest = $request;
        $this->editingId = $party->id;
        $this->editingType = $party->party_type;
        $this->normalisePhoneInput($request);

        $validator = Validator::make($request->all(), $this->rules(false));

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'errors' => $validator->errors(),
            ], 422);
        }

        $party = DB::transaction(function () use ($request, $party) {
            $fields = [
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
                'gelender',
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
                'market_id',
                'parent_party_id',
                'existing_dealer_id',
                'owner_employee_id',
                'lat',
                'lng',
                'status',
                'lead_status',
                'notes',
                'extra_data',
            ];

            foreach ($fields as $field) {
                if ($request->exists($field)) {
                    $party->{$field} = $request->input($field);
                }
            }

            $this->applyOrgFields($request, $party);

            $party->save();

            if ($request->has('products')) {
                $party->products()->delete();
                $this->syncProducts($party, $request->input('products', []));
            }

            return $party->load(['market', 'products', 'parentParty']);
        });

        return response()->json([
            'success' => true,
            'message' => 'Party updated successfully.',
            'data' => $this->transform($party),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function rules(bool $creating = true): array
    {
        return [
            'employee_id' => ($creating ? 'required' : 'nullable').'|integer|min:1',
            'party_type' => ($creating ? 'required' : 'nullable').'|string|in:dealer,farm,farmer,outlet,prospect',
            'name' => ($creating ? 'required' : 'nullable').'|string|max:255',
            'trade_name' => 'nullable|string|max:255',
            'code' => 'nullable|string|max:80',
            'contact_person' => 'nullable|string|max:150',
            'owner_name' => 'nullable|string|max:150',
            'phone' => $this->phoneRules(),
            'alt_phone' => 'nullable|string|max:40',
            'email' => 'nullable|email|max:150',
            'nid_no' => 'nullable|string|max:40',
            'trade_license_no' => 'nullable|string|max:80',
            'gelender' => 'nullable|string|max:150',
            'address' => 'nullable|string',
            'business_years' => 'nullable|numeric|min:0',
            'farm_type' => 'nullable|string|max:80',
            // Enforced as a set rather than a DB enum: a fourth visit kind is a
            // code change, not an ALTER TYPE on a live table. Same reason
            // `party_type` is a plain string.
            'visit_type' => 'nullable|string|max:30|in:regular_farm,model_farm,other_farm',
            'capacity' => 'nullable|numeric|min:0',
            'capacity_limit' => 'nullable|numeric|min:0',
            'capacity_unit_id' => 'nullable|integer|min:1',
            'credit_limit' => 'nullable|numeric|min:0',
            'payment_mode' => 'nullable|string|max:60',
            'customer_type' => 'nullable|string|max:30|in:dealer,direct_farm,others,all',
            'business_type' => 'nullable|string|max:40|in:chicks,feed,fish,poultry_feed,all,others',
            'market_id' => 'nullable|integer|min:1|exists:mkt_markets,id',
            // Deliberately NOT `exists:`-checked. The app posts ids from the
            // Sales master (companies and sectors) and from `get-zone` (zones),
            // each assigned independently of this database, so a hard FK here
            // would 422 every save. The stored name is what the reports read;
            // the id stays an opaque reference back to where it was picked.
            'zone_id' => 'nullable|integer|min:1',
            'zone_name' => 'nullable|string|max:150',
            'parent_party_id' => 'nullable|integer|min:1|exists:mkt_parties,id',
            'existing_dealer_id' => 'nullable|integer|min:1',
            'company_id' => 'nullable|integer|min:1',
            'company_name' => 'nullable|string|max:150',
            'sector_id' => 'nullable|integer|min:1',
            'sector_name' => 'nullable|string|max:190',
            // HRM's sector code, not a local id — so no `exists:`. A code with no
            // matching sector upstream is still the code the officer was shown.
            'sector_code' => 'nullable|integer|min:1',
            'owner_employee_id' => 'nullable|integer|min:1',
            'lat' => 'nullable|numeric|between:-90,90',
            'lng' => 'nullable|numeric|between:-180,180',
            'status' => 'nullable|string|max:30',
            'lead_status' => 'nullable|string|max:40',
            'notes' => 'nullable|string',
            'extra_data' => 'nullable|array',
            'products' => 'nullable|array',
            'products.*.product_id' => 'nullable|integer|min:1',
            'products.*.product_category_id' => 'nullable|integer|min:1',
            'products.*.company_id' => 'nullable|integer|min:1',
            'products.*.product_name' => 'required_with:products|string|max:200',
            'products.*.relation_type' => 'nullable|string|max:40',
            'products.*.category_name' => 'nullable|string|max:120',
            'products.*.brand' => 'nullable|string|max:120',
            'products.*.brand_name' => 'nullable|string|max:120',
            'products.*.unit' => 'nullable|string|max:40',
            'products.*.demand_qty' => 'nullable|numeric|min:0',
            'products.*.stock_qty' => 'nullable|numeric|min:0',
            'products.*.competitor_price' => 'nullable|numeric|min:0',
            'products.*.competitor_brand' => 'nullable|string|max:120',
            'products.*.competitor_company' => 'nullable|string|max:160',
            'products.*.monthly_quantity' => 'nullable|numeric|min:0',
            'products.*.current_stock' => 'nullable|numeric|min:0',
            'products.*.unit_id' => 'nullable|integer|min:1',
            'products.*.unit_price' => 'nullable|numeric|min:0',
            'products.*.is_our_product' => 'nullable|boolean',
            'products.*.notes' => 'nullable|string',
        ];
    }

    /**
     * A party's phone number identifies it, so one number belongs to one
     * record — within its own kind.
     *
     * Required for every party the mobile forms create (`dealer` = new,
     * `outlet` = existing, `farm`/`farmer` = farm). A farm previously inherited
     * an exemption on the grounds that it shares this table with dealers but is
     * not looked up by number; the field officer who records a farm now has to
     * be able to find it again, so the exemption is gone.
     *
     * Uniqueness is scoped to a **pool** rather than the whole table, because a
     * farm and a dealer may legitimately share a number (one person can run a
     * farm and trade as a dealer) while two farms may not. `prospect` is in
     * neither pool — the mobile forms never create one.
     *
     * Uniqueness ignores soft-deleted rows: the model uses SoftDeletes, and a
     * deleted party must not hold their number hostage forever. That matches
     * the pool-scoped partial indexes added by
     * `2026_10_01_110000_scope_mkt_phone_uniqueness_by_party_type`.
     *
     * The `unique` rule compares the **submitted** value against the stored
     * column, and the stored column is normalised by
     * {@see PhoneNormaliser}. `store()` / `update()` therefore rewrite the input
     * to its canonical form *before* validating, or `+8801712345678` would be
     * checked against a stored `01712345678`, pass, and then trip the DB index
     * as a 500 instead of a 422.
     *
     * @return array<int, mixed>
     */
    private function phoneRules(): array
    {
        // Pool membership follows the type the row *will* have. On an update
        // that omits `party_type` the stored value decides — otherwise a PUT
        // carrying only `phone` would be checked against the farm pool while
        // the row stays a dealer, and could be rejected for a clash that the
        // real index would never raise.
        $type = $this->currentRequest?->input('party_type')
            ?? $this->editingType;

        $rule = Rule::unique('mkt_parties', 'phone')
            ->whereNull('deleted_at')
            // Mirrors the index predicate exactly, so the 422 fires for the
            // same rows the index would have rejected — rather than warning
            // about a farm sharing a number with a dealer, which is allowed.
            ->where(function ($query) use ($type) {
                $query->whereIn('party_type', self::phonePoolFor($type));
            });

        if ($this->editingId !== null) {
            $rule->ignore($this->editingId);
        }

        return [
            'nullable',
            'string',
            'max:40',
            Rule::requiredIf(fn () => in_array($type, self::PHONE_REQUIRED_TYPES, true)),
            $rule,
        ];
    }

    /**
     * Party types a phone is required for.
     *
     * @var array<int, string>
     */
    private const PHONE_REQUIRED_TYPES = ['dealer', 'outlet', 'farm', 'farmer'];

    /**
     * The party types that share a phone-uniqueness pool with the given type.
     *
     * An unknown or absent type falls back to the farm pool so a malformed
     * request cannot slip past the check by omitting `party_type`.
     *
     * @return array<int, string>
     */
    private static function phonePoolFor(?string $partyType): array
    {
        if (in_array($partyType, ['dealer', 'outlet'], true)) {
            return ['dealer', 'outlet'];
        }

        return ['farm', 'farmer'];
    }

    /**
     * Replace the submitted phone with its canonical form.
     *
     * Must run before validation so the `unique` rule sees exactly what will be
     * written. Only touches `phone`, never `alt_phone` — that column is free
     * text with no uniqueness constraint.
     */
    private function normalisePhoneInput(Request $request): void
    {
        if (! $request->has('phone')) {
            return;
        }

        $normalised = PhoneNormaliser::digits((string) $request->input('phone'));

        if ($normalised === null) {
            $request->request->remove('phone');

            return;
        }

        $request->merge(['phone' => $normalised]);
    }

    /**
     * Write the zone / company / sector onto the party exactly as sent.
     *
     * The ids come from the officer's own pickers, so there is nothing to
     * translate: the company and sector the app shows are the ones it posts.
     * Only keys the request actually carries are written, so a PUT that omits
     * `zone_id` does not blank a zone the party already had.
     */
    private function applyOrgFields(Request $request, MktParty $party): void
    {
        if (! $request->exists('sector_code')
            && ($request->exists('sector_id') || $request->exists('sector_name'))) {
            $resolved = app(MarketingSectorCodeResolver::class)->resolve(
                $request->filled('sector_id') ? (int) $request->input('sector_id') : null,
                $request->input('sector_name'),
            );

            if ($resolved !== null) {
                $request->merge(['sector_code' => $resolved]);
            }
        }

        foreach (['zone_id', 'zone_name', 'company_id', 'company_name', 'sector_id', 'sector_name', 'sector_code'] as $key) {
            if ($request->exists($key)) {
                $party->{$key} = $request->input($key);
            }
        }
    }

    /**
     * @param  array<int, array<string, mixed>>  $products
     */
    private function syncProducts(MktParty $party, array $products): void
    {
        foreach ($products as $product) {
            if (empty($product['product_name'])) {
                continue;
            }

            $brandName = $product['brand_name'] ?? $product['brand'] ?? null;
            $brand = $product['brand'] ?? $product['brand_name'] ?? null;
            $stockQty = $product['stock_qty'] ?? $product['current_stock'] ?? null;
            $currentStock = $product['current_stock'] ?? $product['stock_qty'] ?? null;
            $monthlyQuantity = $product['monthly_quantity'] ?? $product['demand_qty'] ?? null;
            $demandQty = $product['demand_qty'] ?? $product['monthly_quantity'] ?? null;

            MktPartyProduct::query()->create([
                'party_id' => $party->id,
                'company_id' => $product['company_id'] ?? null,
                'product_category_id' => $product['product_category_id'] ?? null,
                'product_id' => $product['product_id'] ?? null,
                'relation_type' => $product['relation_type'] ?? 'stock',
                'product_name' => $product['product_name'],
                'category_name' => $product['category_name'] ?? null,
                'brand' => $brand,
                'brand_name' => $brandName,
                'unit' => $product['unit'] ?? null,
                'demand_qty' => $demandQty,
                'stock_qty' => $stockQty,
                'competitor_price' => $product['competitor_price'] ?? null,
                'competitor_brand' => $product['competitor_brand'] ?? null,
                'competitor_company' => $product['competitor_company'] ?? null,
                'monthly_quantity' => $monthlyQuantity,
                'current_stock' => $currentStock,
                'unit_id' => $product['unit_id'] ?? null,
                'unit_price' => $product['unit_price'] ?? null,
                'is_our_product' => array_key_exists('is_our_product', $product)
                    ? (bool) $product['is_our_product']
                    : null,
                'notes' => $product['notes'] ?? null,
            ]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function transform(MktParty $row, bool $withAttachments = false): array
    {
        $data = [
            'id' => $row->id,
            'publicId' => $row->public_id,
            'partyType' => $row->party_type,
            'name' => $row->name,
            'tradeName' => $row->trade_name,
            'code' => $row->code,
            'contactPerson' => $row->contact_person,
            'ownerName' => $row->owner_name,
            'phone' => $row->phone,
            'altPhone' => $row->alt_phone,
            'email' => $row->email,
            'nidNo' => $row->nid_no,
            'tradeLicenseNo' => $row->trade_license_no,
            'gelender' => $row->gelender,
            'address' => $row->address,
            'businessYears' => $row->business_years !== null ? (float) $row->business_years : null,
            'farmType' => $row->farm_type,
            'visitType' => $row->visit_type,
            'capacity' => $row->capacity !== null ? (float) $row->capacity : null,
            'capacityLimit' => $row->capacity_limit !== null ? (float) $row->capacity_limit : null,
            'capacityUnitId' => $row->capacity_unit_id,
            'creditLimit' => $row->credit_limit !== null ? (float) $row->credit_limit : null,
            'paymentMode' => $row->payment_mode,
            'customerType' => $row->customer_type,
            'businessType' => $row->business_type,
            'marketId' => $row->market_id,
            'marketName' => $row->market?->name,
            'zoneId' => $row->zone_id,
            'zoneName' => $row->zone_name,
            'parentPartyId' => $row->parent_party_id,
            'parentPartyName' => $row->parentParty?->name,
            'parentPartyPhone' => $row->parentParty?->phone,
            'parentPartyAddress' => $row->parentParty?->address,
            'existingDealerId' => $row->existing_dealer_id,
            'companyId' => $row->company_id,
            'companyName' => $row->company_name,
            'sectorId' => $row->sector_id,
            'sectorName' => $row->sector_name,
            'sectorCode' => $row->sector_code !== null ? (int) $row->sector_code : null,
            'ownerEmployeeId' => $row->owner_employee_id,
            'createdByEmployeeId' => $row->created_by_employee_id,
            'lat' => $row->lat !== null ? (float) $row->lat : null,
            'lng' => $row->lng !== null ? (float) $row->lng : null,
            'status' => $row->status,
            'leadStatus' => $row->lead_status,
            'notes' => $row->notes,
            'extraData' => $row->extra_data,
            'products' => $row->relationLoaded('products')
                ? $row->products->map(fn (MktPartyProduct $p) => [
                    'id' => $p->id,
                    'companyId' => $p->company_id,
                    'productCategoryId' => $p->product_category_id,
                    'productId' => $p->product_id,
                    'relationType' => $p->relation_type,
                    'productName' => $p->product_name,
                    'categoryName' => $p->category_name,
                    'brand' => $p->brand,
                    'brandName' => $p->brand_name,
                    'unit' => $p->unit,
                    'demandQty' => $p->demand_qty !== null ? (float) $p->demand_qty : null,
                    'stockQty' => $p->stock_qty !== null ? (float) $p->stock_qty : null,
                    'competitorPrice' => $p->competitor_price !== null ? (float) $p->competitor_price : null,
                    'competitorBrand' => $p->competitor_brand,
                    'competitorCompany' => $p->competitor_company,
                    'monthlyQuantity' => $p->monthly_quantity !== null ? (float) $p->monthly_quantity : null,
                    'currentStock' => $p->current_stock !== null ? (float) $p->current_stock : null,
                    'unitId' => $p->unit_id,
                    'unitPrice' => $p->unit_price !== null ? (float) $p->unit_price : null,
                    'isOurProduct' => $p->is_our_product,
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
