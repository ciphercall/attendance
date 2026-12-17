<?php

namespace App\Services\Erp;

use App\Models\ErpEmployee;
use App\Models\ErpSector;
use Illuminate\Support\Collection;

class ErpLocalMasterDataReader
{
    /**
     * @param  array<int, int>  $sectorIds
     * @return array<int, string>
     */
    public function sectorNamesByIds(array $sectorIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $sectorIds), fn (int $id) => $id > 0)));
        if ($ids === []) {
            return [];
        }

        $sectors = $this->sectorsByIds($sectorIds);

        return array_map(fn (array $sector) => $sector['name'], $sectors);
    }

    /**
     * Sector name plus HRM's portable `sector_code` for each mirrored sector id.
     *
     * One query for both columns so callers that render `Name (code)` never need
     * a second lookup per row. `sector_code` is null when the ERP has not sent
     * one yet — callers show `—`, never the local row id.
     *
     * @param  array<int, int>  $sectorIds
     * @return array<int, array{name: string, sector_code: int|null}>
     */
    public function sectorsByIds(array $sectorIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $sectorIds), fn (int $id) => $id > 0)));
        if ($ids === []) {
            return [];
        }

        $sectors = [];
        foreach (ErpSector::query()->whereIn('id', $ids)->get(['id', 'name', 'sector_code']) as $sector) {
            $sectors[(int) $sector->id] = [
                'name' => (string) $sector->name,
                'sector_code' => $sector->sector_code !== null ? (int) $sector->sector_code : null,
            ];
        }

        return $sectors;
    }

    /**
     * @param  array<int, int>  $pins
     * @return array<int, array{name: string, designation: string|null, department: string|null, erp_employee_id: int|null, emp_id: string|null, sector_id: int|null}>
     */
    public function profilesByPins(array $pins): array
    {
        $pins = array_values(array_unique(array_filter(array_map('intval', $pins), fn (int $pin) => $pin > 0)));
        if ($pins === []) {
            return [];
        }

        /** @var Collection<int, ErpEmployee> $rows */
        $rows = ErpEmployee::query()
            ->whereIn('pin', $pins)
            ->orWhereIn('erp_employee_id', $pins)
            ->get();

        $profiles = [];
        foreach ($rows as $row) {
            $profile = $row->toProfileArray();
            if ($row->pin) {
                $profiles[(int) $row->pin] = $profile;
            }
            $profiles[(int) $row->erp_employee_id] = $profile;
        }

        $byPin = [];
        foreach ($pins as $pin) {
            if (isset($profiles[$pin])) {
                $byPin[$pin] = $profiles[$pin];
            }
        }

        return $byPin;
    }
}
