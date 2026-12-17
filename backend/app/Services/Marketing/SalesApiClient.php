<?php

namespace App\Services\Marketing;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Reads the Sales masters the marketing API exposes.
 *
 * `ErpApiClient` covers HRM (hrm) sector/employee lookups, which is a
 * different application with a different schema. This covers the Sales app
 * (sales-api): the approved companies, the sectors that carry each
 * one's `companyId`, and the dealer master.
 *
 * Nothing here is mirrored into a local table. The mobile forms build their
 * company, sector and dealer pickers straight from these responses, so there is
 * no sync job to schedule and no stale master to reconcile.
 *
 * Ids are assigned independently per system, so a Sales id cannot be joined
 * against a local row. The caller stores the id it was given alongside the
 * name, and the name is what the reports read. Each sector also carries
 * `sectorCode`, HRM's integer sector code — that one *is* portable, so it is
 * the only handle a sector can be matched on across systems.
 */
class SalesApiClient
{
    public function isEnabled(): bool
    {
        return config('sales.enabled') && config('sales.base_url') !== '';
    }

    /**
     * Approved companies and sectors, with each sector's real company edge.
     *
     * Reads `GET /api/booking-person-books/form-data`. Three lists are merged,
     * and the order matters — see {@see self::mergeSectors()} for why:
     *
     * - `chicks.sectorList` — chicks-module sectors.
     * - `feed.salesPointList` — **territorial depots**, and the list that
     *   carries the `companyId` edge the mobile company → sector cascade
     *   follows.
     * - `data.sectorList` — only present when the module key is hoisted.
     *
     * @return array{companies: Collection<int, array{id: int, name: string}>, sectors: Collection<int, array{id: int, name: string, sectorCode: int|null, company_id: int|null, is_sales_point: bool}>}
     */
    public function companiesAndSectors(): array
    {
        if (! $this->isEnabled()) {
            return ['companies' => collect(), 'sectors' => collect()];
        }

        $response = $this->safeGet('/api/booking-person-books/form-data', [], true);

        if (! $response || ! $response->successful()) {
            return ['companies' => collect(), 'sectors' => collect()];
        }

        $data = $response->json('data') ?? [];
        $feed = is_array($data['feed'] ?? null) ? $data['feed'] : [];
        $chicks = is_array($data['chicks'] ?? null) ? $data['chicks'] : [];

        $companies = collect()
            ->merge($this->mapCompanies($feed['companyList'] ?? []))
            ->merge($this->mapCompanies($chicks['companyList'] ?? []))
            ->merge($this->mapCompanies($data['companyList'] ?? []))
            ->unique('name')
            ->values();

        $sectors = $this->mergeSectors([
            $this->mapSectors($chicks['sectorList'] ?? [], isSalesPoint: false),
            $this->mapSectors($feed['salesPointList'] ?? [], isSalesPoint: true),
            $this->mapSectors($data['sectorList'] ?? [], isSalesPoint: false),
        ]);

        return ['companies' => $companies, 'sectors' => $sectors];
    }

    /**
     * Merge sector rows from several lists, first occurrence winning.
     *
     * Rows are de-duplicated by name, but the *first* list to provide a name
     * wins rather than the richest row: the lists describe different things.
     * `feed.salesPointList` names sales depots ("Barishal Depot"),
     * `chicks.sectorList` names production units ("Comilla Hatchery"), and
     * renaming either to the other would give an officer a depot where they
     * expect a hatchery.
     *
     * A later row can still fill in a `company_id` the winner left null, since
     * that is a fact about the row rather than a naming choice.
     *
     * @param  array<int, Collection<int, array{id: int, name: string, sectorCode: int|null, company_id: int|null, is_sales_point: bool}>>  $lists
     * @return Collection<int, array{id: int, name: string, sectorCode: int|null, company_id: int|null, is_sales_point: bool}>
     */
    private function mergeSectors(array $lists): Collection
    {
        $byName = [];
        $order = [];

        foreach ($lists as $list) {
            foreach ($list as $row) {
                $key = $this->normalise($row['name']);

                if (! isset($byName[$key])) {
                    $byName[$key] = $row;
                    $order[] = $key;

                    continue;
                }

                // Same name from another list: only backfill a missing company,
                // never overwrite the winning row's identity.
                if ($byName[$key]['company_id'] === null && $row['company_id'] !== null) {
                    $byName[$key]['company_id'] = $row['company_id'];
                }
            }
        }

        $merged = [];

        foreach ($order as $key) {
            $merged[] = $byName[$key];
        }

        return collect($merged);
    }

    /**
     * Active dealers from every Sales dealer group.
     *
     * `GET /api/all-dealer-lists` returns five group lists (`eggDealList`,
     * `feedDealList`, `fertilizerDealList`, `liveBirdDealList`, `wastageDealList`)
     * plus a `zoneList`. All are merged here into one flat list.
     *
     * The endpoint is public, unpaginated, and returns the full master in one
     * response, so callers must cache. It also degrades to a 500 with six empty
     * arrays when any active dealer has a null `zoneId` — see
     * {@see self::dealersFromPayload()}, which treats an empty result as
     * "unavailable" rather than "no dealers".
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function dealers(): Collection
    {
        if (! $this->isEnabled()) {
            return collect();
        }

        $response = $this->safeGet('/api/all-dealer-lists');

        if (! $response || ! $response->successful()) {
            return collect();
        }

        return $this->dealersFromPayload($response->json());
    }

    /**
     * Flatten a decoded `/api/all-dealer-lists` body.
     *
     * Split out from {@see self::dealers()} so tests can exercise the parsing
     * without an HTTP call.
     *
     * @param  array<string, mixed>|null  $payload
     * @return Collection<int, array<string, mixed>>
     */
    public function dealersFromPayload(?array $payload): Collection
    {
        $data = $payload['data'] ?? null;

        if (! is_array($data)) {
            return collect();
        }

        $dealers = collect();

        foreach ($this->dealerGroupKeys() as $key) {
            $rows = $data[$key] ?? [];

            if (! is_array($rows)) {
                continue;
            }

            foreach ($rows as $row) {
                if (! is_array($row)) {
                    continue;
                }

                $dealer = $this->mapDealer($row, substr($key, 0, -4));

                if ($dealer !== null) {
                    $dealers->push($dealer);
                }
            }
        }

        return $dealers->unique('source_id')->values();
    }

