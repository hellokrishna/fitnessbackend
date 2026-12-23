<?php

use App\Http\Controllers\FinanceController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\TimelineController;
use Illuminate\Support\Facades\Route;

// Refunds, commission statements, reports and the client timeline. Required inside the v1 prefix.
Route::middleware(['auth:sanctum', 'throttle:api'])->group(function () {
    Route::middleware('role:super_admin')->prefix('admin')->group(function () {
        Route::get('finance/commissions', [FinanceController::class, 'adminCommissions']);
        Route::post('finance/commissions/generate', [FinanceController::class, 'generate']);
        Route::get('finance/commissions/{id}/proof', [FinanceController::class, 'settlementProof']);
        Route::post('finance/commissions/{id}/review', [FinanceController::class, 'reviewSettlement']);
        Route::get('reports', [ReportController::class, 'admin']);
        Route::get('reports/export', [ReportController::class, 'adminExport']);
    });

    Route::middleware('role:trainer')->prefix('trainer')->group(function () {
        Route::get('finance/reversals', [FinanceController::class, 'trainerReversals']);
        Route::post('finance/payments/{id}/refund', [FinanceController::class, 'refund']);
        Route::post('finance/invoices/{id}/void', [FinanceController::class, 'void']);
        Route::get('finance/commissions', [FinanceController::class, 'trainerCommissions']);
        Route::post('finance/commissions/{id}/proof', [FinanceController::class, 'submitSettlement']);
        Route::get('reports', [ReportController::class, 'trainer']);
        Route::get('reports/export', [ReportController::class, 'trainerExport']);
        Route::get('clients/{id}/timeline', [TimelineController::class, 'show']);
    });

    Route::middleware('role:client')->prefix('client')->group(function () {
        Route::get('finance/reversals', [FinanceController::class, 'clientReversals']);
        Route::get('reports', [ReportController::class, 'client']);
        Route::get('reports/export', [ReportController::class, 'clientExport']);
    });
});
