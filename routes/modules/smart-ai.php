<?php

// Required inside the 'v1' prefix group by routes/api.php.

use App\Http\Controllers\SmartAiController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'throttle:api'])->group(function () {
    Route::middleware('role:client')->prefix('client/smart-ai')->group(function () {
        Route::get('/', [SmartAiController::class, 'show']);
        Route::get('qr', [SmartAiController::class, 'qr']);
        Route::post('subscribe', [SmartAiController::class, 'subscribe']);
        Route::post('ask', [SmartAiController::class, 'ask'])->middleware('throttle:10,1,smart-ai');
        Route::post('schedule', [SmartAiController::class, 'schedule'])->middleware('throttle:10,1,smart-ai');
        Route::post('schedule/{id}/approve', [SmartAiController::class, 'approveSchedule']);
        Route::post('meal-plan', [SmartAiController::class, 'mealPlan'])->middleware('throttle:10,1,smart-ai');
        Route::post('meal-plan/{id}/approve', [SmartAiController::class, 'approveMealPlan']);
        Route::post('food', [SmartAiController::class, 'food'])->middleware('throttle:10,1,smart-ai-food');
        Route::post('food/{id}/approve', [SmartAiController::class, 'saveFood']);
        Route::post('food/{id}/reject', [SmartAiController::class, 'remove']);
        Route::delete('notes/{id}', [SmartAiController::class, 'remove']);
    });

    Route::middleware('role:super_admin')->prefix('admin/smart-ai')->group(function () {
        Route::get('/', [SmartAiController::class, 'admin']);
        Route::post('settings', [SmartAiController::class, 'saveSettings']);
        Route::get('{id}/proof', [SmartAiController::class, 'proof']);
        Route::post('{id}/review', [SmartAiController::class, 'review']);
    });
});
