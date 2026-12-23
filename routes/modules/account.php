<?php

use App\Http\Controllers\AccountController;
use App\Http\Controllers\CallController;
use App\Http\Controllers\ChatController;
use App\Http\Controllers\GoogleController;
use App\Http\Controllers\OtpController;
use App\Http\Controllers\PlatformController;
use App\Http\Controllers\ProfilePhotoController;
use App\Http\Controllers\RewardController;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful;

// ---- public ----
// No session here on purpose. The sign-in page loads these, and a slow response carrying the old
// session cookie would overwrite the signed-in one and log the user straight back out.
Route::middleware('throttle:api')->withoutMiddleware(EnsureFrontendRequestsAreStateful::class)->group(function () {
    Route::get('public/settings', [PlatformController::class, 'publicSettings']);
    Route::get('public/trainers', [ProfilePhotoController::class, 'trainers']);
    Route::get('public/trainers/{trainer}', [ProfilePhotoController::class, 'publicTrainer']);
    Route::get('public/trainers/{trainer}/photo', [ProfilePhotoController::class, 'trainerPhoto']);
    Route::get('public/legal/{doc}', [PlatformController::class, 'legal'])->whereIn('doc', ['terms', 'privacy']);
    Route::get('auth/providers', fn () => [
        'google' => GoogleController::configured(),
        'phone' => app(\App\Domain\Account\SmsSender::class)->configured(),
    ]);
});

Route::middleware('throttle:auth')->group(function () {
    Route::post('auth/otp/request', [OtpController::class, 'request']);
    Route::post('auth/otp/verify', [OtpController::class, 'verify']);
});

// Browser navigations (including Google's redirect back), so they always need the session regardless of referer.
Route::middleware(['web', 'throttle:api'])->withoutMiddleware(EnsureFrontendRequestsAreStateful::class)->group(function () {
    Route::get('auth/google/redirect', [GoogleController::class, 'redirect']);
    Route::get('auth/google/callback', [GoogleController::class, 'callback']);
});

// ---- signed in ----
Route::middleware(['auth:sanctum', 'throttle:api'])->group(function () {
    Route::get('photos/{user}', [ProfilePhotoController::class, 'show']);

    Route::prefix('account')->group(function () {
        Route::get('/', [AccountController::class, 'show']);
        Route::post('photo', [ProfilePhotoController::class, 'store'])->middleware('throttle:20,10');
        Route::delete('photo', [ProfilePhotoController::class, 'destroy']);
        Route::get('sessions', [AccountController::class, 'sessions']);
        Route::delete('sessions', [AccountController::class, 'revokeOtherSessions']);
        Route::delete('sessions/{key}', [AccountController::class, 'revokeSession']);
        Route::post('password', [AccountController::class, 'changePassword']);
        Route::middleware('role:trainer,client')->group(function () {
            Route::post('passkeys/options', [AccountController::class, 'passkeyOptions']);
            Route::post('passkeys', [AccountController::class, 'savePasskey']);
            Route::delete('passkeys/{id}', [AccountController::class, 'deletePasskey'])->whereNumber('id');
        });
        Route::post('mfa/setup', [AccountController::class, 'mfaSetup']);
        Route::post('mfa/confirm', [AccountController::class, 'mfaConfirm'])->middleware('throttle:auth');
        Route::post('mfa/disable', [AccountController::class, 'mfaDisable'])->middleware('throttle:auth');
        Route::post('phone', [AccountController::class, 'sendPhoneCode']);
        Route::post('phone/verify', [AccountController::class, 'verifyPhone'])->middleware('throttle:auth');
        Route::delete('google', [AccountController::class, 'unlinkGoogle']);
        Route::post('preferences', [AccountController::class, 'savePreferences']);
        Route::post('push', [AccountController::class, 'subscribePush']);
        Route::post('push/sync', [AccountController::class, 'syncPush']);
        Route::delete('push', [AccountController::class, 'unsubscribePush']);
        Route::get('export', [AccountController::class, 'export'])->middleware('throttle:6,10');
        Route::post('closure', [AccountController::class, 'requestClosure']);
        Route::delete('closure', [AccountController::class, 'cancelClosure']);
    });

    Route::middleware('role:super_admin')->prefix('admin')->group(function () {
        Route::get('platform-settings', [PlatformController::class, 'settings']);
        Route::post('platform-settings', [PlatformController::class, 'saveContact']);
        Route::post('platform-settings/legal/{doc}', [PlatformController::class, 'saveLegal'])->whereIn('doc', ['terms', 'privacy']);
        Route::get('reward-rules', [RewardController::class, 'rules']);
        Route::post('reward-rules', [RewardController::class, 'savePlatformRules']);
        Route::get('closure-requests', [PlatformController::class, 'closures']);
        Route::post('closure-requests/{id}', [PlatformController::class, 'decideClosure']);
        Route::get('abuse-reports', [PlatformController::class, 'reports']);
        Route::post('abuse-reports/{id}', [PlatformController::class, 'resolveReport']);
        Route::get('delivery-failures', [PlatformController::class, 'failures']);
        Route::post('delivery-failures/{id}/retry', [PlatformController::class, 'retryDelivery']);
    });

    Route::middleware('role:trainer,client')->group(function () {
        Route::post('relationships/{id}/attachments', [ChatController::class, 'attach'])->middleware('throttle:30,1');
        Route::get('chat-attachments/{id}', [ChatController::class, 'file']);
        Route::post('relationships/{id}/block', [ChatController::class, 'block']);
        Route::delete('relationships/{id}/block', [ChatController::class, 'unblock']);
        Route::post('relationships/{id}/report', [ChatController::class, 'report'])->middleware('throttle:10,10');
        Route::get('calls/config', [CallController::class, 'config']);
        Route::get('calls/incoming', [CallController::class, 'incoming']);
        Route::get('calls/{id}', [CallController::class, 'show']);
        Route::post('relationships/{id}/calls', [CallController::class, 'start'])->middleware('throttle:10,1');
        Route::post('calls/{id}/answer', [CallController::class, 'answer']);
        Route::post('calls/{id}/end', [CallController::class, 'end']);
        Route::post('relationships/{id}/email', [ChatController::class, 'email'])->middleware('throttle:10,10');
    });
});
