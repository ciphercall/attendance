<?php

namespace App\Http\Controllers\Api\Mobile\Marketing;

use App\Http\Controllers\Controller;
use App\Models\Marketing\MktCompany;
use App\Models\Marketing\MktMarket;
use App\Services\Marketing\SalesApiClient;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/**
 * Serves the organisational pickers the mobile farm, dealer and market forms
 * need.
 *
 * The officer picks the company first; the sector cascades from it and the
 * market from the sector. Nothing here derives a company or a sector from the
 * zone any more — the employee's zone is a read-only fact about the record, and
 * narrowing their choices by it only hid options they legitimately needed.
 *
 * Company and sector lists come straight from the Sales master rather than a
 * local mirror, so there is no sync to keep fresh and no table to drop. The
 * `companyId` on each sector row is the real edge the cascade follows.
 *
 * Markets are local to this application — they are records this app creates,
 * not something Sales knows about — so they are read from `mkt_markets` and
 * filtered by the sector the officer selected.
 */
class MarketingContextController extends Controller
{
    public function __construct(private readonly SalesApiClient $sales) {}

    /**
     * GET /marketing/context?zone_id=&zone_name=&sector_id=&lat=&lng=
     *
     * Returns the caller's zone (echoed back, not looked up) plus the company
     * and sector lists the pickers are built from, and the markets belonging to
     * the requested sector.
     */
    public function show(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'zone_id' => 'nullable|integer|min:1',
            'zone_name' => 'nullable|string|max:150',
            'sector_id' => 'nullable|integer|min:1',
            'company_id' => 'nullable|integer|min:1',
            'market_id' => 'nullable|integer|min:1|exists:mkt_markets,id',
            'lat' => 'nullable|numeric|between:-90,90',
            'lng' => 'nullable|numeric|between:-180,180',
            'limit' => 'nullable|integer|min:1|max:500',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'errors' => $validator->errors(),
            ], 422);
        }

        $zoneName = trim((string) $request->input('zone_name', ''));

        [$companies, $sectors] = $this->organisations();

        return response()->json([
            'success' => true,
            'message' => 'Marketing context fetched successfully.',
            'data' => [
                // Echoed rather than resolved: the app holds a Sales zone id,
                // not a local one, and the form shows the zone read-only.
                'zone' => $zoneName === '' ? null : [
                    'id' => (int) $request->input('zone_id', 0) ?: null,
                    'name' => $zoneName,
                ],
                'companies' => $companies,
                'sectors' => $sectors,
                'markets' => $this->markets($request),
            ],
        ]);
    }

    /**
     * GET /marketing/dealers?q=&limit=
     *
     * The existing-dealer picker for the mobile dealer form, backed by the
     * Sales dealer master instead of a hardcoded demo catalog.
     *
     * Deliberately unfiltered. The Sales dealer master carries no company or
     * sector edge — a dealer row is `tradeName`, `dealerCode`, `contactPerson`,
     * `phone` and a zone — so there is nothing here to narrow by company, and
     * narrowing by zone would hide dealers the officer legitimately trades with.
     * The picker is searchable instead.
     *
     * The upstream list is a full unpaginated dump, so the response is cached
     * and the search is applied in memory.
     */
    public function dealers(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'q' => 'nullable|string|max:200',
            'limit' => 'nullable|integer|min:1|max:500',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'errors' => $validator->errors(),
            ], 422);
        }

        $limit = (int) $request->input('limit', 200);

        $dealers = Cache::remember(
            'marketing.sales_dealers',
            max(60, (int) config('sales.cache_ttl', 300)),
            fn () => $this->sales->dealers()->all(),
        );

        $rows = collect($dealers);

        if ($request->filled('q')) {
            $needle = $this->normalise($request->input('q'));
            $rows = $rows->filter(function (array $dealer) use ($needle) {
                foreach (['name', 'code', 'contact_person', 'phone'] as $field) {
                    if ($this->normalise($dealer[$field] ?? '') !== ''
                        && str_contains($this->normalise($dealer[$field] ?? ''), $needle)) {
                        return true;
                    }
                }

                return false;
            });
        }

        $total = $rows->count();

        return response()->json([
            'success' => true,
            'message' => 'Dealers fetched successfully.',
            'meta' => [
                'total' => $total,
                'returned' => min($total, $limit),
                'source' => 'sales',
            ],
            'records' => $rows->take($limit)->values()->map(fn (array $dealer) => [
                // `sourceId` is a Sales id. It is returned for traceability only —
                // it is not an `mkt_parties` id and must never be written as one.
                'sourceId' => $dealer['source_id'] ?? null,
                'name' => $dealer['name'] ?? null,
                'code' => $dealer['code'] ?? null,
                'contactPerson' => $dealer['contact_person'] ?? null,
                'phone' => $dealer['phone'] ?? null,
                'altPhone' => $dealer['alt_phone'] ?? null,
                'address' => $dealer['address'] ?? null,
                'zoneName' => $dealer['zone_name'] ?? null,
                'dealerGroup' => $dealer['dealer_group'] ?? null,
            ])->all(),
        ]);
    }

    /**
     * The company and sector lists, cached together.
     *
     * **Companies are merged, sectors are not.** A company may come from the
     * local master (`mkt_companies`, the curated Bangladesh feed and chicks
     * list) or from Sales, and a name held locally wins over the same name
     * upstream — see {@see \App\Services\Marketing\MarketingCompanySyncService}.
     * Local rows are listed first so the app's own master leads the picker.
     *
     * Sectors stay a pure Sales read. The cascade follows the real `companyId`
     * edge Sales puts on each sector row, and there is nothing worth mirroring
     * locally — which is also why a company with no Sales sectors is flagged
     * `hasSectors: false` rather than silently offering an empty list.
     *
     * @return array{0: array<int, array{id: int, name: string, source: string, hasSectors: bool, category: string|null, feed: bool|null, chicks: bool|null, breeder: bool|null}>, 1: array<int, array{id: int, name: string, sectorCode: int|null, companyId: int|null}>}
     */
    private function organisations(): array
    {
        return Cache::remember(
            'marketing.sales_organisations',
            max(60, (int) config('sales.cache_ttl', 300)),
            function () {
                $masters = $this->sales->companiesAndSectors();

                $sectors = $masters['sectors']
                    ->filter(fn (array $sector) => (int) $sector['id'] > 0)
                    ->map(fn (array $sector) => [
                        'id' => (int) $sector['id'],
                        'name' => (string) $sector['name'],
                        'sectorCode' => $sector['sectorCode'] !== null ? (int) $sector['sectorCode'] : null,
                        'companyId' => $sector['company_id'] !== null ? (int) $sector['company_id'] : null,
                    ])
                    ->values()
                    ->all();

                // Which Sales companies actually have a sector under them. The
                // app hides the sector picker when the answer is no, because on
                // the market form that field is required and an empty list would
                // dead-end the form.
                $sectorCompanyIds = [];
                foreach ($sectors as $sector) {
                    if ($sector['companyId'] !== null) {
                        $sectorCompanyIds[$sector['companyId']] = true;
                    }
                }

                $companies = [];

                // Local rows first, keyed by name so a Sales duplicate is skipped
                // rather than appended.
                $claimed = [];

                foreach (MktCompany::query()->active()->orderBy('name')->get() as $local) {
                    $key = MktCompany::normalise((string) $local->name);
                    $claimed[$key] = true;

                    $companies[] = [
                        'id' => (int) $local->id,
                        'name' => (string) $local->name,
                        'source' => (string) $local->source,
                        // A local row's id is not a Sales id, so it can never
                        // match a sector's companyId. Said plainly rather than
                        // guessed at.
                        'hasSectors' => false,
                        // What the curated sheet says the company does. The
                        // mobile product pickers narrow their company lists by
                        // these, so a company inserted into `mkt_companies`
                        // shows up under the matching product category.
                        'category' => $local->category !== null ? (string) $local->category : null,
                        'feed' => $local->feed,
                        'chicks' => $local->chicks,
                        'breeder' => $local->breeder,
                    ];
                }

                foreach ($masters['companies'] as $company) {
                    $id = (int) $company['id'];
                    $name = (string) $company['name'];

                    if ($id <= 0 || $name === '') {
                        continue;
                    }

                    $key = MktCompany::normalise($name);

                    // Local wins. The upstream row is simply not offered.
                    if (isset($claimed[$key])) {
                        continue;
                    }
                    $claimed[$key] = true;

                    $companies[] = [
                        'id' => $id,
                        'name' => $name,
                        'source' => 'sales',
                        'hasSectors' => isset($sectorCompanyIds[$id]),
                        // Sales carries no category for a company, so these are
                        // left null. The mobile picker keeps a null-flag company
                        // in every category rather than hiding it.
                        'category' => null,
                        'feed' => null,
                        'chicks' => null,
                        'breeder' => null,
                    ];
                }

                return [$companies, $sectors];
            },
        );
    }

    /**
     * Markets belonging to the requested sector, nearest the captured position
     * first when the caller sent a fix.
     *
     * A market with no coordinates sorts last rather than winning on a zero
     * distance.
     *
     * @return array<int, array<string, mixed>>
     */
    private function markets(Request $request): array
    {
        $query = MktMarket::query();

        if ($request->filled('sector_id')) {
            $query->where('sector_id', (int) $request->input('sector_id'));
        } elseif ($request->filled('market_id')) {
            $query->whereKey((int) $request->input('market_id'));
        }

        $lat = $request->filled('lat') ? (float) $request->input('lat') : null;
        $lng = $request->filled('lng') ? (float) $request->input('lng') : null;

        return $query
            ->orderBy('name')
            ->get()
            ->sortBy(fn (MktMarket $market) => $this->distanceKm($lat, $lng, $market->lat, $market->lng))
            ->take(100)
            ->map(fn (MktMarket $market) => [
                'id' => $market->id,
                'name' => $market->name,
                'district' => $market->district,
                'zoneId' => $market->zone_id,
                'zoneName' => $market->zone_name,
                'companyId' => $market->company_id,
                'companyName' => $market->company_name,
                'sectorId' => $market->sector_id,
                'sectorName' => $market->sector_name,
            ])
            ->values()
            ->all();
    }

    private function distanceKm(?float $lat, ?float $lng, mixed $marketLat, mixed $marketLng): float
    {
        $marketLat = $marketLat === null ? null : (float) $marketLat;
        $marketLng = $marketLng === null ? null : (float) $marketLng;

        if ($lat === null || $lng === null || $marketLat === null || $marketLng === null) {
            return INF;
        }

        $earthRadiusKm = 6371.0;
        $toRad = fn (float $deg): float => deg * M_PI / 180.0;

        $dLat = $toRad($marketLat - $lat);
        $dLng = $toRad($marketLng - $lng);

        $a = sin($dLat / 2) ** 2 + cos($toRad($lat)) * cos($toRad($marketLat)) * sin($dLng / 2) ** 2;
        // Clamped because floating point can push this just past 1, which would
        // make asin() return NAN and sort the row unpredictably.
        $a = min(1.0, $a);

        return $earthRadiusKm * 2 * atan2(sqrt($a), sqrt(1 - $a));
    }

    private function normalise(?string $value): string
    {
        return Str::of((string) $value)
            ->trim()
            ->lower()
            ->replaceMatches('/\s+/u', ' ')
            ->value();
    }
}
