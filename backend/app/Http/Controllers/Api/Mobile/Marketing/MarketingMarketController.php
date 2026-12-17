<?php

namespace App\Http\Controllers\Api\Mobile\Marketing;

use App\Http\Controllers\Controller;
use App\Models\Marketing\MktMarket;
use App\Services\Marketing\MarketingSectorCodeResolver;
use App\Support\Marketing\PhoneNormaliser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class MarketingMarketController extends Controller
{
    /**
     * Set by update() so the phone uniqueness rule can ignore the market being
     * edited. Null on create.
     */
    private ?int $editingId = null;

    public function index(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'q' => 'nullable|string|max:200',
            'status' => 'nullable|string|max:30',
            'zone_id' => 'nullable|integer|min:1',
            'employee_id' => 'nullable|integer|min:1',
            'limit' => 'nullable|integer|min:1|max:500',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'errors' => $validator->errors(),
            ], 422);
        }

        $query = MktMarket::query()
            ->with('attachments')
            ->orderBy('name');

        if ($request->filled('status')) {
            $query->where('status', $request->input('status'));
        }

        if ($request->filled('zone_id')) {
            $query->where('zone_id', (int) $request->input('zone_id'));
        }

        // Mirrors the parties index: a market is "the officer's" when they
        // created it or last touched it.
        if ($request->filled('employee_id')) {
            $employeeId = (int) $request->input('employee_id');
            $query->where(function ($builder) use ($employeeId) {
                $builder->where('created_by_employee_id', $employeeId)
                    ->orWhere('updated_by_employee_id', $employeeId);
            });
        }

        if ($request->filled('q')) {
            $q = '%'.$request->input('q').'%';
            $query->where(function ($builder) use ($q) {
                $builder->where('name', 'like', $q)
                    ->orWhere('code', 'like', $q)
                    ->orWhere('phone', 'like', $q)
                    ->orWhere('district', 'like', $q)
                    ->orWhere('upazila', 'like', $q)
                    ->orWhere('division_name', 'like', $q)
                    ->orWhere('union_name', 'like', $q)
                    ->orWhere('village_name', 'like', $q)
                    ->orWhere('address', 'like', $q);
            });
        }

        $records = $query
            ->limit((int) $request->input('limit', 100))
            ->get()
            ->map(fn (MktMarket $row) => $this->transform($row, true));

        return response()->json([
            'success' => true,
            'message' => 'Markets fetched successfully.',
            'records' => $records,
        ]);
    }

    public function show(int $id): JsonResponse
    {
        $market = MktMarket::query()->with('attachments')->find($id);

        if (! $market) {
            return response()->json([
                'success' => false,
                'message' => 'Market not found.',
            ], 404);
        }

        return response()->json([
            'success' => true,
            'message' => 'Market fetched successfully.',
            'data' => $this->transform($market, true),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->normalisePhoneInput($request);

        $validator = Validator::make($request->all(), $this->rules());

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'errors' => $validator->errors(),
            ], 422);
        }

        $employeeId = $request->input('employee_id');

        $market = DB::transaction(fn () => MktMarket::query()->create([
            'name' => $request->input('name'),
            'code' => $request->input('code'),
            'phone' => $request->input('phone'),
            'company_id' => $request->input('company_id'),
            'company_name' => $request->input('company_name'),
            'sector_id' => $request->input('sector_id'),
            'sector_name' => $request->input('sector_name'),
            // HRM's portable code for the same sector. Optional: an older client
            // posts only the Sales id/name, and the backfill command fills it in.
            'sector_code' => $request->input('sector_code')
                ?? app(MarketingSectorCodeResolver::class)->resolve(
                    $request->filled('sector_id') ? (int) $request->input('sector_id') : null,
                    $request->input('sector_name'),
                ),
            'zone_id' => $request->input('zone_id'),
            'zone_name' => $request->input('zone_name'),
            'division_name' => $request->input('division_name'),
            'district' => $request->input('district'),
            'upazila' => $request->input('upazila'),
            'union_name' => $request->input('union_name'),
            'village_name' => $request->input('village_name'),
            'address' => $request->input('address'),
            'lat' => $request->input('lat'),
            'lng' => $request->input('lng'),
            'status' => $request->input('status', 'active'),
            'notes' => $request->input('notes'),
            'feed_share_percent' => $request->input('feed_share_percent'),
            'chicks_share_percent' => $request->input('chicks_share_percent'),
            'product_types' => $request->input('product_types'),
            'feed_dealer_count' => $request->input('feed_dealer_count'),
            'chicks_dealer_count' => $request->input('chicks_dealer_count'),
            'broiler_farm_count' => $request->input('broiler_farm_count'),
            'layer_farm_count' => $request->input('layer_farm_count'),
            'color_farm_count' => $request->input('color_farm_count'),
            'cock_farm_count' => $request->input('cock_farm_count'),
            'competitor_companies' => $request->input('competitor_companies'),
            'created_by_employee_id' => $employeeId,
            'updated_by_employee_id' => $request->input('updated_by_employee_id')
                ?? $employeeId,
        ]));

        return response()->json([
            'success' => true,
            'message' => 'Market created successfully.',
            'data' => $this->transform($market),
        ], 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $market = MktMarket::query()->find($id);

        if (! $market) {
            return response()->json([
                'success' => false,
                'message' => 'Market not found.',
            ], 404);
        }

        // Set before updateRules() so the phone uniqueness rule ignores this market.
        $this->editingId = $market->id;
        $this->normalisePhoneInput($request);

        $validator = Validator::make($request->all(), $this->updateRules());

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'errors' => $validator->errors(),
            ], 422);
        }

        DB::transaction(function () use ($request, $market) {
            foreach ([
                'name',
                'code',
                'phone',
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
            ] as $field) {
                if ($request->exists($field)) {
                    $market->{$field} = $request->input($field);
                }
            }

            $this->applyOrgFields($request, $market);

            if ($request->exists('employee_id')) {
                $market->updated_by_employee_id = $request->input('employee_id');
            }
            if ($request->exists('updated_by_employee_id')) {
                $market->updated_by_employee_id = $request->input('updated_by_employee_id');
            }

            $market->save();
        });

        return response()->json([
            'success' => true,
            'message' => 'Market updated successfully.',
            'data' => $this->transform($market),
        ]);
    }

    /**
     * Write the zone / company / sector onto the market exactly as sent.
     *
     * The ids come from the officer's own pickers, so there is nothing to
     * translate. Only keys the request actually carries are written, so a PUT
     * that omits them cannot blank the zone a market already holds.
     */
    private function applyOrgFields(Request $request, MktMarket $market): void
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
                $market->{$key} = $request->input($key);
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function rules(): array
    {
        return [
            'name' => 'required|string|max:200',
            'code' => 'nullable|string|max:50',
            // Deliberately NOT `exists:`-checked. The app posts ids from the
            // Sales master (companies and sectors) and from `get-zone` (zones),
            // each assigned independently of this database, so a hard FK here
            // would 422 every save. The stored name is what the reports read;
            // the id stays an opaque reference back to where it was picked.
            'company_id' => 'nullable|integer|min:1',
            'company_name' => 'nullable|string|max:150',
            'sector_id' => 'nullable|integer|min:1',
            'sector_name' => 'nullable|string|max:190',
            // HRM's sector code, not a local id — so no `exists:`. A code with no
            // matching sector upstream is still the code the officer was shown.
            'sector_code' => 'nullable|integer|min:1',
            // A market must sit inside a zone, otherwise every zone-scoped list
            // and report drops it. Enforced by the mobile form blocking submit
            // when the employee's zone cannot be resolved — the same rule
            // parties already follow. Deliberately NOT `required_without` here:
            // a client in the field whose scope fails to resolve omits the zone,
            // and a 422 on that path would be worse than an untagged market an
            // admin can see and fix.
            'zone_id' => 'nullable|integer|min:1',
            'zone_name' => 'nullable|string|max:150',
            'division_name' => 'nullable|string|max:120',
            'district' => 'nullable|string|max:120',
            'upazila' => 'nullable|string|max:120',
            'union_name' => 'nullable|string|max:120',
            'village_name' => 'nullable|string|max:120',
            'address' => 'nullable|string',
            'lat' => 'nullable|numeric|between:-90,90',
            'lng' => 'nullable|numeric|between:-180,180',
            'phone' => $this->phoneRules(),
            'status' => 'nullable|string|max:30',
            'notes' => 'nullable|string',
            // Required on create, like parties — a market must be attributable to
            // the officer who filed it. updateRules() prefixes `sometimes`, so a
            // partial edit does not have to repeat it.
            'employee_id' => 'required|integer|min:1',
            'updated_by_employee_id' => 'nullable|integer|min:1',
            'feed_share_percent' => 'nullable|numeric|min:0|max:100',
            'chicks_share_percent' => 'nullable|numeric|min:0|max:100',
            'product_types' => 'nullable|array',
            'product_types.*' => 'string|max:80',
            'feed_dealer_count' => 'nullable|integer|min:0',
            'chicks_dealer_count' => 'nullable|integer|min:0',
            'broiler_farm_count' => 'nullable|integer|min:0',
            'layer_farm_count' => 'nullable|integer|min:0',
            'color_farm_count' => 'nullable|integer|min:0',
            'cock_farm_count' => 'nullable|integer|min:0',
            'competitor_companies' => 'nullable|array',
            'competitor_companies.*.name' => 'required|string|max:160',
            'competitor_companies.*.share_percent' => 'nullable|numeric|min:0|max:100',
            'competitor_companies.*.note' => 'nullable|string|max:500',
        ];
    }

    /**
     * Same field rules as store(), but every top-level key is optional.
     * Nested wildcard rules keep their original rules so rows inside
     * competitor_companies must still carry a name when the array is sent.
     *
     * @return array<string, mixed>
     */
    private function updateRules(): array
    {
        $rules = [];

        foreach ($this->rules() as $key => $rule) {
            if (str_contains($key, '*')) {
                $rules[$key] = $rule;

                continue;
            }

            // A field may be declared as an array of rules (phone holds a Rule
            // object for uniqueness). Only a plain string can take the
            // `sometimes|` prefix by concatenation; an array gets it as its own
            // leading entry. Piped strings must stay as single strings — Laravel
            // does not re-split them once they are array elements.
            $rules[$key] = is_string($rule)
                ? 'sometimes|'.$rule
                : array_merge(['sometimes'], (array) $rule);
        }

        return $rules;
    }

    /**
     * A market is reachable by phone from the field, and one number belongs to
     * one market.
     *
     * Required on create. updateRules() prefixes this with `sometimes`, so on a
     * partial edit the rule only applies if phone is actually sent — the market
     * is not forced to repeat it when only the share percentages changed.
     *
     * Uniqueness matches the partial unique index on `mkt_markets.phone`.
     * `mkt_markets` has no soft deletes, so no `deleted_at` clause is needed.
     *
     * @return array<int, mixed>
     */
    private function phoneRules(): array
    {
        $rule = Rule::unique('mkt_markets', 'phone');

        if ($this->editingId !== null) {
            $rule->ignore($this->editingId);
        }

        return ['required', 'string', 'max:40', $rule];
    }

    /**
     * Replace the submitted phone with its canonical form.
     *
     * Must run before validation: the `unique` rule compares the submitted
     * value against the stored column, and the stored column is normalised by
     * {@see PhoneNormaliser}. Otherwise `+8801712345678` is checked against a
     * stored `01712345678`, passes, and then trips the DB index as a 500 rather
     * than a 422.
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
     * @return array<string, mixed>
     */
    private function transform(MktMarket $row, bool $withAttachments = false): array
    {
        $data = [
            'id' => $row->id,
            'name' => $row->name,
            'code' => $row->code,
            'phone' => $row->phone,
            'companyId' => $row->company_id,
            'companyName' => $row->company_name,
            'sectorId' => $row->sector_id,
            'sectorName' => $row->sector_name,
            'sectorCode' => $row->sector_code !== null ? (int) $row->sector_code : null,
            'zoneId' => $row->zone_id,
            'zoneName' => $row->zone_name,
            'divisionName' => $row->division_name,
            'district' => $row->district,
            'upazila' => $row->upazila,
            'unionName' => $row->union_name,
            'villageName' => $row->village_name,
            'address' => $row->address,
            'lat' => $row->lat !== null ? (float) $row->lat : null,
            'lng' => $row->lng !== null ? (float) $row->lng : null,
            'status' => $row->status,
            'notes' => $row->notes,
            'feedSharePercent' => $row->feed_share_percent !== null ? (float) $row->feed_share_percent : null,
            'chicksSharePercent' => $row->chicks_share_percent !== null ? (float) $row->chicks_share_percent : null,
            'productTypes' => $row->product_types,
            'feedDealerCount' => $row->feed_dealer_count !== null ? (int) $row->feed_dealer_count : null,
            'chicksDealerCount' => $row->chicks_dealer_count !== null ? (int) $row->chicks_dealer_count : null,
            'broilerFarmCount' => $row->broiler_farm_count !== null ? (int) $row->broiler_farm_count : null,
            'layerFarmCount' => $row->layer_farm_count !== null ? (int) $row->layer_farm_count : null,
            'colorFarmCount' => $row->color_farm_count !== null ? (int) $row->color_farm_count : null,
            'cockFarmCount' => $row->cock_farm_count !== null ? (int) $row->cock_farm_count : null,
            'competitorCompanies' => $row->competitor_companies,
            'createdByEmployeeId' => $row->created_by_employee_id,
            'updatedByEmployeeId' => $row->updated_by_employee_id,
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
