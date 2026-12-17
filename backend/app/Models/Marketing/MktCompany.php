<?php

namespace App\Models\Marketing;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * A company the mobile marketing forms can file a record against.
 *
 * Rows come from two places and `source` records which: `manual` for the curated
 * Bangladesh feed and chicks master loaded by `MarketingCompanySeeder`, `sales`
 * for a company discovered by `marketing:sync-companies`. The sync only ever
 * inserts `sales` rows, so a curated row can never be overwritten by an
 * upstream rename.
 *
 * Not related to `MktParty::company_id` by any foreign key. The marketing
 * tables store a company id as an opaque integer because the officer picks from
 * whichever master offered the company, and `company_name` is stored beside it
 * as the thing reports actually read.
 */
class MktCompany extends Model
{
    protected $table = 'mkt_companies';

    protected $fillable = [
        'name',
        'source',
        'source_id',
        'brand',
        'category',
        'feed',
        'chicks',
        'breeder',
        'notes',
        'is_active',
        'synced_at',
    ];

    protected function casts(): array
    {
        return [
            // Nullable on purpose: the source sheet carries `Unknown`,
            // `Not verified` and `Historical/Verify` as well as Yes/No, and
            // collapsing those to false would assert the company does not do
            // that thing.
            'feed' => 'boolean',
            'chicks' => 'boolean',
            'breeder' => 'boolean',
            'is_active' => 'boolean',
            'source_id' => 'integer',
            'synced_at' => 'datetime',
        ];
    }

    /**
     * Curated rows this application owns. A sync must never write these.
     */
    public function scopeManual(Builder $query): Builder
    {
        return $query->where('source', 'manual');
    }

    /**
     * Rows still offered to the officer. Retired companies are hidden rather
     * than deleted, because a farm may already reference one.
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    /**
     * The key every cross-system match is made on.
     *
     * Ids are assigned independently by each application, so a name is the only
     * portable identifier. Normalised the same way the sync and the Sales client
     * normalise theirs, so all three agree on what "the same company" means.
     */
    public static function normalise(string $value): string
    {
        $collapsed = preg_replace('/\s+/u', ' ', trim($value)) ?? trim($value);

        return mb_strtolower($collapsed);
    }
}