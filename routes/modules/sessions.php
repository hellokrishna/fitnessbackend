<?php

use App\Http\Controllers\Coaching\SessionController;
use Illuminate\Support\Facades\Route;

// Required inside the /v1 group.
Route::middleware(['auth:sanctum', 'throttle:api'])->group(function () {
    Route::post('client/workouts/{id}/start', [SessionController::class, 'start'])->middleware('role:client');
    Route::get('trainer/clients/{id}/log', [SessionController::class, 'clientLog'])->middleware('role:trainer');
    Route::put('trainer/workouts/{id}/sets/{exercise}/{set}', [SessionController::class, 'trainerLogSet'])->whereNumber(['exercise', 'set'])->middleware('role:trainer');
    Route::post('trainer/workouts/{id}/finish', [SessionController::class, 'trainerFinish'])->middleware('role:trainer');

    Route::middleware('role:trainer,client')->group(function () {
        Route::get('workouts/{id}/posts', [SessionController::class, 'index']);
        Route::post('workouts/{id}/posts', [SessionController::class, 'store']);
        Route::get('workout-posts/{id}/file', [SessionController::class, 'file']);
        Route::delete('workout-posts/{id}', [SessionController::class, 'destroy']);
    });
});
