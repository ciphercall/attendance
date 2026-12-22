<?php

namespace App\Pcns;

use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Who may see what. The hub never decides access: it only fans out to the
 * recipients this project resolves, and every deep link is re-checked here on
 * click. This app is single-company (one `company_ref`), so company scoping is
 * degenerate and the real scope is the local sector list
 * (`user_manages_sectors`), the same one `AccessControlService` uses.
 */
final class Access
{
    public static function active($u): bool
    {
        return $u && (bool) ($u->status ?? false) && empty($u->deleted_at);
    }

    public static function isSuperAdmin($u): bool
    {
        return (bool) ($u->is_super_admin ?? false);
    }

    /**
     * `is_admin` is a broad operator flag. It never grants `notification.manage`
     * — editing the notification rules is limited to super admins and to roles
     * that were explicitly given the permission.
     */
    public static function isAdmin($u): bool
    {
        return self::isSuperAdmin($u) || (bool) ($u->is_admin ?? false);
    }

    public static function allows($u, string $permission): bool
    {
        if (! self::active($u)) {
            return false;
        }

        if (self::isSuperAdmin($u)) {
            return true;
        }

        if (self::isAdmin($u) && $permission !== 'notification.manage') {
            return true;
        }

        try {
            return (bool) $u->hasPermissionTo($permission);
        } catch (\Throwable) {
            // Unknown permission for this guard: deny rather than blow up the
            // bell/inbox for a user who simply has no such grant.
            return false;
        }
    }

    /**
     * @return Collection<int, array{id: string, name: string}>
     */
    public static function companies($u): Collection
    {
        return collect([[
            'id' => (string) config('pcns.company_ref', '1'),
            'name' => (string) config('app.name'),
        ]]);
    }

    /**
     * @return array<int, int>
     */
    public static function managedSectorIds($u): array
    {
        if (! $u || ! Schema::hasTable('user_manages_sectors')) {
            return [];
        }

        return DB::table('user_manages_sectors')
            ->where('user_id', $u->id)
            ->pluck('sector_id')
            ->map(static fn ($id) => (int) $id)
            ->all();
    }

    /**
     * @return array<int, int>
     */
    public static function userIdsManagingSector(int $sectorId): array
    {
        if (! Schema::hasTable('user_manages_sectors')) {
            return [];
        }

        return DB::table('user_manages_sectors')
            ->where('sector_id', $sectorId)
            ->pluck('user_id')
            ->map(static fn ($id) => (int) $id)
            ->all();
    }

    /**
     * Users holding a permission directly or through a role. Guard agnostic on
     * purpose: the same grant is seeded for the `web` and `api` guards and the
     * scheduler resolves recipients with no guard context at all.
     *
     * @return array<int, int>
     */
    public static function userIdsWithPermission(string $permission): array
    {
        if ($permission === '') {
            return [];
        }
        $type = (new User)->getMorphClass();

        $direct = DB::table('model_has_permissions as mp')
            ->join('permissions as p', 'p.id', '=', 'mp.permission_id')
            ->where('mp.model_type', $type)
            ->where('p.name', $permission)
            ->select('mp.model_id');

        $viaRole = DB::table('model_has_roles as mr')
            ->join('role_has_permissions as rp', 'rp.role_id', '=', 'mr.role_id')
            ->join('permissions as p', 'p.id', '=', 'rp.permission_id')
            ->where('mr.model_type', $type)
            ->where('p.name', $permission)
            ->select('mr.model_id');

        return $direct->pluck('model_id')
            ->merge($viaRole->pluck('model_id'))
            ->map(static fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();
    }

    /**
     * Can this user open the record behind a route? The permission mirrors the
     * page's own route guard (`attendance.devices.view` /
     * `attendance.employee_details.view`) so a recipient can always open what
     * they were notified about, and the sector scope matches the page query.
     */
    public static function canView($user, string $routeKey, $record): bool
    {
        if (! self::active($user) || ! $record) {
            return false;
        }

        $permissions = match ($routeKey) {
            Events::deviceRoute() => ['attendance.devices.view'],
            Events::employeeRoute() => ['attendance.employee_details.view'],
            default => [],
        };

        if ($permissions) {
            $allowed = false;
            foreach ($permissions as $permission) {
                if (self::allows($user, $permission)) {
                    $allowed = true;
                    break;
                }
            }
            if (! $allowed) {
                return false;
            }
        }

        if (self::isAdmin($user)) {
            return true;
        }

        $sectorId = $record->sector_id ?? null;
        if (! $sectorId) {
            return false;
        }

        return in_array((int) $sectorId, self::managedSectorIds($user), true);
    }

    public static function resolve($rule, string $eventKey, $record): Collection
    {
        $def = Events::get($eventKey);
        $targets = DB::table('pcns_rule_recipients')->where('rule_id', $rule->id)->get();
        $approverPermission = $def['approver_permission'] ?? null;

        $userIds = $targets->where('kind', 'user')->pluck('ref')->filter()->map(static fn ($id) => (int) $id)->all();
        $roleIds = $targets->where('kind', 'role')->pluck('ref')->filter()->map(static fn ($id) => (int) $id)->all();
        $approverIds = $targets->contains('kind', 'approver')
            ? self::userIdsWithPermission((string) $approverPermission)
            : [];

        $query = User::query()->where('status', true);

        $query->where(function ($q) use ($userIds, $roleIds, $approverIds, $targets) {
            $q->whereIn('id', $userIds);

            if ($roleIds !== []) {
                $q->orWhereHas('roles', static fn ($roles) => $roles->whereIn('roles.id', $roleIds));
            }

            if ($targets->contains('kind', 'approver')) {
                $q->orWhere('is_super_admin', true)->orWhere('is_admin', true);
                if ($approverIds !== []) {
                    $q->orWhereIn('id', $approverIds);
                }
            }

            if ($targets->contains('kind', 'requester')) {
                $requesterId = $record->requester_id ?? null;
                if ($requesterId) {
                    $q->orWhere('id', (int) $requesterId);
                }
            }
        });

        if ($rule->sector_id) {
            $query->whereIn('id', self::userIdsManagingSector((int) $rule->sector_id) ?: [0]);
        }

        return $query->orderBy('id')
            ->get()
            ->filter(static fn ($u) => self::canView($u, $def['route_key'] ?? '', $record))
            ->values();
    }

    public static function lookupLists($u, array $companyIds): array
    {
        $roles = DB::table('roles')
            ->where('guard_name', 'web')
            ->orderBy('name')
            ->get(['id', 'name']);

        $users = User::query()
            ->where('status', true)
            ->orderBy('name')
            ->get(['id', 'name']);

        $sectors = Schema::hasTable('erp_sectors')
            ? DB::table('erp_sectors')->orderBy('name')->get(['id', 'name', 'sector_code'])
            : collect();

        return ['roles' => $roles, 'users' => $users, 'sectors' => $sectors];
    }

    public static function catalogUsers(): array
    {
        return DB::table('users')
            ->get(['id', 'name', 'status'])
            ->map(static fn ($u) => [
                'id' => (int) $u->id,
                'name' => mb_substr((string) ($u->name ?? ('User '.$u->id)), 0, 150),
                'active' => self::active($u),
            ])
            ->all();
    }

    public static function catalogCompanies(): array
    {
        return [[
            'local_company_id' => (string) config('pcns.company_ref', '1'),
            'name' => mb_substr((string) config('app.name'), 0, 150),
        ]];
    }
}
