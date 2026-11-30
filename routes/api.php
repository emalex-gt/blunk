<?php

use App\Http\Controllers\Api\FuelCustomerController;
use App\Http\Controllers\Api\FuelMobileController;
use App\Http\Controllers\Api\FuelTerminalController;
use Illuminate\Support\Facades\Route;

// Laravel ->withRouting(api:...) adds the /api prefix automatically.
Route::prefix('fuel/v1')->group(function (): void {
    Route::post('/auth/token', [FuelMobileController::class, 'login'])
        ->middleware('throttle:5,1');

    Route::middleware(['auth:sanctum', 'throttle:60,1'])->group(function (): void {
        Route::post('/auth/logout', [FuelMobileController::class, 'logout']);
        Route::get('/bootstrap', [FuelMobileController::class, 'bootstrap']);
        Route::get('/customers/search', [FuelCustomerController::class, 'search']);
        Route::post('/customers/tax-lookup', [FuelCustomerController::class, 'taxLookup'])->middleware('throttle:10,1,fuel-tax-lookup:');
        Route::post('/terminals/pair', [FuelTerminalController::class, 'pair'])->middleware('throttle:5,1,fuel-terminal-pair:');
        Route::post('/terminals/refresh', [FuelTerminalController::class, 'refresh'])->middleware('throttle:15,1,fuel-terminal-refresh:');
        Route::get('/terminals/current', [FuelTerminalController::class, 'current']);
        Route::get('/pumps', [FuelMobileController::class, 'pumps']);
        Route::get('/pumps/{pump}/dispenses', [FuelMobileController::class, 'pumpDispenses']);
        Route::get('/dispenses', [FuelMobileController::class, 'index']);
        Route::post('/dispenses/manual', [FuelMobileController::class, 'storeManual']);
        Route::post('/dispenses/automatic', [FuelMobileController::class, 'storeAutomatic']);
    });
});
