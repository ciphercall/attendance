<?php

namespace App\Http\Controllers\Concerns;

use App\Services\AccessControlService;
use Illuminate\Auth\Access\AuthorizationException;

trait AuthorizesApiAccess
{
    protected function accessControl(): AccessControlService
    {
        return app(AccessControlService::class);
    }

    protected function authorizeApi(string $permission): void
    {
        $user = auth('api')->user() ?? auth()->user();

        if (! $user) {
            throw new AuthorizationException('Unauthenticated.');
        }

        $this->accessControl()->authorize($user, $permission);
    }
}
