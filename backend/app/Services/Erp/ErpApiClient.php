<?php

namespace App\Services\Erp;

use App\Models\User;
use App\Models\UserManagesSector;
use App\Support\SafeCache;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

class ErpApiClient
{
    private const SHIFT_WINDOW_CACHE_SECONDS = 300;

    private const INTERNET_TIME_CACHE_SECONDS = 15;

    private ?string $lastEmployeeSearchSource = null;

    /**
     * Why the last approved-directory fetch came back empty: a network failure
     * or a non-2xx response. Null when the fetch succeeded (or the ERP bridge is
     * disabled). The sync status line surfaces this so a silent 0 is diagnosable
     * from the page instead of the log.
     */
    private ?string $lastDirectoryError = null;

    public function lastDirectoryError(): ?string
    {
        return $this->lastDirectoryError;
    }

    /** @var array<string, Collection<int, array{id: int, name: string, emp_code?: string|null, department?: string|null, designation?: string|null}>> */
    private array $sectorEmployeeListCache = [];

    public function isEnabled(): bool
    {
        return config('erp.enabled') && config('erp.base_url') !== '';
    }

    public function lastEmployeeSearchUsedFallback(): bool
    {
        return $this->lastEmployeeSearchSource === 'legacy';
    }

    public function lastEmployeeSearchSource(): ?string
    {
        return $this->lastEmployeeSearchSource;
    }

    /**
     * Full sector list, including HRM's integer sector code.
     *
     * `sectorCode` is the portable identifier (SCM and Accounts store the same
     * number); `id` is only meaningful inside hrm.
     *
     * @return Collection<int, array{id: int, name: string, isFarm: bool, sectorCode: int|null}>
     */
    public function getSectorList(): Collection
    {
        if (! $this->isEnabled()) {
            return collect();
        }

        return $this->rememberSectorRows('erp.sectors.list', function () {
            $response = $this->safeGet('/api/v1/getsectorlisturl');

            if (! $response || ! $response->successful()) {
                if ($response) {
                    Log::warning('ERP sector list failed', ['status' => $response->status()]);
                }

                return [];
            }

            $payload = $response->json();
            $rows = $payload['data'] ?? $payload ?? [];

            return $this->mapSectorRows($rows, includeCode: true)->values()->all();
        });
    }

    /**
     * Approved sectors, including HRM's integer sector code.
     *
     * @return Collection<int, array{id: int, name: string, isFarm: bool, sectorCode: int|null}>
     */
    public function getApprovedSectors(): Collection
    {
        if (! $this->isEnabled()) {
            return collect();
        }

        return $this->rememberSectorRows('erp.sectors.approved', function () {
            $response = $this->safeGet('/api/v1/allsectors');

            if (! $response || ! $response->successful()) {
                return $this->getSectorList()->values()->all();
            }

            $rows = $response->json('data') ?? $response->json() ?? [];

            return $this->mapSectorRows($rows, includeCode: true)->values()->all();
        });
    }

    /**
     * Approved sectors for a session token, including HRM's integer sector code.
     *
     * @return Collection<int, array{id: int, name: string, isFarm: bool, sectorCode: int|null}>
     */
    public function getApprovedSectorsWithToken(?string $token): Collection
    {
        if (! $this->isEnabled()) {
            return collect();
        }

        $token = is_string($token) ? trim($token) : '';
        if ($token === '') {
            return $this->getApprovedSectors();
        }

        $response = $this->safeGet('/api/v1/allsectors', [], $token);
        if (! $response || ! $response->successful()) {
            return collect();
        }

        $rows = $response->json('data') ?? $response->json() ?? [];

        return $this->mapSectorRows($rows, includeCode: true);
    }

    /**
     * @return Collection<int, array{id: int, name: string, isFarm: bool, sectorCode: int|null}>
     */
    public function getApprovedSectorsWithTokenCached(?string $token): Collection
    {
        if (! $this->isEnabled()) {
            return collect();
        }

        $token = is_string($token) ? trim($token) : '';
        $cacheKey = $token === '' ? 'erp.sectors.public' : 'erp.sectors.token.'.sha1($token);

        $rows = SafeCache::remember(
            $cacheKey,
            config('erp.cache_ttl'),
            fn () => $this->getApprovedSectorsWithToken($token !== '' ? $token : null)->values()->all()
        );

        return collect(is_array($rows) ? $rows : []);
    }

    /**
     * @param  array<int, array{id: int, sector_id?: int|null}>  $lookups
     * @return array<int, array{name: string, designation: string|null, department: string|null}>
     */
    public function lookupEmployeeProfilesByIds(?string $token, array $lookups): array
    {
        if (! $this->isEnabled()) {
            return [];
        }

        $token = is_string($token) ? trim($token) : '';

        $profiles = [];
        $misses = [];

        foreach ($lookups as $lookup) {
            $employeeId = (int) ($lookup['id'] ?? 0);
            if ($employeeId <= 0) {
                continue;
            }

            $cached = SafeCache::get($this->employeeProfileCacheKey($employeeId));
            if (is_array($cached) && isset($cached['name']) && $this->employeeProfileIsComplete($cached)) {
                $profiles[$employeeId] = $cached;

                continue;
            }

            $partial = SafeCache::get($this->employeeProfilePartialCacheKey($employeeId));
            if (is_array($partial) && isset($partial['name']) && trim((string) $partial['name']) !== '') {
                $profiles[$employeeId] = $partial;

                if ($this->employeeProfileIsComplete($partial)) {
                    continue;
                }
            }

            $sectorId = isset($lookup['sector_id']) && is_numeric($lookup['sector_id'])
                ? (int) $lookup['sector_id']
                : null;
            $misses[$employeeId] = $sectorId !== null && $sectorId > 0 ? $sectorId : null;
        }

        if ($misses !== []) {
            $needsFetch = [];
            foreach ($misses as $employeeId => $sectorId) {
                if (isset($profiles[$employeeId]) && trim((string) ($profiles[$employeeId]['name'] ?? '')) !== '') {
                    continue;
                }

                $needsFetch[$employeeId] = $sectorId;
            }

            if ($needsFetch !== []) {
                $this->fetchEmployeeProfilesInParallel($token, $needsFetch, $profiles);
            }

            $stillMissing = array_values(array_diff(array_keys($needsFetch), array_keys($profiles)));
        } else {
            $stillMissing = [];
        }

        if ($stillMissing !== []) {
            $this->fillEmployeeProfilesFromLegacyList($token, $stillMissing, $profiles);
        }

        $this->enrichPartialEmployeeProfiles($token, $lookups, $profiles);

        return $profiles;
    }

    /**
     * @param  array<int, array{pin: int, sector_id?: int|null, name: string}>  $hints
     * @param  array<int, array{name: string, designation: string|null, department: string|null}>  $profiles
     */
    public function enrichEmployeeProfilesByNames(?string $token, array $hints, array &$profiles): void
    {
        $token = is_string($token) ? trim($token) : '';
        if (! $this->isEnabled() || $hints === []) {
            return;
        }

        $bySector = [];
        foreach ($hints as $hint) {
            $pin = (int) ($hint['pin'] ?? 0);
            $sectorId = isset($hint['sector_id']) && is_numeric($hint['sector_id'])
                ? (int) $hint['sector_id']
                : 0;
            $name = trim((string) ($hint['name'] ?? ''));

            if ($pin <= 0 || $sectorId <= 0 || $name === '') {
                continue;
            }

            if (isset($profiles[$pin]) && $this->employeeProfileIsComplete($profiles[$pin])) {
                continue;
            }

            $bySector[$sectorId][] = ['pin' => $pin, 'name' => $name];
        }

        foreach ($bySector as $sectorId => $sectorHints) {
            $index = $this->buildUniqueEmployeeNameIndex(
                $this->getSectorEmployeeListCached($token, (int) $sectorId)
            );

            foreach ($sectorHints as $hint) {
                $employee = $this->findEmployeeByNormalizedName($index, $hint['name']);
                if ($employee === null) {
                    continue;
                }

                $pin = (int) $hint['pin'];
                $profile = $this->mergeEmployeeProfiles(
                    $profiles[$pin] ?? ['name' => $hint['name'], 'designation' => null, 'department' => null],
                    $this->mapEmployeeProfile($employee)
                );
                $this->storeEmployeeProfile($pin, $profile, $profiles);
            }
        }
    }

