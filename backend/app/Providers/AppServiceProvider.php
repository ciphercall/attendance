<?php

namespace App\Providers;

use App\Services\AccessControlService;
use App\Services\ZKTeco\ZktecoDeployStamps;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(AccessControlService::class);
        $this->app->singleton(\App\Services\Erp\ErpApiClient::class);
    }

    public function boot(): void
    {
        if (str_starts_with((string) config('app.url'), 'https://')) {
            URL::forceScheme('https');
        }

        Blade::if('canPermission', function (string $permission): bool {
            $user = auth()->user();

            return $user && app(AccessControlService::class)->userCan($user, $permission);
        });

        View::composer('layouts.app', function ($view): void {
            $stamps = app(ZktecoDeployStamps::class)->snapshot();
            $view->with([
                'backendShaLabel' => $stamps['backend_label'],
                'frontendShaLabel' => $stamps['frontend_label'],
                'deployShaMismatch' => $stamps['mismatch'],
            ]);
        });
    }
}
