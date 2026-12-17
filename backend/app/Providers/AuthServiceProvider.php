<?php

namespace App\Providers;

use Illuminate\Foundation\Support\Providers\AuthServiceProvider as ServiceProvider;
use Illuminate\Support\Facades\Gate;

class AuthServiceProvider extends ServiceProvider
{
    protected $policies = [];

    public function boot(): void
    {
        $this->registerPolicies();

        Gate::before(function ($user, $ability) {
            if ($user->is_super_admin || $user->is_admin) {
                return true;
            }

            if ($user->hasRole('Super Admin', 'web') || $user->hasRole('Super Admin', 'api')) {
                return true;
            }

            return null;
        });
    }
}
