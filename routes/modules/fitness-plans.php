<?php

use App\Http\Controllers\FitnessPlanController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'throttle:api'])->group(function () {
    Route::get('fitness-plans/library', [FitnessPlanController::class, 'library'])->middleware('role:client,trainer,super_admin');
    Route::middleware('role:client')->prefix('client/fitness-plans')->group(function () {
        Route::get('/', [FitnessPlanController::class, 'catalog']);
        Route::get('qr', [FitnessPlanController::class, 'qr']);
        Route::post('{id}/buy', [FitnessPlanController::class, 'buy']);
        Route::get('mine/{id}', [FitnessPlanController::class, 'detail']);
        Route::post('mine/{id}', [FitnessPlanController::class, 'customize']);
        Route::post('mine/{id}/activate', [FitnessPlanController::class, 'activate']);
    });
    foreach (['admin' => 'super_admin', 'trainer' => 'trainer'] as $prefix => $role) {
        Route::middleware("role:$role")->prefix("$prefix/fitness-plans")->group(function () {
            Route::get('/', [FitnessPlanController::class, 'management']);
            Route::post('listings/{id?}', [FitnessPlanController::class, 'save']);
            Route::get('listings/{id}', [FitnessPlanController::class, 'manageDetail']);
            Route::post('listings/{id}/status', [FitnessPlanController::class, 'listingAction']);
        });
    }
    Route::middleware('role:super_admin')->prefix('admin/fitness-plans')->group(function () {
        Route::post('settings', [FitnessPlanController::class, 'settings']);
        Route::get('payments/{id}/proof', [FitnessPlanController::class, 'proof']);
        Route::post('payments/{id}/review', [FitnessPlanController::class, 'review']);
    });
});
