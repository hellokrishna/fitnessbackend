<?php

use App\Http\Controllers\Coaching\CatalogController;
use App\Http\Controllers\Coaching\ExerciseGuideController;
use App\Http\Controllers\Coaching\GuidanceController;
use App\Http\Controllers\Coaching\HabitController;
use App\Http\Controllers\Coaching\HealthController;
use App\Http\Controllers\Coaching\MachineController;
use App\Http\Controllers\Coaching\PhotoController;
use App\Http\Controllers\Coaching\ScheduleController;
use App\Http\Controllers\Coaching\TrainingController;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful;

// Required inside the /v1 group.
// No rate limit or session: one picker screen loads dozens of pictures.
Route::get('public/catalog/{type}/{id}', [CatalogController::class, 'image'])->whereIn('type', ['exercises', 'machines', 'foods'])
    ->withoutMiddleware(EnsureFrontendRequestsAreStateful::class);

Route::middleware(['auth:sanctum', 'throttle:api'])->group(function () {
    Route::middleware('role:super_admin')->prefix('admin')->group(function () {
        Route::get('machines', [MachineController::class, 'index']);
        Route::post('machines/{id?}', [MachineController::class, 'save']);
        Route::post('catalog-image/{type}/{id}', [CatalogController::class, 'saveImage'])->whereIn('type', ['exercises', 'machines', 'foods']);
        Route::delete('catalog-image/{type}/{id}', [CatalogController::class, 'removeImage'])->whereIn('type', ['exercises', 'machines', 'foods']);
        Route::delete('catalog/{type}/{id}', [CatalogController::class, 'destroy'])->whereIn('type', ['exercises', 'machines', 'foods']);
        Route::get('categories', [CatalogController::class, 'categories']);
        Route::post('categories/{id?}', [CatalogController::class, 'saveCategory']);
        Route::delete('categories/{id}', [CatalogController::class, 'destroyCategory']);
        Route::post('import/{type}/preview', [MachineController::class, 'preview'])->whereIn('type', ['exercises', 'foods']);
        Route::post('import/{type}', [MachineController::class, 'import'])->whereIn('type', ['exercises', 'foods']);
    });

    Route::middleware('role:trainer')->prefix('trainer')->group(function () {
        Route::get('guides', [ExerciseGuideController::class, 'index']);
        Route::post('guides/{exercise}', [ExerciseGuideController::class, 'save']);
        Route::delete('guides/{id}', [ExerciseGuideController::class, 'destroy']);
        Route::get('clients/{id}/habits', [HabitController::class, 'trainerIndex']);
        Route::post('clients/{id}/habits', [HabitController::class, 'store']);
        Route::post('habits/{id}', [HabitController::class, 'update']);
        Route::get('clients/{id}/photos', [PhotoController::class, 'trainerIndex']);
        Route::get('clients/{id}/meal-photos', [PhotoController::class, 'trainerMealPhotos']);
        Route::get('clients/{id}/health', [HealthController::class, 'trainerIndex']);
        Route::get('clients/{id}/analytics', [TrainingController::class, 'trainerAnalytics']);
        Route::get('clients/{id}/assignments', [TrainingController::class, 'assignments']);
        Route::post('clients/{id}/custom-workout', [TrainingController::class, 'assignCustom']);
        Route::post('assignments/{id}', [TrainingController::class, 'assignmentAction']);
        Route::post('builder/programs/{id?}', [TrainingController::class, 'saveProgram']);
        Route::post('programs/{id}/clone', [TrainingController::class, 'cloneProgram']);
        Route::get('machines', [MachineController::class, 'trainerIndex']);
        Route::post('machines', [MachineController::class, 'trainerSave']);
        Route::get('foods', [CatalogController::class, 'foods']);
        Route::post('foods', [CatalogController::class, 'saveFood']);
        Route::get('food-categories', [CatalogController::class, 'foodCategories']);
        Route::post('food-categories', [CatalogController::class, 'saveFoodCategory']);
        Route::get('meal-templates', [GuidanceController::class, 'index']);
        Route::post('meal-templates/{id?}', [GuidanceController::class, 'save']);
        Route::post('meal-templates/{id}/assign', [GuidanceController::class, 'assign']);
        Route::post('clients/{id}/custom-diet', [GuidanceController::class, 'assignCustom']);
        Route::delete('meal-templates/{id}', [GuidanceController::class, 'destroy']);
        Route::delete('meal-guidance/{id}', [GuidanceController::class, 'unassign']);
        Route::get('series', [ScheduleController::class, 'series']);
        Route::post('series', [ScheduleController::class, 'createSeries']);
        Route::get('leave', [ScheduleController::class, 'leave']);
        Route::post('leave', [ScheduleController::class, 'addLeave']);
        Route::delete('leave/{id}', [ScheduleController::class, 'deleteLeave']);
        Route::get('checkins', [ScheduleController::class, 'pendingCheckins']);
        Route::post('checkins/{id}', [ScheduleController::class, 'decideCheckin']);
    });

    Route::middleware('role:client')->prefix('client')->group(function () {
        Route::get('videos', [ExerciseGuideController::class, 'clientIndex']);
        Route::get('habits', [HabitController::class, 'index']);
        Route::post('habits/{id}/log', [HabitController::class, 'log']);
        Route::get('photos', [PhotoController::class, 'index']);
        Route::post('photos', [PhotoController::class, 'store']);
        Route::post('photos/revoke-all', [PhotoController::class, 'revokeAll']);
        Route::post('photos/{id}/share', [PhotoController::class, 'share']);
        Route::delete('photos/{id}', [PhotoController::class, 'destroy']);
        Route::get('meal-photos', [PhotoController::class, 'mealPhotos']);
        Route::post('meals/{id}/photos', [PhotoController::class, 'addMealPhoto']);
        Route::delete('meal-photos/{id}', [PhotoController::class, 'deleteMealPhoto']);
        Route::delete('meals/{id}/with-photos', [PhotoController::class, 'deleteMeal']);
        Route::get('meal-guidance', [GuidanceController::class, 'clientIndex']);
        Route::post('meal-guidance/{id}/acknowledge', [GuidanceController::class, 'acknowledge']);
        Route::get('health', [HealthController::class, 'index']);
        Route::post('health/{id?}', [HealthController::class, 'save']);
        Route::delete('health/{id}', [HealthController::class, 'destroy']);
        Route::get('analytics', [TrainingController::class, 'clientAnalytics']);
        Route::get('sessions', [ScheduleController::class, 'clientSessions']);
        Route::post('appointments/{id}/checkin', [ScheduleController::class, 'checkIn']);
    });

    Route::middleware('role:trainer,client')->group(function () {
        Route::get('guides/{id}/video', [ExerciseGuideController::class, 'video']);
        Route::get('photos/{id}/file', [PhotoController::class, 'file']);
        Route::get('meal-photos/{id}/file', [PhotoController::class, 'mealFile']);
        Route::get('health/{id}/file', [HealthController::class, 'file']);
        Route::post('appointment-series/{id}/cancel', [ScheduleController::class, 'cancelSeries']);
    });
});