    /**
     * A single sector by ERP sector id, carrying its portable `sectorCode`.
     *
     * @return array{id: int, name: string, isFarm: bool, sectorCode: int|null}|null
     */
    public function findSector(int $sectorId): ?array
    {
        return $this->getApprovedSectors()->firstWhere('id', $sectorId)
            ?? $this->getSectorList()->firstWhere('id', $sectorId);
    }

    public function sectorExists(int $sectorId, ?string $token = null): bool
    {
        if (! $this->isEnabled()) {
            return $sectorId > 0;
        }

        $token = is_string($token) ? trim($token) : '';
        if ($token !== '') {
            return $this->getApprovedSectorsWithToken($token)->contains('id', $sectorId);
        }

        return $this->getApprovedSectors()->contains('id', $sectorId);
    }

    /**
     * @return Collection<int, array{id: int, name: string, emp_code?: string|null}>
     */
    public function searchEmployees(string $term = '', ?int $sectorId = null, int $limit = 50): Collection
    {
        $serviceToken = (string) config('erp.token');

        return $this->searchEmployeesWithToken(
            $serviceToken !== '' ? $serviceToken : null,
            $term,
            $sectorId,
            $limit
        );
    }

    /**
     * @return Collection<int, array{id: int, name: string, emp_code?: string|null, department?: string|null, designation?: string|null}>
     */
    public function searchEmployeesWithToken(?string $token, string $term = '', ?int $sectorId = null, int $limit = 50): Collection
    {
        $this->lastEmployeeSearchSource = null;

        if (! $this->isEnabled()) {
            return collect();
        }

        $token = is_string($token) ? trim($token) : '';

        if ($sectorId !== null && $sectorId > 0) {
            $searchInfoQuery = array_filter([
                'sector_id' => $sectorId,
                'search' => $term !== '' ? $term : null,
                'limit' => $limit,
            ]);

            $response = $this->safeGet('/api/v1/getEmployeeListSearchinfo', $searchInfoQuery, $token);

            if ($response && $response->successful()) {
                $this->lastEmployeeSearchSource = 'searchinfo';

                return $this->filterEmployeesBySearchTerm(
                    $this->mapEmployeeRows($response->json('data') ?? $response->json() ?? [], preferEmpIdPin: true),
                    $term,
                    $limit
                );
            }
        }

        $query = array_filter([
            'search' => $term !== '' ? $term : null,
            'sectorId' => $sectorId,
            'sector_id' => $sectorId,
            'limit' => $limit,
        ]);

        foreach ([
            '/api/v1/getEmployeeListSearch' => 'search_endpoint',
            '/api/v1/employee/list' => 'contract',
        ] as $path => $source) {
            $response = $this->safeGet($path, $query, $token);

            if ($response && $response->successful()) {
                $this->lastEmployeeSearchSource = $source;

                return $this->filterEmployeesBySearchTerm(
                    $this->mapEmployeeRows($response->json('data') ?? $response->json() ?? []),
                    $term,
                    $limit
                );
            }
        }

        $this->lastEmployeeSearchSource = 'legacy';

        return $this->filterEmployeesBySearchTerm(
            $this->searchEmployeesFromLegacyList($token, $term, $limit),
            $term,
            $limit
        );
    }

    /**
     * @return Collection<int, array{id: int, name: string, emp_code?: string|null, department?: string|null, designation?: string|null}>
     */
    public function employeesForFilter(?string $token, ?int $sectorId, int $limit = 500): Collection
    {
        if (! $this->isEnabled()) {
            return collect();
        }

        $token = is_string($token) ? trim($token) : '';

        $sectorId = ($sectorId !== null && $sectorId > 0) ? (int) $sectorId : null;

        if ($sectorId !== null) {
            return $this->getSectorEmployeeListCached($token, $sectorId)->take($limit);
        }

        return $this->searchEmployeesWithToken($token, '', null, $limit);
    }

    /**
     * @param  Collection<int, array{id: int, name: string, emp_code?: string|null, department?: string|null, designation?: string|null}>  $employees
     * @return Collection<int, string>
     */
    public function distinctMetadataFromEmployees(Collection $employees, string $field): Collection
    {
        if (! in_array($field, ['designation', 'department'], true)) {
            return collect();
        }

        return $employees
            ->pluck($field)
            ->map(fn ($value) => trim((string) $value))
            ->filter(fn (string $value) => $value !== '')
            ->unique()
            ->sort()
            ->values();
    }

    /**
     * @return Collection<int, string>
     */
    public function distinctMetadataValuesFromSearch(
        ?string $token,
        string $term,
        ?int $sectorId,
        string $field,
        int $limit = 50
    ): Collection {
        if (! in_array($field, ['designation', 'department'], true)) {
            return collect();
        }

        $term = trim($term);
        if ($term === '' || mb_strlen($term) < 2) {
            return collect();
        }

        $sectorId = ($sectorId !== null && $sectorId > 0) ? $sectorId : null;
        $needle = strtolower($term);

        return $this->searchEmployeesWithToken($token, $term, $sectorId, 200)
            ->pluck($field)
            ->map(fn ($value) => trim((string) $value))
            ->filter(function (string $value) use ($needle) {
                return $value !== '' && str_contains(strtolower($value), $needle);
            })
            ->unique()
            ->sort()
            ->values()
            ->take($limit);
    }

    public static function parseEmpIdPin(string $empId): int
    {
        $empId = trim($empId);
        if ($empId === '') {
            return 0;
        }

        if (preg_match('/-(\d+)$/', $empId, $matches)) {
            return (int) $matches[1];
        }

        if (ctype_digit($empId)) {
            return (int) $empId;
        }

        if (preg_match('/(\d+)/', $empId, $matches)) {
            return (int) $matches[1];
        }

        return 0;
    }

    public function findEmployeeWithToken(?string $token, int $employeeId, ?int $sectorId = null): ?array
    {
        if ($employeeId <= 0) {
            return null;
        }

        $byId = $this->searchEmployeesWithToken($token, (string) $employeeId, $sectorId, 10)
            ->firstWhere('id', $employeeId);

        if ($byId) {
            return $byId;
        }

        return $this->searchEmployeesWithToken($token, '', $sectorId, 100)
            ->firstWhere('id', $employeeId);
    }

