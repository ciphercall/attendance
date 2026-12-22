<?php

use App\Pcns\Controller;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| PCNS endpoints
|--------------------------------------------------------------------------
| Mounted inside the `auth` (web session) group in routes/web.php, so the
| browser's own session is the identity: no token ever identifies the user.
| POST/PATCH are CSRF protected like any other web route, which is why the
| frontend sends `X-CSRF-TOKEN` and `Accept: application/json` on every call.
*/

Route::prefix('pcns')->group(function () {
    Route::get('context', [Controller::class, 'context'])->name('pcns.context');
    Route::get('socket-token', [Controller::class, 'socket'])->name('pcns.socket-token');
    Route::post('socket-authorize', [Controller::class, 'authorizeSocket'])->name('pcns.socket-authorize');

    Route::get('inbox/{action?}', [Controller::class, 'inbox'])
        ->where('action', 'unread-count|resolve')
        ->name('pcns.inbox');
    Route::patch('inbox/{action}', [Controller::class, 'inbox'])->where('action', '[0-9]+/read');
    Route::post('inbox/read-all', [Controller::class, 'inbox'])->name('pcns.inbox.read-all');

    Route::get('rules', [Controller::class, 'rules'])->name('pcns.rules');
    Route::post('rules', [Controller::class, 'save'])->name('pcns.rules.store');
    Route::patch('rules/{id}', [Controller::class, 'save'])->whereNumber('id')->name('pcns.rules.update');
    Route::post('rules/{id}/preview', [Controller::class, 'preview'])->whereNumber('id')->name('pcns.rules.preview');
});
