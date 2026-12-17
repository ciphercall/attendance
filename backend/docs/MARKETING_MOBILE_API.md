# Farm & Dealer Marketing Mobile API

Phase-1 field collection API for dealers and farms, exposed under the public mobile routes on Attendance Automation.

Full details of related integration endpoints: [INTEGRATION_API.md](INTEGRATION_API.md).

## Feature flag

Seeded in `MobileAppEndpointConfigSeeder`:

| Key | Default | Meaning |
|-----|---------|---------|
| `feature.marketing.enabled` | `true` | Attandance_App may show Farm & Dealer module when this flag is enabled in `/api/v1/mobile/app-config` |

Re-seed configs: `php artisan db:seed --class=MobileAppEndpointConfigSeeder`

## Tables (9)

Migration: `database/migrations/2026_07_29_100000_create_mkt_marketing_tables.php`

| Table | Purpose |
|-------|---------|
| `mkt_markets` | Market / bazaar masters (+ market-intelligence & zone columns, see migration `2026_09_01_100000_add_zone_and_market_intel_to_mkt_tables.php`) |
| `mkt_parties` | dealer / farm / farmer / outlet / prospect (+ `zone_id`, `zone_name`, `farm_type`, `visit_type`) |
| `mkt_party_products` | Product demand/stock/competitor rows per party |
| `mkt_visits` | Field visit check-in / check-out (+ `zone_id`, `zone_name`, `feed_findings`, `chicks_findings`) |
| `mkt_visit_products` | Observed stock / order lines on a visit |
| `mkt_farm_surveys` | Farm survey header |
| `mkt_survey_values` | Dynamic metric key/value rows |
| `mkt_followups` | Open / done / cancelled follow-up actions |
| `mkt_attachments` | Morph attachments (WebP stored) |

### Organisational fields

#### Farm type vs farm category

The farm form has two dropdowns whose labels are easy to confuse, and the wire keys have not changed:

| Mobile label | Wire key | Column | Values |
|---|---|---|---|
| **Farm type** | `visit_type` | `mkt_parties.visit_type` (30 chars, indexed) | `regular_farm`, `model_farm`, `other_farm` |
| **Farm category** | `farm_type` | `mkt_parties.farm_type` (30) / `mkt_farm_surveys.farm_type` (80) | `broiler`, `layer`, `color`, … |

`visit_type` is the regular/model/other classification the web reports filter on as **Farm type**. The column name
predates the label and is kept so no client or stored URL has to change; the API validates it with
`in:regular_farm,model_farm,other_farm` and returns it as `visitType`. `farm_type` is the broiler/layer/color
**Farm category**, free text, `max:80` on the survey endpoint.

There **was** no local org master. `mkt_zones` / `mkt_companies` / `mkt_sectors` / `mkt_zone_sectors` were added in `2026_10_01_100000` to resolve a company and sector from the employee's zone, and dropped again in `2026_10_02_100000_remove_marketing_org_master`. The zone-to-sector map had no consumer once the officer began picking the company and cascading down from it.

