<?php

// Required inside the 'v1' prefix group by routes/api.php.

use App\Http\Controllers\AiAdminController;
use App\Http\Controllers\AiController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'throttle:api'])->group(function () {
    Route::middleware('role:trainer')->prefix('trainer/ai')->group(function () {
        Route::get('/', [AiController::class, 'overview']);
        Route::get('fallback/alerts', [AiController::class, 'alertRules']);
        Route::get('fallback/metrics', [AiController::class, 'metrics']);
        Route::get('fallback/equipment', [AiController::class, 'equipmentMatch']);
        Route::post('requests', [AiController::class, 'submit'])->middleware('throttle:20,1,ai');
        Route::get('requests/{id}', [AiController::class, 'show']);
        Route::post('requests/{id}/approve', [AiController::class, 'approve']);
        Route::post('requests/{id}/reject', [AiController::class, 'reject']);
        Route::post('requests/{id}/cancel', [AiController::class, 'cancel']);
    });

    Route::middleware('role:client')->prefix('client/ai')->group(function () {
        Route::get('/', [AiController::class, 'clientOverview']);
        Route::post('consent', [AiController::class, 'consent']);
        Route::post('food', [AiController::class, 'food'])->middleware('throttle:10,1,ai-food');
        Route::post('food/{id}/approve', [AiController::class, 'approve']);
        Route::post('food/{id}/reject', [AiController::class, 'reject']);
    });

    Route::middleware('role:super_admin')->prefix('admin/ai')->group(function () {
        Route::get('usage', [AiAdminController::class, 'usage']);
        Route::post('quotas', [AiAdminController::class, 'quota']);
    });
});
