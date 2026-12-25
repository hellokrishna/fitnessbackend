<?php

use App\Http\Controllers\Coaching\SessionController;
use App\Http\Controllers\Coaching\TrainingController;
use App\Http\Controllers\PersonalRoutineController;
use App\Http\Controllers\PersonalTrainingController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'throttle:api', 'role:client'])->prefix('client/personal')->group(function () {
    Route::post('workouts/{id}/timer', [SessionController::class, 'timer']);
    Route::get('overview', [PersonalRoutineController::class, 'overview']);
    Route::get('routines', [PersonalRoutineController::class, 'index']);
    Route::post('routines', [PersonalRoutineController::class, 'store']);
    Route::post('routines/{id}/schedule', [PersonalRoutineController::class, 'schedule']);
    Route::delete('routines/{id}', [PersonalRoutineController::class, 'archive']);
    Route::match(['get', 'post'], 'reminders', [PersonalRoutineController::class, 'reminderSettings']);
    Route::post('workouts/{id}/reminder', [PersonalRoutineController::class, 'workoutReminder']);
    Route::get('activity', [PersonalRoutineController::class, 'activity']);
    Route::get('library', [PersonalTrainingController::class, 'library']);
    Route::get('analytics', [TrainingController::class, 'personalAnalytics']);
    Route::get('calendar', [PersonalTrainingController::class, 'calendar']);
    Route::post('workouts', [PersonalTrainingController::class, 'create']);
    Route::post('workouts/{id}', [PersonalTrainingController::class, 'update']);
    Route::post('meals', [PersonalTrainingController::class, 'meal']);
    Route::post('meals/{id}/log', [PersonalTrainingController::class, 'logMeal']);
    Route::delete('meals/{id}', [PersonalTrainingController::class, 'removeMeal']);
});

