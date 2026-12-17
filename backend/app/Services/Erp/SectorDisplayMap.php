<?php

namespace App\Services\Erp;

use App\Models\ErpSector;

/**
 * Sector display labels for the ZKTeco UI.
 *
 * `erp_sectors.sector_code` is HRM's portable integer sector code — the number
 * SCM, Accounts and the mobile apps store. It is read-only here: this app may
 * show it but never edits it, because the ERP sync owns it.
 *
 * The sector option lists handed to the pages come from the ERP API (they carry
 * `sectorCode`); rows only carry `sector_id`, so their label is resolved from
 * that option list first and from the local `erp_sectors` mirror when the ERP
 * list is unavailable. A sector without a code still renders its name — the
 * local row id is never used as a stand-in for the code.
 */
class SectorDisplayMap
{
    /**
     * Build `sector_id => ['name' => …, 'code' => …]` from the ERP option list,
     * filling any id the list does not cover from the local mirror (one query).
     *
     * @param  iterable<int, array{id?: int, name?: string, sectorCode?: int|null}>  $erpSectors
     * @param  array<int, int|string|null>  $fallbackIds  sector ids used by the rows on screen
     * @return array<int, array{name: string, code: int|null}>
     */
    public function build(iterable $erpSectors, array $fallbackIds = []): array
    {
        $map = [];

        foreach ($erpSectors as $sector) {
            $id = (int) ($sector['id'] ?? 0);
            if ($id <= 0) {
                continue;
            }

            $map[$id] = [
                'name' => (string) ($sector['name'] ?? ''),
                'code' => $this->normalizeCode($sector['sectorCode'] ?? null),
            ];
        }

        $missing = [];
        foreach ($fallbackIds as $id) {
            $id = (int) $id;
            if ($id > 0 && ! isset($map[$id])) {
                $missing[$id] = $id;
            }
        }

        if ($missing !== []) {
            foreach (ErpSector::query()->whereIn('id', array_values($missing))->get(['id', 'name', 'sector_code']) as $sector) {
                $map[(int) $sector->id] = [
                    'name' => (string) $sector->name,
                    'code' => $this->normalizeCode($sector->sector_code),
                ];
            }
        }

        return $map;
    }

    /**
     * The same map flattened to `sector_id => 'Name (code)'` strings.
     *
     * @param  iterable<int, array{id?: int, name?: string, sectorCode?: int|null}>  $erpSectors
     * @param  array<int, int|string|null>  $fallbackIds
     * @return array<int, string>
     */
    public function labels(iterable $erpSectors, array $fallbackIds = []): array
    {
        $labels = [];

        foreach ($this->build($erpSectors, $fallbackIds) as $id => $entry) {
            $labels[$id] = $this->label($entry);
        }

        return $labels;
    }

    /**
     * `Name (code)` when a code exists, `Name` when it does not, `—` when the
     * sector itself is unknown.
     *
     * @param  array{name?: string, code?: int|null}|null  $entry
     */
    public function label(?array $entry): string
    {
        $name = trim((string) ($entry['name'] ?? ''));
        if ($name === '') {
            return '—';
        }

        $code = $this->normalizeCode($entry['code'] ?? null);

        return $code !== null ? $name.' ('.$code.')' : $name;
    }

    /**
     * Codes arrive as ints from the ERP API and as cast ints from Eloquent, but
     * older payloads may send strings; anything non-positive is "no code".
     */
    private function normalizeCode(mixed $code): ?int
    {
        if ($code === null || $code === '') {
            return null;
        }

        if (! is_numeric($code)) {
            return null;
        }

        $code = (int) $code;

        return $code > 0 ? $code : null;
    }
}
