<?php

namespace App\Domain;

use App\Models\Appointment;
use App\Models\Relationship;
use App\Models\Workout;
use Illuminate\Support\Str;

/** Workout and gym session reminders. Safe to run repeatedly: each one goes out once. */
class Reminders
{
    public static function run(): array
    {
        return ['workouts' => self::workoutsToday(), 'sessions' => self::upcomingSessions(), 'missed' => self::missedWorkouts()];
    }

    /**
     * Tells the client and trainer as soon as the workout's day has ended where the client lives. The client can
     * still do it during the grace period; only the alert is immediate.
     */
    public static function missedWorkouts(): int
    {
        $sent = 0;
        // Only recent days, so an old backlog does not flood anyone.
        $workouts = Workout::whereIn('status', ['scheduled', 'in_progress', 'missed'])->whereNull('released_at')
            ->whereDate('scheduled_date', '>=', now()->subDays(3)->toDateString())
            ->whereDate('scheduled_date', '<=', now()->addDay()->toDateString())
            ->where(fn ($q) => $q->whereNull('assignment_id')->orWhereHas('assignment', fn ($a) => $a->where('progression', 'calendar')->where('status', 'active')))->with('client');

        foreach ($workouts->lazyById() as $workout) {
            $day = $workout->scheduled_date->toDateString();
            if (! $workout->relationship_id) {
                $client = $workout->client;
                if ($client && ($client->workout_reminders_enabled ?? true) && ! $workout->reminder_disabled && $day < now($client->timezone)->toDateString() && $client->user()->where('status', 'active')->exists()) {
                    $sent += Lifecycle::once("workout:{$workout->id}:missed:$day:client", $client->user_id,
                        Str::limit("Missed workout: {$workout->title}", 250), "/client/workouts/{$workout->id}");
                }

                continue;
            }
            $rel = Relationship::find($workout->relationship_id);
            if (! $rel || $rel->status !== 'active' || $day >= now()->setTimezone($rel->client->timezone)->toDateString()) {
                continue;
            }
            $started = $workout->status === 'in_progress';
            $key = "workout:{$workout->id}:missed:$day";
            if (($rel->client->workout_reminders_enabled ?? true) && ! $workout->reminder_disabled) {
                $sent += Lifecycle::once("$key:client", $rel->client->user_id,
                    Str::limit("Missed workout: {$workout->title}", 250), "/client/workouts/{$workout->id}");
            }
            $sent += Lifecycle::once("$key:trainer", $rel->trainer->user_id,
                Str::limit($rel->client->user->name.($started ? ' did not finish a workout: ' : ' missed a workout: ').$workout->title, 250),
                "/trainer/clients/{$rel->id}/log?workout={$workout->id}");
        }

        return $sent;
    }

    /** One reminder on the day of a calendar workout, between the reminder hour and 9 pm where the client lives. */
    public static function workoutsToday(): int
    {
        $sent = 0;
        // A day either side of the server date covers every timezone.
        $workouts = Workout::where('status', 'scheduled')
            ->whereDate('scheduled_date', '>=', now()->subDay()->toDateString())
            ->whereDate('scheduled_date', '<=', now()->addDay()->toDateString())
            ->where(fn ($q) => $q->whereNull('assignment_id')->orWhereHas('assignment', fn ($a) => $a->where('progression', 'calendar')->where('status', 'active')))->with('client');

        foreach ($workouts->lazyById() as $workout) {
            $rel = $workout->relationship_id ? Relationship::find($workout->relationship_id) : null;
            if ($workout->relationship_id && (! $rel || $rel->status !== 'active')) {
                continue;
            }
            $client = $rel?->client ?? $workout->client;
            if (! $client || ! $client->user()->where('status', 'active')->exists()) {
                continue;
            }
            if (! ($client->workout_reminders_enabled ?? true) || $workout->reminder_disabled) {
                continue;
            }
            $local = now()->setTimezone($client->timezone);
            $custom = $workout->reminder_time ?? $client->workout_reminder_time;
            $time = $custom ?? sprintf('%02d:00', config('nexis.workout_reminder_hour'));
            if ($workout->scheduled_date->toDateString() !== $local->toDateString()
                || $local->format('H:i') < $time || (! $custom && $local->hour >= 21)) {
                continue;
            }
            $sent += Lifecycle::once("workout:{$workout->id}:today:{$local->toDateString()}", $client->user_id,
                Str::limit("Today's workout: {$workout->title}", 250), "/client/workouts/{$workout->id}");
        }

        return $sent;
    }

    /** Tells the client and the trainer shortly before a booked session, and again as it starts. */
    public static function upcomingSessions(): int
    {
        $soon = Appointment::where('status', 'confirmed')->where('starts_at', '>', now())
            ->where('starts_at', '<=', now()->addMinutes(config('nexis.session_reminder_minutes')));
        // A few minutes back, so a late scheduler run still sends it.
        $starting = Appointment::where('status', 'confirmed')->where('starts_at', '<=', now())->where('starts_at', '>', now()->subMinutes(5));

        return self::alertSessions($soon, '', '') + self::alertSessions($starting, ':start', ' is starting now');
    }

    /** A moved session is alerted again, because the start time is part of the key. */
    private static function alertSessions($sessions, string $suffix, string $ending): int
    {
        $sent = 0;

        foreach ($sessions->lazyById() as $session) {
            $rel = Relationship::find($session->relationship_id);
            if (! $rel || $rel->status !== 'active') {
                continue;
            }
            $key = "session:{$session->id}:{$session->starts_at->getTimestamp()}$suffix";
            $at = fn (string $timezone) => $session->starts_at->copy()->setTimezone($timezone)->format('g:i A');
            $sent += Lifecycle::once("$key:client", $rel->client->user_id,
                'Gym session at '.$at($rel->client->timezone).$ending, '/client/calendar');
            $sent += Lifecycle::once("$key:trainer", $rel->trainer->user_id,
                Str::limit('Gym session at '.$at($rel->trainer->timezone).' with '.$rel->client->user->name.$ending, 250), '/trainer/calendar');
        }

        return $sent;
    }
}
