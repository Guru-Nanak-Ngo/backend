<?php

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
});