    /**
     * @return array<int, int>
     */
    public function getManagedSectorIdsForUser(?User $user = null): array
    {
        $user ??= auth()->user();

        if (! $user) {
            return [];
        }

        $erpUserId = $user->erp_user_id;

        if ($this->isEnabled() && config('erp.token') && $erpUserId) {
            $response = $this->safeGet("/api/v1/users/{$erpUserId}/managed-sector-ids");

            if ($response && $response->successful()) {
                $ids = $response->json('managed_sector_ids')
                    ?? $response->json('managedSectorIds')
                    ?? [];

                if (is_array($ids)) {
                    return array_values(array_map('intval', $ids));
                }
            }
        }

        return UserManagesSector::query()
            ->where('user_id', $user->id)
            ->pluck('sector_id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    public function sectorName(int $sectorId): string
    {
        $sector = $this->findSector($sectorId);

        return $sector['name'] ?? "Sector #{$sectorId}";
    }

    /**
     * Full approved employee directory from the employee-facility list
     * (`/api/v1/empfacility?status=approved`), the authoritative roster: an
     * employee is on a terminal only while their facility row is approved.
     * Tokenless-capable when HRM whitelists the route.
     *
     * @return Collection<int, array{erp_employee_id: int, emp_id: string|null, name: string, pin: int, sector_id: int|null, department: string|null, designation: string|null}>
     */
    public function fetchApprovedEmployeeDirectory(?string $token = null): Collection
    {
        $this->lastDirectoryError = null;

        if (! $this->isEnabled()) {
            return collect();
        }

        $token = is_string($token) ? trim($token) : '';
        $limit = max(1, min(1000, (int) config('erp.facility_page_limit', 1000)));
        $rows = [];
        $page = 1;

        do {
            $response = $this->safeGet('/api/v1/empfacility', [
                'status' => 'approved',
                'limit' => $limit,
                'page' => $page,
            ], $token !== '' ? $token : null);

            if (! $response) {
                $this->lastDirectoryError = 'HRM unreachable — the mirror was left unchanged';

                break;
            }

            if (! $response->successful()) {
                $this->lastDirectoryError = 'HRM returned HTTP '.$response->status().' for the facility list — the mirror was left unchanged';

                break;
            }

            $data = $response->json('data') ?? [];
            if (! is_array($data) || $data === []) {
                break;
            }

            array_push($rows, ...array_values($data));

            $lastPage = (int) ($response->json('meta.last_page') ?? 0);
            $hasMore = $lastPage > 0
                ? $page < $lastPage
                : count($data) >= $limit;
            $page++;
        } while ($hasMore);

        return collect($rows)->map(function ($row) {
            $erpId = (int) ($row['employeeId'] ?? 0);
            $empId = trim((string) ($row['employeeIdString'] ?? ''));
            $name = trim((string) ($row['employeeName'] ?? ''));

            // employeeName is "First Last (emp-XXXX)"; the device name carries
            // the id itself, so drop that suffix here to avoid it twice.
            if ($empId !== '' && str_ends_with($name, '('.$empId.')')) {
                $name = trim(substr($name, 0, -strlen('('.$empId.')')));
            }

            $pin = $erpId > 0 ? $erpId : self::parseEmpIdPin($empId);
            $sectorId = (int) ($row['sector']['id'] ?? 0);

            return [
                'erp_employee_id' => $erpId,
                'emp_id' => $empId !== '' ? $empId : null,
                'name' => $name !== '' ? $name : 'Unknown',
                'pin' => $pin > 0 ? $pin : $erpId,
                'sector_id' => $sectorId > 0 ? $sectorId : null,
                'department' => $this->nestedName($row['department'] ?? null),
                'designation' => $this->nestedName($row['designation'] ?? null),
            ];
        })->filter(fn (array $row) => $row['erp_employee_id'] > 0)->values();
    }

    private function nestedName(mixed $value): ?string
    {
        $name = is_array($value) ? trim((string) ($value['name'] ?? '')) : trim((string) $value);

        return $name !== '' ? $name : null;
    }

    /**
     * Sector-scoped employee searchinfo with designation/department (uses full ERP timeout).
     *
     * @return Collection<int, array{id: int, name: string, emp_code?: string|null, department?: string|null, designation?: string|null}>
     */
    public function fetchSectorEmployeeSearchInfo(?string $token, int $sectorId): Collection
    {
        if (! $this->isEnabled() || $sectorId <= 0) {
            return collect();
        }

        $token = is_string($token) ? trim($token) : '';
        $response = $this->safeGet('/api/v1/getEmployeeListSearchinfo', [
            'sector_id' => $sectorId,
            'limit' => (int) config('erp.sector_employee_batch_limit', 500),
        ], $token !== '' ? $token : null);

        if (! $response || ! $response->successful()) {
            return collect();
        }

        return $this->mapEmployeeRows($response->json('data') ?? $response->json() ?? [], preferEmpIdPin: true);
    }

    /**
     * @return Collection<int, array{id: int, name: string, emp_code?: string|null}>
     */
    private function searchEmployeesFromLegacyList(string $token, string $term, int $limit): Collection
    {
        $response = $this->safeGet('/api/v1/getemployeelisturl', [], $token);

        if (! $response || ! $response->successful()) {
            $this->lastEmployeeSearchSource = null;

            return collect();
        }

        $rows = $response->json('data') ?? $response->json() ?? [];
        $employees = collect($rows)->map(function ($row) {
            $firstName = trim((string) ($row['first_name'] ?? ''));
            $lastName = trim((string) ($row['last_name'] ?? ''));
            $name = trim($firstName.' '.$lastName);

            $pin = (int) ($row['id'] ?? $row['employeeId'] ?? 0);
            if ($pin <= 0) {
                $pin = self::parseEmpIdPin((string) ($row['emp_id'] ?? $row['emp_code'] ?? ''));
            }

            return [
                'id' => $pin,
                'name' => $name !== '' ? $name : (string) ($row['name'] ?? $row['employeeName'] ?? 'Unknown'),
                'emp_code' => $row['emp_id'] ?? $row['emp_code'] ?? $row['empCode'] ?? null,
            ];
        })->filter(fn ($row) => $row['id'] > 0)->values();

        return $employees;
    }

    /**
     * @param  Collection<int, array{id: int, name: string, emp_code?: string|null, department?: string|null, designation?: string|null}>  $employees
     * @return Collection<int, array{id: int, name: string, emp_code?: string|null, department?: string|null, designation?: string|null}>
     */
    private function filterEmployeesBySearchTerm(Collection $employees, string $term, int $limit): Collection
    {
        if ($term !== '') {
            $employees = $employees
                ->filter(fn (array $row) => $this->employeeMatchesSearchTerm($row, $term))
                ->values();
        }

        return $employees->take($limit)->values();
    }

    /**
     * @param  array{id: int, name: string, emp_code?: string|null, department?: string|null, designation?: string|null}  $row
     */
    private function employeeMatchesSearchTerm(array $row, string $term): bool
    {
        $tokens = preg_split('/\s+/', strtolower(trim($term))) ?: [];

        if ($tokens === []) {
            return true;
        }

        $haystack = strtolower(implode(' ', array_filter([
            $row['name'] ?? '',
            $row['emp_code'] ?? '',
            (string) ($row['id'] ?? ''),
            $row['department'] ?? '',
            $row['designation'] ?? '',
        ])));

        foreach ($tokens as $token) {
            if ($token === '') {
                continue;
            }

            if (! str_contains($haystack, $token)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  callable(): array<int, array<string, mixed>>  $fetcher
     * @return Collection<int, array{id: int, name: string, sectorCode?: int|null}>
     */
    private function rememberSectorRows(string $key, callable $fetcher): Collection
    {
        $cached = SafeCache::get($key);
        if (is_array($cached)) {
            return collect($cached);
        }
        if ($cached !== null) {
            SafeCache::forget($key);
        }

        $rows = SafeCache::remember($key, config('erp.cache_ttl'), function () use ($fetcher) {
            $fetched = $fetcher();

            return is_array($fetched) ? $fetched : [];
        });

        if (! is_array($rows)) {
            SafeCache::forget($key);

            return collect();
        }

        return collect($rows);
    }

    /**
     * Normalise a sector payload into the rows this app consumes.
     *
     * With `$includeCode`, the row carries `sectorCode`: HRM's portable integer
     * sector code, the same number SCM and Accounts store, preferred over `id`
     * because an id only means something inside hrm. It is null when the
     * ERP build in front of us does not send one yet.
     *
     * @param  array<int, mixed>  $rows
     * @return Collection<int, array{id: int, name: string, isFarm: bool, sectorCode?: int|null}>
     */
    private function mapSectorRows(array $rows, bool $includeCode = false): Collection
    {
        return collect($rows)->map(function ($row) use ($includeCode) {
            $mapped = [
                'id' => (int) ($row['id'] ?? $row['sectorId'] ?? 0),
                'name' => (string) ($row['name'] ?? $row['sectorName'] ?? 'Unknown'),
                'isFarm' => (bool) ($row['isFarm'] ?? $row['is_farm'] ?? false),
            ];

            if ($includeCode) {
                $mapped['sectorCode'] = $this->resolveSectorCode($row);
            }

            return $mapped;
        })->filter(fn ($row) => $row['id'] > 0)->values();
    }

    /**
     * HRM's integer sector code, or null when the row does not carry one.
     *
     * `sectorCode` is what the current ERP sends; the snake_case and `code`
     * spellings are accepted so a differently-built ERP response still maps.
     * Non-numeric values (and non-positive codes) become null rather than 0, so
     * "no code" stays distinguishable from a real one.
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

    /**
     * @param  array<int, mixed>  $rows
     * @return Collection<int, array{id: int, name: string, emp_code?: string|null, department?: string|null, designation?: string|null}>
     */
    private function mapEmployeeRows(array $rows, bool $preferEmpIdPin = false): Collection
    {
        return collect($rows)->map(function ($row) use ($preferEmpIdPin) {
            $firstName = trim((string) ($row['first_name'] ?? ''));
            $lastName = trim((string) ($row['last_name'] ?? ''));
            $composedName = trim($firstName.' '.$lastName);
            $name = (string) ($row['name'] ?? $row['employeeName'] ?? '');

            if ($name === '' && $composedName !== '') {
                $name = $composedName;
            }

            if ($name === '') {
                $name = 'Unknown';
            }

            $empCode = (string) ($row['emp_code'] ?? $row['empCode'] ?? $row['employeeCode'] ?? $row['emp_id'] ?? $row['empId'] ?? '');
            $pin = (int) ($row['id'] ?? $row['employeeId'] ?? 0);

            if ($preferEmpIdPin || $pin <= 0) {
                $parsedPin = self::parseEmpIdPin($empCode);
                if ($parsedPin > 0) {
                    $pin = $parsedPin;
                }
            }

            return [
                'id' => $pin,
                'name' => $name,
                'emp_code' => $empCode !== '' ? $empCode : null,
                'department' => $this->resolveEmployeeMetadataField($row, 'department'),
                'designation' => $this->resolveEmployeeMetadataField($row, 'designation'),
            ];
        })->filter(fn ($row) => $row['id'] > 0)->values();
    }

    private function safeGet(string $path, array $query = [], ?string $token = null, ?int $timeout = null): ?Response
    {
        try {
            return $this->request($token, $timeout)->get($path, $query);
        } catch (Throwable $exception) {
            Log::warning('ERP API request failed', [
                'path' => $path,
                'message' => $exception->getMessage(),
            ]);

            return null;
        }
    }

    private function uiTimeout(): int
    {
        return max(1, (int) config('erp.ui_timeout', 5));
    }

    private function negativeCacheTtl(): int
    {
        return max(30, (int) config('erp.negative_cache_ttl', 120));
    }

    protected function request(?string $token = null, ?int $timeout = null)
    {
        $seconds = $timeout ?? (int) config('erp.timeout');
        $request = Http::timeout($seconds)
            ->acceptJson()
            ->baseUrl(config('erp.base_url'));

        $effectiveToken = is_string($token) && trim($token) !== ''
            ? trim($token)
            : (string) config('erp.token');

        if ($effectiveToken !== '') {
            $request = $request->withToken($effectiveToken);
        }

        return $request;
    }

    private function applyTokenToPendingRequest(mixed $request, string $token): mixed
    {
        if (trim($token) !== '') {
            return $request->withToken($token);
        }

        return $request;
    }

    /**
     * @return array{employeeId: int, emp_id: string|null, name: string, designation: string|null, department: string|null, sectorId: int|null}|null
     */
    public function resolveEmployeeProfileByZktecoPin(?string $token, int $pin): ?array
    {
        $resolved = $this->resolveEmployeeProfilesByZktecoPins($token, [$pin]);

        return $resolved[$pin] ?? null;
    }

    /**
     * Batch resolve-pin with negative caching for misses.
     *
     * @param  array<int, int>  $pins
     * @return array<int, array{employeeId: int, emp_id: string|null, name: string, designation: string|null, department: string|null, sectorId: int|null}>
     */
    public function resolveEmployeeProfilesByZktecoPins(
        ?string $token,
        array $pins,
        ?int $timeout = null,
        bool $refetchIncomplete = false,
    ): array {
        if (! $this->isEnabled()) {
            return [];
        }

        $token = is_string($token) ? trim($token) : '';
        $uniquePins = collect($pins)
            ->map(fn ($pin) => (int) $pin)
            ->filter(fn (int $pin) => $pin > 0)
            ->unique()
            ->values()
            ->all();

        if ($uniquePins === []) {
            return [];
        }

        $profiles = [];
        $toFetch = [];

        foreach ($uniquePins as $pin) {
            $cacheKey = $this->zktecoPinProfileCacheKey($pin);
            $cached = SafeCache::get($cacheKey);
            if (is_array($cached) && isset($cached['employeeId'], $cached['name'])) {
                $profiles[$pin] = $cached;
                if (! $refetchIncomplete || $this->resolvePinProfileIsComplete($cached)) {
                    continue;
                }
            }

            if (SafeCache::has($this->zktecoPinMissCacheKey($pin))) {
                continue;
            }

            $toFetch[] = $pin;
        }

        if ($toFetch === []) {
            return $profiles;
        }

        $baseUrl = rtrim((string) config('erp.base_url'), '/');
        $timeout = max(1, $timeout ?? $this->uiTimeout());
        $batchSize = max(1, (int) config('erp.profile_lookup_batch_size', 20));

        foreach (array_chunk($toFetch, $batchSize) as $chunk) {
            try {
                $chunkResponses = Http::pool(function ($pool) use ($chunk, $token, $baseUrl, $timeout) {
                    foreach ($chunk as $pin) {
                        $request = $pool->as((string) $pin)
                            ->acceptJson()
                            ->timeout($timeout);

                        $request = $this->applyTokenToPendingRequest($request, $token);
                        $request->get($baseUrl.'/api/v1/integration/zkteco/resolve-pin/'.$pin);
                    }
                });
            } catch (Throwable $exception) {
                Log::warning('ERP resolve-pin pool failed', [
                    'message' => $exception->getMessage(),
                    'pins' => $chunk,
                ]);

                foreach ($chunk as $pin) {
                    SafeCache::put($this->zktecoPinMissCacheKey($pin), 1, $this->negativeCacheTtl());
                }

                continue;
            }

            foreach ($chunk as $pin) {
                $response = $chunkResponses[(string) $pin] ?? null;

                // Only a genuine 404 / empty profile means "this PIN is not
                // mapped". A 401 (expired token) or 5xx is an ERP failure: do NOT
                // negative-cache it for two minutes, or the UI reports "no
                // employee" for a user that exists.
                if ($response instanceof Response && ! $response->successful()) {
                    $status = $response->status();

                    if (in_array($status, [401, 403, 429], true) || $status >= 500) {
                        Log::warning('ERP resolve-pin failed; not caching as a miss', [
                            'pin' => $pin,
                            'status' => $status,
                        ]);

                        continue;
                    }
                }

                $profile = $this->mapResolvePinResponse($response);
                if ($profile === null) {
                    SafeCache::put($this->zktecoPinMissCacheKey($pin), 1, $this->negativeCacheTtl());

                    continue;
                }

                SafeCache::put($this->zktecoPinProfileCacheKey($pin), $profile, config('erp.cache_ttl'));
                SafeCache::forget($this->zktecoPinMissCacheKey($pin));
                $profiles[$pin] = $profile;
            }
        }

        return $profiles;
    }

    /**
     * HRM shift window for a device PIN: which shift the person works, its grace
     * period and the in/out deadlines relative to HRM's internet clock.
     *
     * Null means "unknown" (ERP disabled, unreachable, PIN unmapped or the ERP
     * answered with a failure envelope) so callers must not infer lateness.
     * Cached per PIN for 5 minutes: a punch burst must not fan out per event.
     *
     * @return array{pin: int, employee_id: int|null, employee_name: string|null, shift: array{id: int|null, name: string|null, start_time: string|null, end_time: string|null, sector_id: int|null}|null, grace_minutes: int, internet_time: string|null, timezone: string|null, window: array{in: array{state: string, deadline: string|null, late_minutes: int, grace_minutes: int}, out: array{state: string, deadline: string|null, late_minutes: int, grace_minutes: int}}}|null
     */
    public function employeeShiftWindow(string $pin): ?array
    {
        $pin = trim($pin);

        if (! $this->isEnabled() || $pin === '') {
            return null;
        }

        $cacheKey = $this->employeeShiftWindowCacheKey($pin);
        $cached = SafeCache::get($cacheKey);
        if (is_array($cached)) {
            return $cached;
        }

        $response = $this->safeGet(
            '/api/v1/integration/employee-shift-window',
            ['pin' => $pin],
            null,
            $this->uiTimeout()
        );

        if (! $response || ! $response->successful()) {
            if ($response) {
                Log::warning('ERP shift window failed', [
                    'pin' => $pin,
                    'status' => $response->status(),
                ]);
            }

            return null;
        }

        $payload = $response->json();
        $window = is_array($payload) ? $this->mapShiftWindowPayload($pin, $payload) : null;
        if ($window === null) {
            return null;
        }

        SafeCache::put($cacheKey, $window, self::SHIFT_WINDOW_CACHE_SECONDS);

        return $window;
    }

    /**
     * Batch form of employeeShiftWindow() for the team-attendance grid: one ERP
     * call for a whole page instead of one PIN lookup per employee. Returns the
     * same per-PIN shape (shift + grace) for ids HRM knows; unknown ids are
     * simply absent so callers fall back to the office-start defaults.
     *
     * @param  array<int>  $pins
     * @return array<int, array{shift: array<string, mixed>|null, grace_minutes: int}>
     */
    public function employeeShiftWindowsBulk(array $pins): array
    {
        $ids = array_values(array_unique(array_filter(
            array_map('intval', $pins),
            fn (int $id) => $id > 0
        )));

        if ($ids === [] || ! $this->isEnabled()) {
            return [];
        }

        $response = $this->safeGet(
            '/api/v1/integration/employee-shift-windows-bulk',
            ['employee_ids' => implode(',', $ids)],
            null,
            $this->timeout()
        );

        if (! $response || ! $response->successful()) {
            if ($response) {
                Log::warning('ERP shift windows bulk failed', [
                    'status' => $response->status(),
                    'count' => count($ids),
                ]);
            }

            return [];
        }

        $payload = $response->json();
        if (! is_array($payload) || empty($payload['success']) || ! is_array($payload['shifts'] ?? null)) {
            return [];
        }

        $grace = max(0, (int) ($payload['grace_minutes'] ?? 0));
        $result = [];
        foreach ($payload['shifts'] as $id => $shift) {
            $id = (int) $id;
            if ($id <= 0) {
                continue;
            }

            $result[$id] = [
                'shift' => is_array($shift) ? $shift : null,
                'grace_minutes' => $grace,
            ];
            SafeCache::put($this->employeeShiftWindowCacheKey((string) $id), [
                'pin' => $id,
                'employee_id' => $id,
                'employee_name' => null,
                'shift' => is_array($shift) ? $shift : null,
                'grace_minutes' => $grace,
                'internet_time' => null,
                'timezone' => null,
                'window' => [],
            ], self::SHIFT_WINDOW_CACHE_SECONDS);
        }

        return $result;
    }

    /**
     * Punch rows the Android app wrote to HRM, keyed by employee and day.
     *
     * ZKTeco keeps its own new_attendance_requests for terminal punches; the app
     * writes to HRM instead, so without this read a mobile check-in is invisible
     * in every ZKTeco surface. Reads are chunked, cached briefly and fail soft:
     * a punch grid must still render when HRM is unreachable.
     *
     * @param  array<int>  $employeeIds
     * @return array<string, array<string, array<string, mixed>>>
     */
    public function fetchMobileAttendanceRequests(
        ?string $token,
        array $employeeIds,
        string $startDate,
        string $endDate,
        ?int $sectorId = null
    ): array {
        if (! $this->isEnabled() || $employeeIds === []) {
            return [];
        }

        $employeeIds = array_values(array_unique(array_map('intval', $employeeIds)));
        sort($employeeIds);

        $cacheKey = $this->mobileAttendanceRequestsCacheKey($employeeIds, $startDate, $endDate, $sectorId);
        $cached = SafeCache::get($cacheKey);
        if (is_array($cached)) {
            return $cached;
        }

        $batchLimit = max(1, (int) config('erp.sector_employee_batch_limit', 500));
        $out = [];
        $failed = false;

        foreach (array_chunk($employeeIds, $batchLimit) as $chunk) {
            $query = [
                'employee_ids' => $chunk,
                'start_date' => $startDate,
                'end_date' => $endDate,
            ];

            if ($sectorId !== null) {
                $query['sector_id'] = $sectorId;
            }

            $response = $this->safeGet(
                '/api/v1/integration/attendance-requests-bulk',
                $query,
                $token,
                $this->timeout()
            );

            if (! $response || ! $response->successful()) {
                $failed = true;
                if ($response) {
                    Log::warning('ERP attendance requests bulk failed', [
                        'status' => $response->status(),
                        'employees' => count($chunk),
                    ]);
                }

                continue;
            }

            $payload = $response->json();
            $byEmployee = is_array($payload) ? ($payload['data']['byEmployee'] ?? []) : [];

            foreach ($byEmployee as $employeeId => $days) {
                if (! is_array($days)) {
                    continue;
                }

                foreach ($days as $day => $row) {
                    if (is_array($row)) {
                        $out[(string) $employeeId][(string) $day] = $row;
                    }
                }
            }
        }

        // Only a fully successful read is cached: a partial answer must not
        // pin an employee's missing punch for the whole TTL.
        if (! $failed) {
            SafeCache::put($cacheKey, $out, (int) config('erp.cache_ttl', 300));
        }

        return $out;
    }

    /**
     * HRM's internet clock, used as the window reference when a terminal stamp
     * looks implausible. Cached for a few seconds only: it is a clock, not data.
     *
     * @return array{internet_time: string|null, source: string|null, healthy: bool|null, timezone: string|null}|null
     */
    public function internetTime(): ?array
    {
        if (! $this->isEnabled()) {
            return null;
        }

        $cacheKey = $this->internetTimeCacheKey();
        $cached = SafeCache::get($cacheKey);
        if (is_array($cached)) {
            return $cached;
        }

        $response = $this->safeGet('/api/v1/time', [], null, $this->uiTimeout());
        if (! $response || ! $response->successful()) {
            return null;
        }

        $payload = $response->json();
        if (! is_array($payload) || empty($payload['success'])) {
            return null;
        }

        $resolved = [
            'internet_time' => $this->stringOrNull($payload['internet_time'] ?? null),
            'source' => $this->stringOrNull($payload['source'] ?? null),
            'healthy' => array_key_exists('healthy', $payload) ? (bool) $payload['healthy'] : null,
            'timezone' => $this->stringOrNull($payload['timezone'] ?? null),
        ];

        SafeCache::put($cacheKey, $resolved, self::INTERNET_TIME_CACHE_SECONDS);

        return $resolved;
    }

    private function employeeShiftWindowCacheKey(string $pin): string
    {
        return 'erp.shift_window.'.$pin;
    }

    private function internetTimeCacheKey(): string
    {
        return 'erp.internet_time';
    }

    /**
     * Cache key for a punch read. The employee list is part of the key because
     * the same range is requested for different sectors on different pages.
     *
     * @param  array<int>  $employeeIds
     */
    private function mobileAttendanceRequestsCacheKey(
        array $employeeIds,
        string $startDate,
        string $endDate,
        ?int $sectorId
    ): string {
        return 'erp.attendance_requests.'
            .md5($startDate.'|'.$endDate.'|'.($sectorId ?? 'all').'|'.implode(',', $employeeIds));
    }

    private function timeout(): int
    {
        return max(1, (int) config('erp.timeout', 15));
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{pin: int, employee_id: int|null, employee_name: string|null, shift: array{id: int|null, name: string|null, start_time: string|null, end_time: string|null, sector_id: int|null}|null, grace_minutes: int, internet_time: string|null, timezone: string|null, window: array{in: array{state: string, deadline: string|null, late_minutes: int, grace_minutes: int}, out: array{state: string, deadline: string|null, late_minutes: int, grace_minutes: int}}}|null
     */
    private function mapShiftWindowPayload(string $pin, array $payload): ?array
    {
        if (empty($payload['success'])) {
            return null;
        }

        $grace = $this->intOrNull($payload['grace_minutes'] ?? null);
        $shift = is_array($payload['shift'] ?? null) ? $payload['shift'] : null;

        return [
            'pin' => (int) ($payload['pin'] ?? $pin),
            'employee_id' => $this->intOrNull($payload['employee_id'] ?? null),
            'employee_name' => $this->stringOrNull($payload['employee_name'] ?? null),
            'shift' => $shift === null ? null : [
                'id' => $this->intOrNull($shift['id'] ?? null),
                'name' => $this->stringOrNull($shift['name'] ?? null),
                'start_time' => $this->stringOrNull($shift['start_time'] ?? null),
                'end_time' => $this->stringOrNull($shift['end_time'] ?? null),
                'sector_id' => $this->intOrNull($shift['sector_id'] ?? null),
            ],
            'grace_minutes' => max(0, $grace ?? 0),
            'internet_time' => $this->stringOrNull($payload['internet_time'] ?? null),
            'timezone' => $this->stringOrNull($payload['timezone'] ?? null),
            'window' => [
                'in' => $this->mapShiftWindowSide($payload['window']['in'] ?? null, $grace),
                'out' => $this->mapShiftWindowSide($payload['window']['out'] ?? null, $grace),
            ],
        ];
    }

    /**
     * @return array{state: string, deadline: string|null, late_minutes: int, grace_minutes: int}
     */
    private function mapShiftWindowSide(mixed $side, ?int $fallbackGrace): array
    {
        $side = is_array($side) ? $side : [];
        $state = strtolower(trim((string) ($side['state'] ?? 'no_shift')));

        return [
            'state' => in_array($state, ['open', 'before', 'late', 'after', 'no_shift'], true) ? $state : 'no_shift',
            'deadline' => $this->stringOrNull($side['deadline'] ?? null),
            'late_minutes' => max(0, $this->intOrNull($side['late_minutes'] ?? null) ?? 0),
            'grace_minutes' => max(0, $this->intOrNull($side['grace_minutes'] ?? null) ?? $fallbackGrace ?? 0),
        ];
    }

    private function stringOrNull(mixed $value): ?string
    {
        if (! is_scalar($value)) {
            return null;
        }

        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }

    private function intOrNull(mixed $value): ?int
    {
        return is_numeric($value) ? (int) $value : null;
    }

    /**
     * Whether the Attendance Requests grid still needs offline enrichment for this PIN.
     */
    public function zktecoPinNeedsEnrichment(int $pin): bool
    {
        if ($pin <= 0) {
            return false;
        }

        if (SafeCache::has($this->zktecoPinMissCacheKey($pin))) {
            return false;
        }

        $pinProfile = SafeCache::get($this->zktecoPinProfileCacheKey($pin));
        if (is_array($pinProfile) && $this->resolvePinProfileIsComplete($pinProfile)) {
            return false;
        }

        $employeeProfile = SafeCache::get($this->employeeProfileCacheKey($pin));
        if (is_array($employeeProfile) && $this->employeeProfileIsComplete($employeeProfile)) {
            return false;
        }

        return true;
    }

    /**
     * Mirror resolve-pin results into employee_profile caches keyed by device PIN (and ERP id).
     *
     * @param  array<int, array{employeeId: int, emp_id: string|null, name: string, designation: string|null, department: string|null, sectorId: int|null}>  $pinProfiles
     * @return int Number of profiles written to employee_profile / partial caches
     */
    public function warmEmployeeProfilesFromZktecoPinResults(array $pinProfiles): int
    {
        $warmed = 0;

        foreach ($pinProfiles as $pin => $resolveProfile) {
            $pin = (int) $pin;
            if ($pin <= 0 || ! is_array($resolveProfile)) {
                continue;
            }

            $profile = [
                'name' => trim((string) ($resolveProfile['name'] ?? '')),
                'designation' => $resolveProfile['designation'] ?? null,
                'department' => $resolveProfile['department'] ?? null,
            ];

            if ($profile['name'] === '') {
                continue;
            }

            $bucket = [];
            $this->storeEmployeeProfile($pin, $profile, $bucket);
            $warmed++;

            $erpEmployeeId = (int) ($resolveProfile['employeeId'] ?? 0);
            if ($erpEmployeeId > 0 && $erpEmployeeId !== $pin) {
                $this->storeEmployeeProfile($erpEmployeeId, $profile, $bucket);
            }
        }

        return $warmed;
    }

    /**
     * @param  array{employeeId?: int, name?: string, designation?: string|null, department?: string|null}  $profile
     */
    private function resolvePinProfileIsComplete(array $profile): bool
    {
        return trim((string) ($profile['name'] ?? '')) !== ''
            && ($profile['designation'] ?? null) !== null
            && ($profile['department'] ?? null) !== null;
    }

    private function zktecoPinProfileCacheKey(int $pin): string
    {
        return 'erp.zkteco_pin_profile.'.$pin;
    }

    private function zktecoPinMissCacheKey(int $pin): string
    {
        return 'erp.zkteco_pin_profile.miss.'.$pin;
    }

    /**
     * @return array{employeeId: int, emp_id: string|null, name: string, designation: string|null, department: string|null, sectorId: int|null}|null
     */
    private function mapResolvePinResponse(mixed $response): ?array
    {
        if (! $response instanceof Response || ! $response->successful()) {
            return null;
        }

        $data = $response->json('data');
        if (! is_array($data)) {
            return null;
        }

        $profile = [
            'employeeId' => (int) ($data['employeeId'] ?? 0),
            'emp_id' => $data['emp_id'] ?? null,
            'name' => trim((string) ($data['name'] ?? '')),
            'designation' => $data['designation'] ?? null,
            'department' => $data['department'] ?? null,
            'sectorId' => isset($data['sectorId']) && is_numeric($data['sectorId']) ? (int) $data['sectorId'] : null,
        ];

        if ($profile['employeeId'] <= 0 || $profile['name'] === '') {
            return null;
        }

        return $profile;
    }

    private function employeeProfileCacheKey(int $employeeId): string
    {
        return 'erp.employee_profile.'.$employeeId;
    }

    private function employeeProfilePartialCacheKey(int $employeeId): string
    {
        return 'erp.employee_profile_partial.'.$employeeId;
    }

    private function partialProfileCacheTtl(): int
    {
        return max(60, (int) config('erp.cache_ttl') / 2);
    }

    /**
     * @param  array{name: string, designation: string|null, department: string|null}  $profile
     */
    private function cacheEmployeeProfile(int $employeeId, array $profile): void
    {
        SafeCache::put($this->employeeProfileCacheKey($employeeId), $profile, config('erp.cache_ttl'));
    }

    /**
     * @return array<int, string>
     */
    private function targetedEmployeeSearchTerms(int $pin): array
    {
        return [
            'emp-'.$pin,
            (string) $pin,
        ];
    }

    /**
     * @param  array{name: string, designation?: string|null, department?: string|null}  $profile
     */
    private function employeeProfileIsComplete(array $profile): bool
    {
        return ($profile['designation'] ?? null) !== null
            && ($profile['department'] ?? null) !== null;
    }

    /**
     * @param  array{name: string, designation: string|null, department: string|null}  $existing
     * @param  array{name: string, designation: string|null, department: string|null}  $incoming
     * @return array{name: string, designation: string|null, department: string|null}
     */
    private function mergeEmployeeProfiles(array $existing, array $incoming): array
    {
        return [
            'name' => $incoming['name'] !== '' ? $incoming['name'] : $existing['name'],
            'designation' => $incoming['designation'] ?? $existing['designation'] ?? null,
            'department' => $incoming['department'] ?? $existing['department'] ?? null,
        ];
    }

    /**
     * @param  array{name: string, designation: string|null, department: string|null}  $profile
     * @param  array<int, array{name: string, designation: string|null, department: string|null}>  $profiles
     */
    private function storeEmployeeProfile(int $employeeId, array $profile, array &$profiles): void
    {
        $profiles[$employeeId] = $profile;

        if ($this->employeeProfileIsComplete($profile)) {
            $this->cacheEmployeeProfile($employeeId, $profile);
            SafeCache::forget($this->employeeProfilePartialCacheKey($employeeId));

            return;
        }

        if (trim((string) ($profile['name'] ?? '')) !== '') {
            SafeCache::put(
                $this->employeeProfilePartialCacheKey($employeeId),
                $profile,
                $this->partialProfileCacheTtl()
            );
        }
    }

    /**
     * @param  array<int, int|null>  $misses
     * @param  array<int, array{name: string, designation: string|null, department: string|null}>  $profiles
     * @return array<int, int|null>
     */
    private function fetchEmployeeProfilesInParallel(string $token, array $misses, array &$profiles): array
    {
        $remaining = $this->fetchEmployeeProfilesBySectorScan($token, $misses, $profiles);

        foreach ([
            fn (int $employeeId): string => 'emp-'.$employeeId,
            fn (int $employeeId): string => (string) $employeeId,
        ] as $searchTermForId) {
            if ($remaining === []) {
                break;
            }

            $remaining = $this->fetchEmployeeProfilesBatch($token, $remaining, $profiles, $searchTermForId);
        }

        return $remaining;
    }

    /**
     * @param  array<int, int|null>  $misses
     * @param  array<int, array{name: string, designation: string|null, department: string|null}>  $profiles
     * @return array<int, int|null>
     */
    private function fetchEmployeeProfilesBatch(
        string $token,
        array $misses,
        array &$profiles,
        callable $searchTermForId
    ): array {
        if ($misses === []) {
            return [];
        }

        $baseUrl = rtrim((string) config('erp.base_url'), '/');
        $timeout = $this->uiTimeout();
        $batchSize = max(1, (int) config('erp.profile_lookup_batch_size', 20));
        $stillMissing = [];
        $responses = [];

        foreach (array_chunk($misses, $batchSize, true) as $chunk) {
            try {
                $chunkResponses = Http::pool(function ($pool) use ($chunk, $token, $baseUrl, $timeout, $searchTermForId) {
                    foreach ($chunk as $employeeId => $sectorId) {
                        $query = [
                            'search' => $searchTermForId($employeeId),
                            'limit' => 10,
                        ];

                        if ($sectorId !== null && $sectorId > 0) {
                            $query['sector_id'] = $sectorId;

                            $request = $pool->as((string) $employeeId)
                                ->acceptJson()
                                ->timeout($timeout);

                            $request = $this->applyTokenToPendingRequest($request, $token);

                            $request->get($baseUrl.'/api/v1/getEmployeeListSearchinfo', $query);

                            continue;
                        }

                        $request = $pool->as((string) $employeeId)
                            ->acceptJson()
                            ->timeout($timeout);

                        $request = $this->applyTokenToPendingRequest($request, $token);

                        $request->get($baseUrl.'/api/v1/getEmployeeListSearch', $query);
                    }
                });

                foreach ($chunkResponses as $employeeId => $response) {
                    $responses[(string) $employeeId] = $response;
                }
            } catch (Throwable $exception) {
                Log::warning('ERP employee profile batch request failed', [
                    'message' => $exception->getMessage(),
                    'batch_size' => count($chunk),
                ]);
            }
        }

        foreach ($misses as $employeeId => $sectorId) {
            if (isset($profiles[$employeeId]) && $this->employeeProfileIsComplete($profiles[$employeeId])) {
                continue;
            }

            $response = $responses[(string) $employeeId] ?? null;
            $employee = $this->parseTargetedEmployeeResponse(
                $response,
                $employeeId,
                $sectorId !== null && $sectorId > 0
            );

            if ($employee === null) {
                $stillMissing[$employeeId] = $sectorId;

                continue;
            }

            $profile = $this->mapEmployeeProfile($employee);
            if (isset($profiles[$employeeId])) {
                $profile = $this->mergeEmployeeProfiles($profiles[$employeeId], $profile);
            }

            $this->storeEmployeeProfile($employeeId, $profile, $profiles);

            if (! $this->employeeProfileIsComplete($profile)) {
                $stillMissing[$employeeId] = $sectorId;
            }
        }

        return $stillMissing;
    }

    /**
     * @param  array<int, int|null>  $misses
     * @param  array<int, array{name: string, designation: string|null, department: string|null}>  $profiles
     * @return array<int, int|null>
     */
    private function fetchEmployeeProfilesBySectorScan(string $token, array $misses, array &$profiles): array
    {
        $stillMissing = [];
        $bySector = [];

        foreach ($misses as $employeeId => $sectorId) {
            if (isset($profiles[$employeeId]) && $this->employeeProfileIsComplete($profiles[$employeeId])) {
                continue;
            }

            if ($sectorId === null || $sectorId <= 0) {
                $stillMissing[$employeeId] = $sectorId;

                continue;
            }

            $bySector[$sectorId][] = $employeeId;
        }

        foreach ($bySector as $sectorId => $employeeIds) {
            $rows = $this->getSectorEmployeeListCached($token, (int) $sectorId);

            if ($rows->isEmpty()) {
                foreach ($employeeIds as $employeeId) {
                    $stillMissing[$employeeId] = $sectorId;
                }

                continue;
            }

            foreach ($employeeIds as $employeeId) {
                $employee = $rows->firstWhere('id', $employeeId);

                if ($employee === null) {
                    $stillMissing[$employeeId] = $sectorId;

                    continue;
                }

                $profile = $this->mapEmployeeProfile($employee);
                if (isset($profiles[$employeeId])) {
                    $profile = $this->mergeEmployeeProfiles($profiles[$employeeId], $profile);
                }

                $this->storeEmployeeProfile($employeeId, $profile, $profiles);

                if (! $this->employeeProfileIsComplete($profile)) {
                    $stillMissing[$employeeId] = $sectorId;
                }
            }
        }

        return $stillMissing;
    }

    /**
     * @param  array<int, array{id: int, sector_id?: int|null}>  $lookups
     * @param  array<int, array{name: string, designation: string|null, department: string|null}>  $profiles
     */
    private function enrichPartialEmployeeProfiles(string $token, array $lookups, array &$profiles): void
    {
        foreach ($lookups as $lookup) {
            $employeeId = (int) ($lookup['id'] ?? 0);
            if ($employeeId <= 0 || ! isset($profiles[$employeeId])) {
                continue;
            }

            // Hot path: do not block the grid on designation/department once a name exists.
            if (trim((string) ($profiles[$employeeId]['name'] ?? '')) !== '') {
                continue;
            }

            if ($this->employeeProfileIsComplete($profiles[$employeeId])) {
                continue;
            }

            $sectorId = isset($lookup['sector_id']) && is_numeric($lookup['sector_id'])
                ? (int) $lookup['sector_id']
                : null;

            if ($sectorId === null || $sectorId <= 0) {
                continue;
            }

            foreach ($this->targetedEmployeeSearchTerms($employeeId) as $searchTerm) {
                $response = $this->safeGet('/api/v1/getEmployeeListSearchinfo', array_filter([
                    'sector_id' => $sectorId,
                    'search' => $searchTerm,
                    'limit' => 10,
                ]), $token, $this->uiTimeout());

                $employee = $this->parseTargetedEmployeeResponse($response, $employeeId, true);

                if ($employee === null) {
                    continue;
                }

                $profile = $this->mergeEmployeeProfiles(
                    $profiles[$employeeId],
                    $this->mapEmployeeProfile($employee)
                );
                $this->storeEmployeeProfile($employeeId, $profile, $profiles);

                if ($this->employeeProfileIsComplete($profile) || trim((string) ($profile['name'] ?? '')) !== '') {
                    break;
                }
            }

            if (trim((string) ($profiles[$employeeId]['name'] ?? '')) === '') {
                $this->tryEnrichProfileByName($token, $employeeId, $sectorId, $profiles);
            }
        }
    }

    /**
     * @param  array<int, int>  $employeeIds
     * @param  array<int, array{name: string, designation: string|null, department: string|null}>  $profiles
     */
    private function fillEmployeeProfilesFromLegacyList(string $token, array $employeeIds, array &$profiles): void
    {
        $needed = collect($employeeIds)->filter(fn ($id) => ! isset($profiles[$id]))->values();
        if ($needed->isEmpty()) {
            return;
        }

        $response = $this->safeGet('/api/v1/getemployeelisturl', [], $token);
        if (! $response || ! $response->successful()) {
            return;
        }

        $employees = $this->mapEmployeeRows($response->json('data') ?? $response->json() ?? [], preferEmpIdPin: true);

        foreach ($employees as $employee) {
            $employeeId = (int) $employee['id'];
            if (! $needed->contains($employeeId)) {
                continue;
            }

            $profile = $this->mapEmployeeProfile($employee);
            $this->storeEmployeeProfile($employeeId, $profile, $profiles);
        }
    }

    private function parseTargetedEmployeeResponse(mixed $response, int $employeeId, bool $preferEmpIdPin): ?array
    {
        if (! $response instanceof Response || ! $response->successful()) {
            return null;
        }

        return $this->mapEmployeeRows($response->json('data') ?? $response->json() ?? [], preferEmpIdPin: $preferEmpIdPin)
            ->firstWhere('id', $employeeId);
    }

    /**
     * @return Collection<int, array{id: int, name: string, emp_code?: string|null, department?: string|null, designation?: string|null}>
     */
    private function getSectorEmployeeListCached(string $token, int $sectorId): Collection
    {
        if ($sectorId <= 0) {
            return collect();
        }

        $memoryKey = ($token === '' ? 'public:' : $token.':').$sectorId;
        if (array_key_exists($memoryKey, $this->sectorEmployeeListCache)) {
            return $this->sectorEmployeeListCache[$memoryKey];
        }

        $redisKey = 'erp.sector_employees.'.($token === '' ? 'public' : sha1($token)).'.'.$sectorId;
        $cached = SafeCache::get($redisKey);
        if (is_array($cached)) {
            $rows = collect($cached);
            $this->sectorEmployeeListCache[$memoryKey] = $rows;

            return $rows;
        }

        $response = $this->safeGet('/api/v1/getEmployeeListSearchinfo', [
            'sector_id' => $sectorId,
            'limit' => (int) config('erp.sector_employee_batch_limit', 500),
        ], $token, $this->uiTimeout());

        if (! $response || ! $response->successful()) {
            SafeCache::put($redisKey, [], $this->negativeCacheTtl());
            $this->sectorEmployeeListCache[$memoryKey] = collect();

            return $this->sectorEmployeeListCache[$memoryKey];
        }

        $rows = $this->mapEmployeeRows($response->json('data') ?? $response->json() ?? [], preferEmpIdPin: true);
        SafeCache::put($redisKey, $rows->values()->all(), config('erp.cache_ttl'));
        $this->sectorEmployeeListCache[$memoryKey] = $rows;

        return $rows;
    }

    /**
     * @param  Collection<int, array{id: int, name: string, emp_code?: string|null, department?: string|null, designation?: string|null}>  $rows
     * @return array<string, array{id: int, name: string, emp_code?: string|null, department?: string|null, designation?: string|null}|false>
     */
    private function buildUniqueEmployeeNameIndex(Collection $rows): array
    {
        $index = [];

        foreach ($rows as $row) {
            $key = $this->normalizeEmployeeName((string) ($row['name'] ?? ''));
            if ($key === '') {
                continue;
            }

            if (array_key_exists($key, $index)) {
                $index[$key] = false;

                continue;
            }

            $index[$key] = $row;
        }

        return $index;
    }

    /**
     * @param  array<string, array{id: int, name: string, emp_code?: string|null, department?: string|null, designation?: string|null}|false>  $index
     * @return array{id: int, name: string, emp_code?: string|null, department?: string|null, designation?: string|null}|null
     */
    private function findEmployeeByNormalizedName(array $index, string $name): ?array
    {
        $key = $this->normalizeEmployeeName($name);
        if ($key === '' || ! array_key_exists($key, $index)) {
            return null;
        }

        $match = $index[$key];

        return $match === false ? null : $match;
    }

    private function normalizeEmployeeName(string $name): string
    {
        $normalized = preg_replace('/\s+/u', ' ', trim($name));

        return $normalized === null ? '' : mb_strtolower($normalized);
    }

    /**
     * @param  array<int, array{name: string, designation: string|null, department: string|null}>  $profiles
     */
    private function tryEnrichProfileByName(string $token, int $employeeId, int $sectorId, array &$profiles): void
    {
        if (! isset($profiles[$employeeId]) || $this->employeeProfileIsComplete($profiles[$employeeId])) {
            return;
        }

        $name = trim((string) ($profiles[$employeeId]['name'] ?? ''));
        if ($name === '') {
            return;
        }

        $employee = $this->findEmployeeByNormalizedName(
            $this->buildUniqueEmployeeNameIndex($this->getSectorEmployeeListCached($token, $sectorId)),
            $name
        );

        if ($employee === null) {
            return;
        }

        $profile = $this->mergeEmployeeProfiles($profiles[$employeeId], $this->mapEmployeeProfile($employee));
        $this->storeEmployeeProfile($employeeId, $profile, $profiles);
    }

    /**
     * @param  array{id: int, name: string, emp_code?: string|null, department?: string|null, designation?: string|null}  $employee
     * @return array{name: string, designation: string|null, department: string|null}
     */
    private function mapEmployeeProfile(array $employee): array
    {
        return [
            'name' => (string) $employee['name'],
            'designation' => $this->resolveEmployeeMetadataField($employee, 'designation'),
            'department' => $this->resolveEmployeeMetadataField($employee, 'department'),
        ];
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function resolveEmployeeMetadataField(array $row, string $field): ?string
    {
        $aliases = $field === 'department'
            ? ['department', 'departmentName', 'department_name']
            : ['designation', 'designationName', 'designation_name'];

        foreach ($aliases as $key) {
            if (! isset($row[$key])) {
                continue;
            }

            $value = trim((string) $row[$key]);
            if ($value !== '') {
                return $value;
            }
        }

        return null;
    }
}
