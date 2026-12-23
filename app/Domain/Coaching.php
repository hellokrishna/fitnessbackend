<?php

namespace App\Domain;

use App\Models\Assignment;
use App\Models\Program;
use App\Models\Relationship;
use App\Models\Workout;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class Coaching
{
    public const DONE = ['completed', 'partial', 'skipped', 'cancelled', 'missed'];

    /** Publishing copies the targets into each workout, so later program edits never rewrite history. */
    public static function assign(Program $program, Relationship $rel, Carbon $start): Assignment
    {
        return DB::transaction(function () use ($program, $rel, $start) {
            $existing = Assignment::where('relationship_id', $rel->id)->where('program_id', $program->id)
                ->where('program_version', $program->version)->whereDate('start_date', $start)->where('status', 'active')->first();
            if ($existing) {
                return $existing; // repeated submit
            }
            $assignment = Assignment::create([
                'relationship_id' => $rel->id, 'program_id' => $program->id, 'program_version' => $program->version,
                'name' => $program->name, 'progression' => $program->progression, 'start_date' => $start,
            ]);
            foreach (array_values($program->days) as $i => $day) {
                Workout::create([
                    'assignment_id' => $assignment->id, 'relationship_id' => $rel->id, 'client_id' => $rel->client_id,
                    'sequence_index' => $i, 'title' => $day['title'], 'exercises' => $day['exercises'],
                    'scheduled_date' => $start->copy()->addDays($day['day_offset']),
                ]);
            }
            Access::notify($rel->client->user_id, "New program published: {$program->name}", '/client/today');

            return $assignment;
        });
    }

    public static function isAvailable(Workout $workout, string $timezone): bool
    {
        if (in_array($workout->status, self::DONE, true)) {
            return false;
        }
        $assignment = $workout->assignment;
        if ($assignment->status !== 'active') {
            return false;
        }
        if ($workout->released_at || $workout->status === 'in_progress') {
            return true;
        }
        if ($assignment->progression === 'calendar') {
            return $workout->scheduled_date->toDateString() <= Carbon::now($timezone)->toDateString();
        }

        return ! Workout::where('assignment_id', $assignment->id)->where('sequence_index', '<', $workout->sequence_index)
            ->whereNotIn('status', self::DONE)->exists();
    }

    public static function markMissed(): int
    {
        $cutoff = now()->subDays(config('nexis.missed_grace_days'))->toDateString();

        return Workout::where('status', 'scheduled')->whereNull('released_at')->where('scheduled_date', '<', $cutoff)
            ->whereHas('assignment', fn ($q) => $q->where('progression', 'calendar')->where('status', 'active'))
            ->update(['status' => 'missed']);
    }
}