**`mkt_companies` returned in `2026_10_04_100000_recreate_mkt_companies`** — companies only. Zones and sectors are still not mirrored: the zone is read-only on the forms and the sector list stays a live Sales read. The company table now has a real consumer (the officer's company picker) and carries the curated Bangladesh feed and chicks master:

| Column | Notes |
|---|---|
| `name` | **unique** — the join key across systems; ids are assigned independently per system |
| `source` | `manual` (curated, seeded) \| `sales` (discovered by the sync). **Local always wins** |
| `source_id` | Sales id, or the source sheet's SL. Indexed, **not** unique |
| `brand` / `category` | Group/brand name; `both` \| `feed` \| `chicks` |
| `feed` / `chicks` / `breeder` | **nullable booleans** — `Unknown` / `Not verified` are `null`, not `false` |
| `notes` | Keeps the source sheet's qualifier verbatim |
| `is_active` | Soft removal; a row a farm may reference is never deleted |

`sales: null` for a curated row is never overwritten. Sectors are still read live from Sales, so **a curated company has no sectors** — `/context` flags it `hasSectors: false` and the app hides the sector picker where it is required.

### The fields on a record

| Column | Source | Notes |
|--------|--------|-------|
| `zone_id` / `zone_name` | The employee's HRM profile, joined by name to Sales `get-zone` | Read-only on the form. The zone files with the record because every list and report keys off it |
| `company_id` / `company_name` | The officer's pick from `/context` (local master + Sales) | `company_name` is stored so the reports can read it with no master to join |
| `sector_id` / `sector_name` | The officer's pick, narrowed by the company's `companyId` | Same |
| `sector_code` | HRM's integer sector code, posted beside `sector_id` as `sector_code` | The only **portable** sector handle — a Sales id means nothing outside Sales and a name is a label upstream may reword. Nullable: filled later by `marketing:backfill-sector-codes` for rows written before the column existed |
| `market_id` | `mkt_markets`, narrowed by `sector_id` | A local record, not a Sales master |
| `gelender` | Optional: known person's name / introducer for the dealer | Stored on the row, new field |
| `customer_type` | Optional: `dealer` · `direct_farm` · `others` · `all` | Replaces `payment_mode` on the dealer form |
| `business_type` | Optional: `chicks` · `feed` · `fish` · `poultry_feed` · `all` · `others` | Replaces `lead_status` on the dealer form |

Ids stay **opaque**, as they were before the master existed. They are assigned independently per system, so a Sales id cannot be joined against a local row — which is exactly why the name is stored beside every one of them. `sector_code` is the exception: it is HRM's number, the one every other application stores, so it is the only field that can be matched across systems. It is stored on `mkt_markets`, `mkt_parties` and `mkt_visits` (migration `2026_10_27_000001_add_sector_code_to_mkt_tables`), nullable and **not unique** — many rows share one sector.

> **Why not `exists:` validation.** The app posts ids from the Sales master, not from this database. A hard FK would 422 every save from an installed client. The stored name is what the reports read; the id stays a reference back to where the officer picked it.

`SALES_API_ENABLED` and `SALES_API_BASE_URL` remain in `config/sales.php` because `/context` and `/dealers` proxy the Sales masters live. They **default to the production values** (`true` and `https://sales.ciphercall.dev`), so they need no per-deployment env var — the deployment target is the server's copy of this repo, where `.env` cannot be hand-edited.

## Endpoints

Base: `/api/v1/mobile/marketing`

Response shape matches other mobile endpoints: `{ success, errors }` on validation failure, `{ success, message, records|data }` on success. JSON fields are camelCase.

| Method | Path | Notes |
|--------|------|-------|
| GET | `/context` | Query: `zone_id` or `zone_name` (echoed back, not looked up), `company_id`, `sector_id`, `market_id`, `lat`, `lng`. Returns `{ zone, companies[], sectors[], markets[] }` for the form's cascading pickers. **Companies are merged** — local `mkt_companies` rows first, then any Sales company not already held by name — and each carries `source` and `hasSectors`. A curated row also carries its capability flags `category` (`feed`/`chicks`/`both`), `feed`, `chicks`, `breeder`; a Sales row carries all four as `null`, which the app reads as "unknown" and keeps in every product category. The dealer form's **product-company** and **competitor-company** pickers narrow by those flags, so a company added to `mkt_companies` appears under the matching category. Sectors carry the `companyId` the cascade follows |
| GET | `/dealers` | Query: `q`, `limit` (default 200, max 500). Proxies the whole Sales dealer master, unfiltered. Returns `{ meta: { total, returned, source }, records[] }` with `sourceId` = Sales id |
| GET | `/markets` | Query: `q` (matches `phone` and `address`), `status`, `limit`, `zone_id`, `employee_id` (created_by **or** updated_by). Inlines each record's `attachments[]` |
| POST | `/markets` | Create market (`division_name`, `union_name`, `village_name` + market-intelligence fields supported). **Requires `phone`** (unique) and **`employee_id`** (stored as `created_by_employee_id` + `updated_by_employee_id`, the same attribution parties carry). Optional `zone_id`/`zone_name`, `company_id`/`company_name`, `sector_id`/`sector_name`/`sector_code` |
| GET | `/markets/next-code` | Query: `prefix` (`MRK`). Returns `{ code, prefix, period, sequence }` |
| GET | `/markets/{id}` | Market + inlined `attachments[]` (mirrors `/parties/{id}`); also returns `createdByEmployeeId` |
| PUT | `/markets/{id}` | Update market fields (stamps `updated_by_employee_id`). `phone` is optional on a partial update but must stay unique |
| GET | `/parties` | Query: `employee_id` (created_by **or** owner), `party_type`, `market_id`, `q` (substring over name/trade_name/code/phone/contact_person/owner_name), `status`, `zone_id`. Parent dealer name/phone/address when `parent_party_id` is set. Inlines each record's `attachments[]` |
| POST | `/parties` | Requires `employee_id`, `party_type`, `name`; **requires `phone` for every party type the app creates** (`dealer`, `outlet`, `farm`, `farmer`), unique within its pool ignoring soft-deleted rows; optional `zone_id`/`zone_name`, `company_id`/`company_name`, `sector_id`/`sector_name`/`sector_code`, `gelender`, `customer_type` (`in:dealer,direct_farm,others,all`), `business_type` (`in:chicks,feed,fish,poultry_feed,all,others`), nested `products[]` |
| GET | `/parties/next-code` | Query: `prefix` (`DLR`, `FMR`, `MRK`). Returns `{ code, prefix, period, sequence }` |
| GET | `/parties/{id}` | Party + products + attachments |
| PUT | `/parties/{id}` | Update; optional replace `products[]` |
| GET | `/visits` | Query: `employee_id`, `from`, `to`, `party_id`, `status`, `zone_id`. Inlines each record's `attachments[]` |
| POST | `/visits` | Requires `employee_id`, `party_id`, `visit_date`; optional `zone_id`/`zone_name` (falls back to the party's zone), `sector_id`/`sector_code` (an omitted `sector_code` falls back to the party's), `feed_findings`, `chicks_findings`, `products[]` |
| GET | `/visits/{id}` | Visit detail |
| PUT | `/visits/{id}` | Update fields / products; validates `check_out_at >= check_in_at` |
| POST | `/visits/{id}/check-in` | Sets `check_in_at` (now or request), lat/lng, status `in_progress` |
| POST | `/visits/{id}/check-out` | Sets `check_out_at`, lat/lng, status `completed` (unless cancelled) |
| GET | `/farm-surveys` | Query: `employee_id`, `party_id`, `from`, `to`. Inlines each record's `attachments[]` |
| POST | `/farm-surveys` | Paper farm-visit fields + ratings 1–5 + nested `metrics[]`. Omitting `visit_id` creates a completed `mkt_visits` row (`visit_type=survey`) in the same transaction |
| GET | `/farm-surveys/{id}` | Survey detail (attachments when loaded) |
| GET | `/followups` | Query: `employee_id`, `party_id`, `status`. Inlines each record's `attachments[]` |
| POST | `/followups` | Create; `title` defaults from `action_type` |
| PUT | `/followups/{id}` | Status / `completion_note` / fields; `completed` sets `completed_at` |
| GET | `/attachments` | Query: `attachable_type`, `attachable_id` |
| POST | `/attachments` | Multipart: `attachable_type`, `attachable_id`, `employee_id`, optional `file_type` (default `photo`), `image[]` (or `image` single / legacy `photos[]`); `mimes:jpg,jpeg,png,webp` max 10MB each |
| DELETE | `/attachments/{id}` | Delete file + row |

**Photos travel with the records.** Every index in the table above inlines the same `attachments[]` block the show endpoints return — `id`, `fileType`, `url`, `path`, `mimeType`, `caption` — so the app renders grid covers, row thumbnails and detail strips without a per-row fetch. The key is present (empty) when a record has no photos; records loaded without the relation omit it entirely. Rows are WebP with an absolute `url` baked from `APP_URL` at upload time, and `path` is the durable disk key the app falls back to.

### Phase-1 field highlights

**Markets:** `divisionName`, `unionName`, `villageName` (plus existing district/upazila), `zoneId`/`zoneName`, market-intelligence `feedSharePercent`, `chicksSharePercent`, `productTypes[]`, `feedDealerCount`, `chicksDealerCount`, `broilerFarmCount`, `layerFarmCount`, `colorFarmCount`, `cockFarmCount`, `competitorCompanies[]` (`name` required, `sharePercent` 0–100, `note`), `updatedByEmployeeId`. Markets are editable (`PUT /markets/{id}`); there is no market-visit flow — market records are the market-survey data.

**Parties:** `parentPartyId`, `parentPartyName`, `parentPartyPhone`, `parentPartyAddress`, `existingDealerId`, `ownerName`, `email`, `nidNo`, `tradeLicenseNo`, `businessYears`, `farmType`, `capacity`, `capacityUnitId`, `creditLimit`, `paymentMode`, `leadStatus`, `zoneId`, `zoneName`, `extraData`. Products accept `relationType`, `brandName`, `competitorCompany`, `monthlyQuantity`, `currentStock`, `unitId`, `unitPrice`, `isOurProduct` (legacy `brand` / `stockQty` / `demandQty` still accepted). Filter list with `market_id`, `zone_id`.

**Visits:** `publicId`, `visitNo`, `clientUuid`, `marketId`, `companyId`, `sectorId`, `sectorCode`, `zoneId`, `zoneName`, `visitType` (`regular|survey|order|collection|technical_support|complaint|dealer_opening|other`), `objective`, `findings`, `feedFindings`, `chicksFindings`, `result`, `nextPlan`, `nextVisitDate`, `orderAmount`, `collectionAmount`, `geoVerified`, plus `purpose` / `outcome` / `notes`. When `zone_id` is omitted on create, the visit inherits the party's zone. Products: `observationType`, `brandName`, `competitorCompany`, `quantity`, `demandQuantity`, `stockQuantity` (maps with `observedStock`), `unitId`, `unitPrice`, `amount`, `orderQty`, `price`.

**Farm surveys (farm visit report):** identity/flock `hatchDate`, `receivingDate`, `receivingTime`, `breed`, `docCompany`, `feedCompany`, `farmingYears`, `totalMortality`, `presentMortality`, `mortalityPercent`, `restOfBirds`, `totalBodyWeightKg`, `bagWeightKg`; shed `shedDesign`, `curtainType`, `floorType`, `feederQty`, `drinkerQty`, `avgTemperature`, `spaceNote`; report `comments`, `territory`, `zone`, `dealerPartyId` (FK → `mkt_parties`). Existing quantity, age, feed intake, FCR, production %, avg BW, ratings 1–5, diseases, problems, and notes stay. If `visit_id` is omitted, a survey visit is created (optional `check_in_lat` / `check_in_lng` / `geo_verified`). Metrics: `metricCode` / `metricKey`, `booleanValue`, `dateValue`, `remarks`. Migration: `2026_08_22_120000_add_farm_visit_report_fields_to_mkt_farm_surveys.php`.

**Follow-ups:** `title`, `description`, `completionNote`. Priority: `low|medium|high|urgent` (`normal` → `medium`). Status: `open|in_progress|completed|cancelled` (`done` → `completed`).

### Attachable type whitelist

| Alias | Morph model |
|-------|-------------|
| `party` | `App\Models\Marketing\MktParty` |
| `market` | `App\Models\Marketing\MktMarket` |
| `visit` | `App\Models\Marketing\MktVisit` |
| `survey` | `App\Models\Marketing\MktFarmSurvey` |
| `followup` | `App\Models\Marketing\MktFollowup` |

## Company master sync

`marketing:sync-companies` fills gaps in `mkt_companies` from the Sales master. **Local rows always win** — a company this application already holds is never touched, not even its `synced_at`.

```
php artisan marketing:sync-companies --pretend   # review the conflict list
php artisan marketing:sync-companies --force
```

| Source | Meaning |
|---|---|
| `database/seeders/data/marketing_companies.json` | 93 curated companies, generated from `docs/Bangladesh_Feed_Chicks_Company_Master_List.xlsx`. Upserted by name, `source = 'manual'`. Re-run it after a sheet update — it also drops the cached context list so a re-seed is visible to phones immediately |
| Sales `form-data` | A company is inserted only when its normalised name is **not** already held. Nothing is ever deleted — a Sales row missing locally may be referenced by a `company_id` the app already wrote |

Matching is by **normalised name** (trim, collapse whitespace, lowercase), because ids are assigned independently per system. Punctuation is preserved, so `Ltd` and `Ltd.` stay distinct — matching what the unique index does.

`--pretend` and the command both **name** the protected companies rather than only counting them: "12 kept" does not let anyone check that the right twelve were held.

### From the web UI

**Sync companies** in the profile dropdown, directly above **Sign out**. A plain POST form (the topbar renders outside the page's Livewire root, so `wire:click` has nothing to bind to) posting to `marketing.sync-companies`, gated on the existing `masters.sync` permission. The result returns as a flash banner and the cached context list is dropped so the change is visible immediately.

### Viewing the master

`GET /masters/companies` (`masters.view`) — the read-only Master Data page over `mkt_companies`. It shares the ERP master tab strip and the sidebar entry, and shows what a supervisor needs to judge the list: SL, name, brand/group, category, the three capability flags, whether the row is curated or came from Sales, its active flag, notes, and `synced_at`.

Two things on that page are worth stating plainly rather than leaving to be inferred:

- **Source.** *Curated* (`source = manual`) vs *Sales*. Only Sales rows are ever written by the sync, so the column shows at a glance which rows that command could touch — and it could never overwrite the curated ones.
- **Capabilities.** The source sheet is not boolean: `breeder` reads `Unknown` on 13 rows, `Not verified` on 3, `Historical/Verify` on 1. Those render as `?` in amber, never as a flat `—`, because asserting the company does not breed is the opposite of what the research said. An explicit `No` renders as `—`.

---

## Sector code backfill

`sector_code` — HRM's integer sector code — is written by the app on every new market, party and visit. Rows created before `2026_10_27_000001_add_sector_code_to_mkt_tables` have it `null`, which the reports render as a plain sector name.

```powershell
php artisan marketing:backfill-sector-codes --dry-run   # counts only, writes nothing
php artisan marketing:backfill-sector-codes
```

- Source is the Sales sector list `/context` already reads (`SalesApiClient::companiesAndSectors()`). **Not** `erp_sectors`: that is HRM's mirror, and its ids are a different id space from the Sales `sector_id` the officer's picker posted.
- Markets and parties match on `sector_id` first, then on the normalised `sector_name` (trim, collapse whitespace, lowercase). Visits match on `sector_id` only — `mkt_visits` stores no sector name, so there is nothing to fall back to.
- Only rows with `sector_code IS NULL` are updated, so it is idempotent; re-run it after the Sales master grows. `--dry-run` writes nothing and prints the same per-table counts (by `sector_id`, by sector name, unmatched).
- Refuses to run when the Sales API is disabled or returns no sectors, rather than reporting every row as unmatched.

## Record codes

Added September 30, 2026 — `2026_09_30_100000_marketing_codes_and_phone_uniqueness.php`.

`GET /parties/next-code?prefix=…` and `GET /markets/next-code?prefix=…` hand the mobile forms the code to submit with the record:

```json
{ "success": true, "message": "Code allocated.",
  "data": { "code": "DLR-09260007", "prefix": "DLR",
            "period": "0926", "sequence": 7 } }
```

Format is `{PREFIX}-{MM}{YY}{SEQ}`. `prefix` is validated against a **whitelist** (`DLR`, `FMR`, `MRK`), so the endpoint cannot allocate arbitrary codes. Anything else is a 422 in the same `{ success: false, errors }` envelope the other endpoints use.

- One row per `(prefix, period)` in `mkt_marketing_code_sequences`, so sequences restart every month.
- Allocation happens under `lockForUpdate()`. Without it two officers opening a form in the same second could both read `last_value = 6` and both be handed `7`.
- Unique-constraint races (two callers creating a brand-new period at once) and deadlocks retry up to 5 times.
- **Routes are registered before the `{id}` patterns** so the literal `next-code` segment is not swallowed by an id binding.

> **Verified against Postgres, not just the test suite.** `phpunit.xml` pins the tests to an in-memory SQLite database, which tolerated a malformed composite-key update that Postgres rejects — the first code allocation succeeded and the second returned 500. Check DB-engine-specific SQL against the real database.

## Phone uniqueness

Introduced in `2026_09_30_100000_marketing_codes_and_phone_uniqueness.php`, **re-scoped by party type** in `2026_10_01_110000_scope_mkt_phone_uniqueness_by_party_type.php`.

A party is identified by its phone number, so one number belongs to one record.

| Table | Required | Unique index |
|-------|----------|--------------|
| `mkt_parties.phone` — farm pool | for `party_type` `farm` / `farmer` | `(phone) WHERE phone IS NOT NULL AND deleted_at IS NULL AND party_type IN ('farm','farmer')` |
| `mkt_parties.phone` — dealer pool | for `party_type` `dealer` / `outlet` | `(phone) WHERE phone IS NOT NULL AND deleted_at IS NULL AND party_type IN ('dealer','outlet')` |
| `mkt_markets.phone` | always | `(phone) WHERE phone IS NOT NULL` |

### Why the index is split

`2026_09_30_100000` created a single **global** unique index over `mkt_parties.phone`. That is too strict once a farm phone is required: it would stop a farm and a dealer from sharing a number, which is a legitimate situation — one person can run a farm and trade as a dealer. The global index is dropped and replaced by the two pool-scoped indexes above.

- **Farms are no longer exempt.** The earlier rule ("farms share `mkt_parties` with dealers but are not looked up by number") is reversed: `Rule::requiredIf` now covers `farm` and `farmer` too. The field officer who records a farm has to be able to find it again.
- **`prospect` is in neither pool.** It stays valid in the `party_type` enum and in existing rows, but the mobile forms never create one, so indexing it would only constrain back-filled data.
- **Parties use SoftDeletes**, so both indexes cover live rows only: a deleted party must not keep their number reserved forever. `mkt_markets` has no soft deletes, hence no such clause.
- **`Rule::unique` mirrors the index predicate** via `whereIn('party_type', phonePoolFor($type))`, so the 422 fires for exactly the rows the index would have rejected — not for a farm/dealer share, which is allowed.
- **A partial update falls back to the stored type.** `PUT /parties/{id}` carrying only `phone` has no `party_type` in the body; the controller reads the row's stored `party_type` so the pool is right. Without this, editing a dealer's phone was validated against the farm pool.
- `PUT` ignores the row being edited, so re-saving without changing the phone does not fail against itself.
- Where a pool already holds duplicates the DDL is **skipped** rather than blocking the deploy; the API-level validation still keeps new rows correct. The rollback re-adds the global index only when it can be created — forcing it would fail on exactly the sharing this migration exists to permit.

### Normalisation

A unique index compares **raw strings**, so on its own it does nothing about `01712345678` and `+8801712345678` being the same subscriber. `PhoneNormaliser` (`app/Support/Marketing`) reduces a number to a canonical national form on every save — formatting removed, country code dropped, one trunk `0` restored:

| Input | Stored |
|---|---|
| `01712345678` | `01712345678` |
| `01712-345678` | `01712345678` |
| `+8801712345678` | `01712345678` |
| `008801712345678` | `01712345678` |

- The trunk `0` is re-added on purpose. `1712345678` is the most compact canonical form, but it is not what anyone expects to read back, and the app's detail screens display this column verbatim. Normalising is not a licence to change what the officer typed into a field they will see again.
- Applied on `saving`, not `creating`, so a `PUT` that reformats the number is normalised too. `alt_phone` is untouched — free text, no uniqueness constraint.
- **Both controllers rewrite the submitted value before validating.** The `unique` rule compares the submitted string against the normalised column, so without this a `+880` duplicate passed validation and then tripped the DB index as a **500** instead of a 422.

> **Duplicate detection needs an explicit projection.** Laravel's `exists()` wraps a query-builder query in `select exists(select * from ...)`; a `*` alongside `GROUP BY phone` is a grouping error in Postgres. Select only `phone` in the pre-check.

## App-config endpoint keys

| Key | Method | Path |
|-----|--------|------|
| `marketing.markets` | GET | `/api/v1/mobile/marketing/markets` |
| `marketing.parties` | GET | `/api/v1/mobile/marketing/parties` |
| `marketing.party.create` | POST | `/api/v1/mobile/marketing/parties` |
| `marketing.visits` | GET | `/api/v1/mobile/marketing/visits` |
| `marketing.visit.create` | POST | `/api/v1/mobile/marketing/visits` |
| `marketing.surveys` | GET | `/api/v1/mobile/marketing/farm-surveys` |
| `marketing.survey.create` | POST | `/api/v1/mobile/marketing/farm-surveys` |
| `marketing.followups` | GET | `/api/v1/mobile/marketing/followups` |
| `marketing.followup.create` | POST | `/api/v1/mobile/marketing/followups` |
| `marketing.attachments` | POST | `/api/v1/mobile/marketing/attachments` |

Backend for these keys: `zkteco`.

## WebP policy

- Uploads are converted server-side with PHP GD (`imagewebp`).
- Max dimension **1920** px; quality ~**80**.
- Stored on the `public` disk at `marketing/{type}/{id}/{uuid}.webp`.
- `mkt_attachments` stores `path`, `url` (`Storage::url`), `mime_type=image/webp`, width/height/size, optional `file_type` (default `photo`).
- Served through the `public/storage` symlink when it exists (nginx serves the file first). The symlink is gitignored and the server's GitHub auto-updater deletes it on every apply, so `GET /storage/marketing/{path}` (`routes/web.php`) is a scoped fallback that streams those files straight from the public disk — used only on a miss, for the mobile app and the web alike.
- If GD WebP is unavailable, upload returns **500** with a clear message. Production Docker images install GD with `--with-webp`.

## Web reports

Admin Livewire reports for Farm & Dealer activity (visits, surveys, follow-ups) live under **Reports → Marketing Field** (`/reports/marketing`). See [REPORTS.md](REPORTS.md).

The **Markets** (`/reports/markets`), **Dealers** (`/reports/dealers`) and **Farms** (`/reports/farms`) list pages all carry **Zone** and **employee / owner** filters and read zone / company / sector names straight off the row. The sector cell shows `Name (code)` when `sector_code` is set and the plain name when it is not; the CSV has a matching **Sector code** column beside **Sector**. Markets additionally keep the division / district / upazila geography filters. A row written before `company_name` / `sector_name` existed shows `—` for those two.

All six tables — Farms, Dealers, Markets, Market Visits, Dealer Visits, Farm Visits — carry a **Photos** column: the record's first upload as a rounded thumbnail with a `+n` badge (a paperclip when there are none), and tapping it opens every photo for that row in an overlay (`resources/views/components/reports/photo-cell.blade.php`, fed by `MarketingReportSupport::photos()`; each report query eager-loads `attachments`).

## Models & services

- Models: `app/Models/Marketing/*` (`MktParty`, `MktMarket`, `MktVisit`, …)
- `App\Services\Marketing\WebpImageConverter`
- `App\Services\Marketing\MarketingAttachmentService`
- `App\Services\Marketing\SalesApiClient` — reads the Sales company / sector / dealer masters live

## Tests

```powershell
php artisan test --filter='MobileMarketingApiTest|MastersPagesTest'
```

`MobileMarketingApiTest` covers the CRUD surface, the phone pools (including a farm/dealer number share and soft-delete release), and the org pass-through contract: a party store that posts `company_id` + `company_name` persists both verbatim with no master lookup, and a PUT that omits the org keys leaves the stored values intact.
