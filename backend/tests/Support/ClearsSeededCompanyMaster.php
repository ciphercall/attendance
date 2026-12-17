<?php

namespace Tests\Support;

use App\Models\Marketing\MktCompany;

/**
 * Start a test from an empty curated company master.
 *
 * `mkt_companies` is seeded by a migration, so `RefreshDatabase` leaves the
 * full 93-row master in place rather than an empty table. That is correct for
 * production — the master is shipped reference data — but tests that assert on
 * a fixture of their own (an exact row count, an empty state, a pagination
 * boundary, a name they are about to insert) have to clear it first, or they
 * are really asserting against the shipped rows.
 *
 * A test that genuinely wants the curated master, such as the seeder test,
 * simply does not use this trait and seeds what it needs.
 *
 * Call from setUp() after the database is refreshed. `RefreshDatabase` wraps
 * each test in a transaction, so the deletion does not leak into the next one.
 */
trait ClearsSeededCompanyMaster
{
    protected function clearSeededCompanyMaster(): void
    {
        MktCompany::query()->delete();
    }
}
