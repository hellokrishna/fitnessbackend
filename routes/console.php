<?php

use App\Domain\Coaching;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('nexis:admin {email} {name=Administrator}', function (string $email, string $name) {
    abort_if(User::where('email', strtolower($email))->exists(), 1, 'That email already has an account.');
    $password = $this->secret('Password (min 12 characters)');
    if (strlen((string) $password) < 12) {
        $this->error('Password too short.');

        return 1;
    }
    $user = new User(['name' => $name, 'email' => strtolower($email), 'password' => $password]);
    $user->role = 'super_admin';
    $user->email_verified_at = now();
    $user->save();
    $this->info('Super Admin created. Sign-in will email a one-time code.');
})->purpose('Create a Super Admin account');

Artisan::command('nexis:mail-test {email}', function (string $email) {
    if (! \App\Domain\Account\Notifier::mailConfigured()) {
        $this->error('MAIL_MAILER is "'.config('mail.default').'", so nothing is delivered. Set the MAIL_* values in .env first.');

        return 1;
    }
    try {
        \Illuminate\Support\Facades\Mail::raw('Your Nexis email settings work.', fn ($m) => $m->to($email)->subject('Nexis mail test'));
    } catch (\Throwable $e) {
        $this->error('Sending failed: '.$e->getMessage());

        return 1;
    }
    $this->info("Test email handed to the mail server for $email.");
})->purpose('Send a test email with the current mail settings');

Artisan::command('nexis:mark-missed', fn () => $this->info(Coaching::markMissed().' workouts marked missed'))->purpose('Mark overdue calendar workouts as missed');

Schedule::command('nexis:mark-missed')->hourly()->withoutOverlapping();

Artisan::command('nexis:reminders', function () {
    foreach (\App\Domain\Reminders::run() as $kind => $count) {
        $this->info("$kind: $count");
    }
})->purpose('Send workout and gym session reminders');

Schedule::command('nexis:reminders')->everyMinute()->withoutOverlapping();

Artisan::command('nexis:billing-lifecycle', function () {
    foreach (\App\Domain\Lifecycle::run() as $step => $count) {
        $this->info("$step: $count");
    }
})->purpose('Issue renewal invoices, sync subscription states and send expiry reminders');

Schedule::command('nexis:billing-lifecycle')->hourly()->withoutOverlapping();

Schedule::command('ai:send-reminders')->everyFifteenMinutes()->withoutOverlapping();
