<?php

use App\Http\Controllers\Api\V1\Auth\AuthController;
use App\Http\Responses\ApiResponse;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API v1
|--------------------------------------------------------------------------
| Every route is served under /api/v1 and returns the ApiResponse envelope.
| See docs/README.md for conventions.
*/
Route::prefix('v1')->name('api.v1.')->group(function (): void {
    Route::get('status', fn () => ApiResponse::success([
        'name' => config('app.name'),
        'version' => 'v1',
        'time' => now()->toIso8601String(),
    ]))->name('status');

    Route::post('auth/login', [AuthController::class, 'login'])
        ->middleware('throttle:login')
        ->name('auth.login');

    Route::middleware(['auth:sanctum', 'throttle:api'])->group(function (): void {
        Route::prefix('auth')->name('auth.')->controller(AuthController::class)->group(function (): void {
            Route::get('me', 'me')->name('me');
            Route::post('logout', 'logout')->name('logout');
            Route::post('logout-all', 'logoutAll')->name('logout-all');
            Route::post('change-password', 'changePassword')->name('change-password');
        });
    });
});
