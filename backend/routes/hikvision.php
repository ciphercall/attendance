<?php

use App\Http\Controllers\Hikvision\HikvisionPushController;
use App\Http\Middleware\EnsureHikvisionAuthenticated;
use Illuminate\Support\Facades\Route;

if (! config('hikvision.enabled', true)) {
    return;
}

$prefix = trim((string) config('hikvision.prefix', 'iot'), '/');

Route::get($prefix.'/health', static function () {
    return response()->json([
        'status' => 'ok',
        'hikvision_push' => (bool) config('hikvision.enabled', true),
    ]);
})->name('hikvision.push.health');

$base = $prefix.'/{devid}/global/0-global/model/service/operate/PUSH';

Route::prefix($base)
    ->where(['devid' => '[A-Za-z0-9_.\-]{1,128}'])
    ->group(function (): void {
        Route::post('AuthInfo', [HikvisionPushController::class, 'authInfo'])
            ->name('hikvision.push.auth-info');

        Route::post('Login', [HikvisionPushController::class, 'login'])
            ->name('hikvision.push.login');

        Route::middleware(EnsureHikvisionAuthenticated::class)->group(function (): void {
            Route::post('CommandRequest', [HikvisionPushController::class, 'commandRequest'])
                ->name('hikvision.push.command-request');

            Route::post('CommandResult', [HikvisionPushController::class, 'commandResult'])
                ->name('hikvision.push.command-result');

            Route::post('Event', [HikvisionPushController::class, 'event'])
                ->name('hikvision.push.event');

            Route::post('Logout', [HikvisionPushController::class, 'logout'])
                ->name('hikvision.push.logout');

            Route::post('UpgradeData', [HikvisionPushController::class, 'upgradeData'])
                ->name('hikvision.push.upgrade-data');

            Route::post('UpgradeStatus', [HikvisionPushController::class, 'upgradeStatus'])
                ->name('hikvision.push.upgrade-status');
        });
    });

Route::prefix($base)
    ->where(['devid' => '[A-Za-z0-9_.\-]{1,128}'])
    ->group(function (): void {
        Route::any('{operation}', [HikvisionPushController::class, 'unknownOperation'])
            ->where('operation', '.*')
            ->middleware('throttle:60,1')
            ->name('hikvision.push.unknown');
    });
