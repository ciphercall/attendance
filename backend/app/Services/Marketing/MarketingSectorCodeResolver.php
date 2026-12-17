<?php

namespace App\Services\Marketing;

use App\Support\SafeCache;
use Illuminate\Support\Str;

/**
 * Resolves HRM's portable sector code for a marketing row from the Sales
 * sector master.
 *
 * The mobile app now posts `sector_code` beside the Sales sector id/name, but
 * older clients only send `sector_id`/`sector_name`. New rows must not stay
 * code-less until the nightly backfill runs, so the write path asks this
 * resolver when the request omits the code.
 *
 * Sales ids are local to Sales and must never be joined to `erp_sectors.id`;
 * only `sectorCode` is portable. The map is cached for the configured Sales
 * TTL because it is identical for every request.
 */
class MarketingSectorCodeResolver
{
    public function __construct(private readonly SalesApiClient $sales) {}

    /**
     * Resolve by Sales sector id first, then by normalised sector name.
     */
    public function resolve(?int $sectorId, ?string $sectorName = null): ?int
    {
        if ($sectorId === null && ($sectorName === null || trim($sectorName) === '')) {
            return null;
        }

        $map = SafeCache::remember(
            'marketing.sector_codes',
            max(60, (int) config('sales.cache_ttl', 300)),
            function (): array {
                if (! $this->sales->isEnabled()) {
                    return ['byId' => [], 'byName' => []];
                }

                $rows = $this->sales->companiesAndSectors()['sectors'] ?? collect();

                $byId = [];
                $byName = [];

                foreach ($rows as $row) {
                    $code = $row['sectorCode'] ?? null;

                    if (! is_numeric($code) || (int) $code <= 0) {
                        continue;
                    }

                    $code = (int) $code;
                    $id = (int) ($row['id'] ?? 0);

                    if ($id > 0 && ! isset($byId[$id])) {
                        $byId[$id] = $code;
                    }

                    $key = $this->normalise((string) ($row['name'] ?? ''));

                    if ($key !== '' && ! isset($byName[$key])) {
                        $byName[$key] = $code;
                    }
                }

                return ['byId' => $byId, 'byName' => $byName];
            }
        );

        if ($sectorId !== null && isset($map['byId'][$sectorId])) {
            return $map['byId'][$sectorId];
        }

        $key = $this->normalise((string) $sectorName);

        return $key !== '' && isset($map['byName'][$key]) ? $map['byName'][$key] : null;
    }

    private function normalise(string $value): string
    {
        return Str::of($value)->trim()->lower()->replaceMatches('/\s+/u', ' ')->value();
    }
}
