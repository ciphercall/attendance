<?php

namespace App\Livewire\Concerns;

use App\Services\AccessControlService;
use Illuminate\Auth\Access\AuthorizationException;

trait InteractsWithAccessControl
{
    protected function accessControl(): AccessControlService
    {
        return app(AccessControlService::class);
    }

    protected function authorizePermission(string $permission): void
    {
        $user = auth()->user();

        if (! $user) {
            throw new AuthorizationException('Unauthenticated.');
        }

        $this->accessControl()->authorize($user, $permission);
    }

    protected function canPermission(string $permission): bool
    {
        $user = auth()->user();

        return $user ? $this->accessControl()->userCan($user, $permission) : false;
    }
}