    /**
     * @return array<int, string>
     */
    private function dealerGroupKeys(): array
    {
        return [
            'eggDealList',
            'feedDealList',
            'fertilizerDealList',
            'liveBirdDealList',
            'wastageDealList',
        ];
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>|null
     */
    private function mapDealer(array $row, string $group): ?array
    {
        $name = trim((string) ($row['tradeName'] ?? ''));
        $id = (int) ($row['id'] ?? 0);

        if ($name === '' || $id <= 0) {
            return null;
        }

        // `zoneName` is written by the Sales transform; the nested `zone.id` is
        // deliberately ignored because zone ids are not portable between
        // systems. A dealer with no zone name simply cannot be attributed to a
        // zone and is kept with a null one.
        $zoneName = trim((string) ($row['zoneName'] ?? ''));

        return [
            'source_id' => $id,
            'name' => $name,
            'code' => $this->nullableString($row['dealerCode'] ?? null),
            'contact_person' => $this->nullableString($row['contactPerson'] ?? null),
            'phone' => $this->nullableString($row['phone'] ?? null),
            'alt_phone' => $this->nullableString($row['alterPhone'] ?? null),
            'address' => $this->nullableString($row['address'] ?? null),
            'zone_name' => $zoneName !== '' ? $zoneName : null,
            'dealer_group' => $group,
        ];
    }

    /**
     * @param  mixed  $rows
     * @return Collection<int, array{id: int, name: string}>
     */
    private function mapCompanies(mixed $rows): Collection
    {
        return collect(is_array($rows) ? $rows : [])
            ->map(function ($row) {
                // Sales stores the English display name in `nameEn`, not `name`.
                $name = trim((string) ($row['nameEn'] ?? $row['name'] ?? ''));
                $id = (int) ($row['id'] ?? 0);

                return $name !== '' ? ['id' => $id, 'name' => $name] : null;
            })
            ->filter()
            ->values();
    }

    /**
     * @param  mixed  $rows
     * @return Collection<int, array{id: int, name: string, sectorCode: int|null, company_id: int|null, is_sales_point: bool}>
     */
    private function mapSectors(mixed $rows, bool $isSalesPoint = false): Collection
    {
        return collect(is_array($rows) ? $rows : [])
            ->map(function ($row) use ($isSalesPoint) {
                $name = trim((string) ($row['name'] ?? $row['salesPointName'] ?? ''));

                if ($name === '') {
                    return null;
                }

                $companyId = $row['companyId'] ?? $row['company_id'] ?? null;

                return [
                    'id' => (int) ($row['id'] ?? 0),
                    // Passed straight through. Sales' own id is local to Sales;
                    // `sectorCode` is HRM's number and the one the other apps
                    // store, so it is the only portable handle on a sector.
                    'sectorCode' => $this->resolveSectorCode($row),
                    'name' => $name,
                    // This is the real edge the mobile forms used to guess.
                    'company_id' => is_numeric($companyId) && (int) $companyId > 0 ? (int) $companyId : null,
                    'is_sales_point' => $isSalesPoint || (bool) ($row['isSalesPoint'] ?? false),
                ];
            })
            ->filter()
            ->values();
    }

    /**
     * The portable sector code Sales sends beside its own sector id.
     *
     * Null when Sales has not shipped `sectorCode` for this row yet, and for
     * anything non-numeric or non-positive: the code is an identifier, never a
     * label, so a half-parsed value is worse than none.
     *
     * @param  array<string, mixed>  $row
     */
    private function resolveSectorCode(array $row): ?int
    {
        $code = $row['sectorCode'] ?? $row['sector_code'] ?? $row['code'] ?? null;

        if (! is_numeric($code)) {
            return null;
        }

        $code = (int) $code;

        return $code > 0 ? $code : null;
    }

    private function normalise(string $value): string
    {
        return Str::of($value)->trim()->lower()->replaceMatches('/\s+/u', ' ')->value();
    }

    private function nullableString(mixed $value): ?string
    {
        $text = trim((string) ($value ?? ''));

        return $text !== '' ? $text : null;
    }

    /**
     * @param  array<string, mixed>  $query
     */
    private function safeGet(string $path, array $query = [], bool $withToken = false): ?Response
    {
        try {
            $request = Http::timeout(max(1, (int) config('sales.timeout')))
                ->acceptJson()
                ->baseUrl((string) config('sales.base_url'));

            // `/api/get-zone` and `/api/all-dealer-lists` are public. Only
            // `form-data` requires a Bearer, and it reuses the ERP service
            // token when one is configured.
            if ($withToken) {
                $token = trim((string) (config('erp.token') ?? ''));

                if ($token !== '') {
                    $request = $request->withToken($token);
                }
            }

            return $request->get($path, $query);
        } catch (Throwable $exception) {
            Log::warning('Sales API request failed', [
                'path' => $path,
                'message' => $exception->getMessage(),
            ]);

            return null;
        }
    }
}