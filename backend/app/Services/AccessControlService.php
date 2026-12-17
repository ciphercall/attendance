<?php

namespace App\Services;

use App\Models\AttendanceSupervisorAssignment;
use App\Models\User;
use App\Services\Erp\ErpApiClient;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;

class AccessControlService
{
    public function __construct(private ErpApiClient $erpApi) {}

    public function guardName(?User $user = null): string
    {
        $user ??= auth()->user();

        if ($user && auth()->getDefaultDriver() === 'web') {
            return 'web';
        }

        return 'api';
    }

    public function isPrivileged(?User $user = null): bool
    {
        $user ??= auth()->user();

        if (! $user) {
            return false;
        }

        if ($user->is_super_admin || $user->is_admin) {
            return true;
        }

        return $user->hasRole('Super Admin', $this->guardName($user))
            || $user->hasRole('Super Admin', 'api')
            || $user->hasRole('Super Admin', 'web');
    }

    public function userCan(User $user, string $permission): bool
    {
        if ($this->isPrivileged($user)) {
            return true;
        }

        return Gate::forUser($user)->check($permission);
    }

    public function authorize(User $user, string $permission): void
    {
        if (! $this->userCan($user, $permission)) {
            throw new AuthorizationException('This action is unauthorized.');
        }
    }

    /**
     * @return array<int, int>
     */
    public function managedSectorIds(?User $user = null): array
    {
        $user ??= auth()->user();

        if (! $user) {
            return [];
        }

        return $this->erpApi->getManagedSectorIdsForUser($user);
    }

    public function assertSectorExists(int $sectorId, ?string $erpSessionToken = null): void
    {
        if ($this->erpApi->isEnabled() && ! $this->erpApi->sectorExists($sectorId, $erpSessionToken)) {
            throw new AuthorizationException('Invalid sector selected.');
        }
    }

    public function applySectorScope(Builder $query, string $column = 'sector_id', ?User $user = null): Builder
    {
        $user ??= auth()->user();

        if (! $user || $this->isPrivileged($user)) {
            return $query;
        }

        $sectorIds = $this->managedSectorIds($user);

        if ($sectorIds === []) {
            return $query->whereRaw('1 = 0');
        }

        return $query->whereIn($column, $sectorIds);
    }

    public function applyAttendanceRequestScope(Builder $query, ?User $user = null): Builder
    {
        $user ??= auth()->user();

        if (! $user || $this->isPrivileged($user)) {
            return $query;
        }

        $sectorIds = $this->managedSectorIds($user);

        if ($sectorIds === []) {
            return $query->whereRaw('1 = 0');
        }

        $employeeIds = AttendanceSupervisorAssignment::query()
            ->whereIn('sector_id', $sectorIds)
            ->where('is_active', true)
            ->pluck('subordinate_employee_id')
            ->unique()
            ->all();

        return $query->where(function (Builder $scoped) use ($sectorIds, $employeeIds): void {
            $scoped->whereIn('sector_id', $sectorIds);

            if ($employeeIds !== []) {
                $scoped->orWhereIn('employee_id', $employeeIds);
            }
        });
    }

    public function assertSectorAccess(int $sectorId, ?User $user = null, ?string $erpSessionToken = null): void
    {
        $user ??= auth()->user();

        if ($this->erpApi->isEnabled()) {
            $this->assertSectorExists($sectorId, $erpSessionToken);
        }

        if (! $user || $this->isPrivileged($user)) {
            return;
        }

        if (! in_array($sectorId, $this->managedSectorIds($user), true)) {
            throw new AuthorizationException('You do not have access to this sector.');
        }
    }

    /**
     * @return array<int, string>
     */
    public function permissionNamesForUser(User $user): array
    {
        if ($this->isPrivileged($user)) {
            return config('permissions.all', []);
        }

        return $user->getAllPermissions()
            ->pluck('name')
            ->unique()
            ->values()
            ->all();
    }
}
