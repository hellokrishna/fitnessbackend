<?php

use App\Http\Controllers\AdminController;
use App\Http\Controllers\AdminPaymentController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\ClientController;
use App\Http\Controllers\GrowthController;
use App\Http\Controllers\NexisBridgeController;
use App\Http\Controllers\RewardController;
use App\Http\Controllers\SharedController;
use App\Http\Controllers\TrainerController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function () {
    // Each module registers its own routes and middleware.
    foreach (glob(__DIR__.'/modules/*.php') as $module) {
        require $module;
    }

    Route::middleware('throttle:auth')->group(function () {
        Route::post('auth/register', [AuthController::class, 'register']);
        Route::post('auth/login', [AuthController::class, 'login']);
        Route::post('auth/nexis', [NexisBridgeController::class, 'store']);
        Route::post('auth/mfa', [AuthController::class, 'mfa']);
        Route::get('auth/passkey/options', [AuthController::class, 'passkeyOptions']);
        Route::post('auth/passkey', [AuthController::class, 'passkeyLogin']);
        Route::post('auth/password/forgot', [AuthController::class, 'forgot']);
        Route::post('auth/password/reset', [AuthController::class, 'reset']);
        Route::get('invitations/{token}/preview', [ClientController::class, 'previewInvite']);
        Route::get('invitations/{token}/photo', [ClientController::class, 'previewInvitePhoto']);
    });
    Route::get('public/trainers/{trainer}/packages', [GrowthController::class, 'publicPackages'])->middleware('throttle:api');
    Route::get('auth/verify/{id}/{hash}', [AuthController::class, 'verify'])->middleware('throttle:api')->name('verification.verify'); // the signature is checked in the controller

    Route::middleware(['auth:sanctum', 'throttle:api'])->group(function () {
        Route::get('me', [AuthController::class, 'me']);
        Route::post('auth/logout', [AuthController::class, 'logout']);
        Route::post('auth/email/resend', [AuthController::class, 'resend'])->middleware('throttle:auth');
        Route::get('notifications', [AuthController::class, 'notices']);
        Route::post('notifications/read', [AuthController::class, 'readNotices']);

        Route::middleware('role:super_admin')->prefix('admin')->group(function () {
            Route::get('dashboard', [AdminController::class, 'dashboard']);
            Route::get('trainers', [AdminController::class, 'trainers']);
            Route::get('trainers/{trainer}', [AdminController::class, 'trainer']);
            Route::post('trainers/{trainer}/review', [AdminController::class, 'review']);
            Route::post('trainers/{trainer}/unlist', [AdminController::class, 'unlist']);
            Route::post('trainers/{trainer}/features', [AdminController::class, 'setOverride']);
            Route::get('features', [AdminController::class, 'features']);
            Route::post('features/{feature}', [AdminController::class, 'globalFeature']);
            Route::get('plans', [AdminController::class, 'plans']);
            Route::post('plans/{plan?}', [AdminController::class, 'savePlan']);
            Route::get('payments', [AdminPaymentController::class, 'index']);
            Route::get('client-proofs/{id}/file', [AdminPaymentController::class, 'clientProof']);
            Route::get('invoices', [AdminController::class, 'invoices']);
            Route::get('invoices/{invoice}/proof', [AdminController::class, 'proof']);
            Route::post('invoices/{invoice}/review', [AdminController::class, 'reviewInvoice']);
            Route::get('catalog/{type}', [AdminController::class, 'catalog'])->whereIn('type', ['exercises', 'foods']);
            Route::post('catalog/{type}/{id?}', [AdminController::class, 'saveCatalog'])->whereIn('type', ['exercises', 'foods']);
            Route::get('audit', [AdminController::class, 'audit']);
        });

        Route::middleware('role:trainer')->prefix('trainer')->group(function () {
            Route::post('profile', [TrainerController::class, 'saveProfile']);
            Route::post('submit', [TrainerController::class, 'submit']);
            Route::get('billing', [TrainerController::class, 'billing']);
            Route::post('subscribe', [TrainerController::class, 'subscribe']);
            Route::get('invoices/{id}/proof', [TrainerController::class, 'platformProofFile']);
            Route::post('invoices/{id}/proof', [TrainerController::class, 'platformProof']);
            Route::post('invoices/{id}/points', [RewardController::class, 'usePoints']);
            Route::get('rewards', [RewardController::class, 'show']);
            Route::post('rewards', [RewardController::class, 'saveRules']);
            Route::post('rewards/code', [RewardController::class, 'enterCode']);
            Route::post('rewards/invite', [RewardController::class, 'invite'])->middleware('throttle:10,10');
            Route::get('dashboard', [TrainerController::class, 'dashboard']);
            Route::get('clients', [TrainerController::class, 'clients']);
            Route::get('clients/{id}', [TrainerController::class, 'client']);
            Route::post('clients/{id}/notes', [TrainerController::class, 'addNote']);
            Route::post('requests/{id}', [TrainerController::class, 'decideRequest']);
            Route::get('invitations', [TrainerController::class, 'invitations']);
            Route::post('invitations', [TrainerController::class, 'invite']);
            Route::delete('invitations/{id}', [TrainerController::class, 'revokeInvite']);
            Route::get('qr', [GrowthController::class, 'qr']);
            Route::post('qr/reset', [GrowthController::class, 'resetQr']);
            Route::post('referral', [GrowthController::class, 'referral']);
            Route::post('invitations/email', [GrowthController::class, 'emailInvites'])->middleware('throttle:5,10');
            Route::get('promo-codes', [GrowthController::class, 'promoCodes']);
            Route::post('promo-codes/{id?}', [GrowthController::class, 'savePromoCode']);
            Route::get('exercises', [TrainerController::class, 'exercises']);
            Route::post('exercises', [TrainerController::class, 'saveExercise']);
            Route::get('programs', [TrainerController::class, 'programs']);
            Route::post('programs/{id}/assign', [TrainerController::class, 'assign']);
            Route::post('programs/{id?}', [TrainerController::class, 'saveProgram']);
            Route::post('workouts/{id}', [TrainerController::class, 'workoutAction']);
            Route::post('meals/{id}/feedback', [SharedController::class, 'mealFeedback']);
            Route::get('tracking', [TrainerController::class, 'tracking']);
            Route::get('starters', [TrainerController::class, 'starters']);
            Route::post('starters/{type}/{key}', [TrainerController::class, 'copyStarter'])->whereIn('type', ['workout', 'diet']);
            Route::post('share', [TrainerController::class, 'share']);
            Route::get('packages', [TrainerController::class, 'packages']);
            Route::post('packages/{id?}', [TrainerController::class, 'savePackage']);
            Route::get('payment-methods', [TrainerController::class, 'paymentMethods']);
            Route::post('payment-methods', [TrainerController::class, 'addPaymentMethod']);
            Route::delete('payment-methods/{id}', [TrainerController::class, 'removePaymentMethod']);
            Route::get('payments', [TrainerController::class, 'payments']);
            Route::post('proofs/{id}', [SharedController::class, 'reviewProof']);
            Route::get('availability', [TrainerController::class, 'availability']);
            Route::post('availability', [TrainerController::class, 'saveAvailability']);
        });

        Route::middleware('role:client')->prefix('client')->group(function () {
            Route::post('profile', [ClientController::class, 'saveProfile']);
            Route::get('connections', [ClientController::class, 'connections']);
            Route::post('connections', [ClientController::class, 'requestConnection']);
            Route::post('connections/{id}/consent', [ClientController::class, 'updateConsent']);
            Route::delete('connections/{id}', [ClientController::class, 'disconnect']);
            Route::get('invitations', [ClientController::class, 'invitations']);
            Route::post('invitations/{token}/accept', [ClientController::class, 'acceptInvite']);
            Route::get('today', [ClientController::class, 'today']);
            Route::get('workouts', [ClientController::class, 'workouts']);
            Route::get('workouts/{id}', [ClientController::class, 'workout']);
            Route::put('workouts/{id}/sets/{exercise}/{set}', [ClientController::class, 'logSet'])->whereNumber(['exercise', 'set']);
            Route::post('workouts/{id}/finish', [ClientController::class, 'finishWorkout']);
            Route::get('foods', [ClientController::class, 'foods']);
            Route::post('foods', [ClientController::class, 'addFood']);
            Route::get('meals', [ClientController::class, 'meals']);
            Route::post('meals', [ClientController::class, 'addMeal']);
            Route::delete('meals/{id}', [ClientController::class, 'deleteMeal']);
            Route::get('progress', [ClientController::class, 'progress']);
            Route::post('measurements', [ClientController::class, 'addMeasurement']);
            Route::post('goals/{id?}', [ClientController::class, 'saveGoal']);
            Route::post('checkins', [ClientController::class, 'checkin']);
            Route::get('billing', [ClientController::class, 'billing']);
            Route::get('referral', [GrowthController::class, 'referralLink']);
            Route::post('referral/email', [GrowthController::class, 'emailFriends'])->middleware('throttle:5,10');
            Route::post('packages/{id}', [ClientController::class, 'choosePackage']);
            Route::post('invoices/{id}/proof', [ClientController::class, 'submitProof']);
            Route::post('invoices/{id}/cancel', [ClientController::class, 'cancelInvoice']);
        });

        Route::middleware('role:trainer,client')->group(function () {
            Route::get('threads', [SharedController::class, 'threads']);
            Route::get('relationships/{id}/messages', [SharedController::class, 'messages']);
            Route::post('relationships/{id}/messages', [SharedController::class, 'send']);
            Route::get('relationships/{id}/availability', [SharedController::class, 'slots']);
            Route::get('appointments', [SharedController::class, 'appointments']);
            Route::post('appointments', [SharedController::class, 'book']);
            Route::post('appointments/{id}', [SharedController::class, 'appointmentAction']);
            Route::get('proofs/{id}/file', [SharedController::class, 'proofFile']);
            Route::get('payment-methods/{id}/qr', [SharedController::class, 'qrFile']);
        });
    });
});
