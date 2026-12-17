<?php

namespace App\Support;

use Illuminate\Support\Facades\Schema;

/**
 * `sector_code` was added after the first deployments, so a database that has
 * not run the latest migration yet must not break the pages that list sectors.
 */
class ErpSectorColumns
{
    /**
     * @return array<int, string>
     */
    public static function forSelect(): array
    {
        $columns = ['id', 'name'];

        if (Schema::hasColumn('erp_sectors', 'sector_code')) {
            $columns[] = 'sector_code';
        }

        return $columns;
    }

    public static function hasSectorCode(): bool
    {
        return Schema::hasColumn('erp_sectors', 'sector_code');
    }
}
