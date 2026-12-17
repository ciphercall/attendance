<?php

use App\Http\Controllers\ZKTeco\AdmsController;
use App\Http\Middleware\LogAdmsResponse;
use Illuminate\Support\Facades\Route;

Route::prefix('iclock')->middleware(LogAdmsResponse::class)->group(function () {
    Route::any('/cdata', [AdmsController::class, 'cdata']);
    Route::any('/registry', [AdmsController::class, 'registry']);
    Route::any('/push', [AdmsController::class, 'push']);
    Route::any('/ping', [AdmsController::class, 'ping']);
    Route::any('/getrequest', [AdmsController::class, 'getRequest']);
    Route::any('/getreq', [AdmsController::class, 'getRequest']);
    Route::any('/service/control', [AdmsController::class, 'serviceControl']);
    Route::any('/devicecmd', [AdmsController::class, 'deviceCmd']);
    Route::any('/querydata', [AdmsController::class, 'queryData']);
    Route::any('/fdata', [AdmsController::class, 'fdata']);
    Route::any('/exchange', [AdmsController::class, 'exchange']);
    Route::any('/{any}', [AdmsController::class, 'fallback'])->where('any', '.*');
});
