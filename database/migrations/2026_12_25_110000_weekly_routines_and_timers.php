<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('personal_routines', function (Blueprint $t) {
            $t->ulid('id')->primary();
            $t->foreignUlid('client_id')->constrained('client_profiles');
            $t->string('name', 120);
            $t->json('days');
            $t->string('request_key', 64)->nullable();
            $t->boolean('archived')->default(false);
            $t->timestamps();
            $t->unique(['client_id', 'request_key']);
            $t->index(['client_id', 'archived']);
        });
        Schema::table('client_profiles', function (Blueprint $t) {
            $t->boolean('workout_reminders_enabled')->default(true);
            $t->string('workout_reminder_time', 5)->nullable();
        });
        Schema::table('workouts', function (Blueprint $t) {
            $t->foreignUlid('routine_id')->nullable()->constrained('personal_routines');
            $t->string('reminder_time', 5)->nullable();
            $t->boolean('reminder_disabled')->default(false);
            $t->timestamp('paused_at')->nullable();
            $t->unsignedInteger('paused_seconds')->default(0);
            $t->timestamp('rest_started_at')->nullable();
            $t->unsignedInteger('rest_target_seconds')->default(0);
            $t->unsignedInteger('rest_seconds_total')->default(0);
            $t->unsignedInteger('session_seconds')->nullable();
            $t->unsignedInteger('energy_kcal')->nullable();
            $t->string('energy_source', 24)->nullable();
            $t->decimal('energy_weight_kg', 6, 2)->nullable();
            $t->decimal('energy_met', 4, 2)->nullable();
            $t->unique(['routine_id', 'scheduled_date']);
            $t->index(['client_id', 'status', 'completed_at']);
        });
    }

    public function down(): void
    {
        // Workout timing and routine history are user data: require an explicit backup/export before rollback.
        if (DB::table('personal_routines')->exists()
            || DB::table('workouts')->whereNotNull('session_seconds')->orWhereNotNull('rest_started_at')
                ->orWhereNotNull('paused_at')->orWhere('paused_seconds', '>', 0)->orWhere('rest_seconds_total', '>', 0)
                ->orWhereNotNull('energy_kcal')->orWhereNotNull('reminder_time')->orWhere('reminder_disabled', true)->exists()
            || DB::table('client_profiles')->whereNotNull('workout_reminder_time')->orWhere('workout_reminders_enabled', false)->exists()) {
            throw new RuntimeException('Export routine, timer and reminder data before rolling back.');
        }
        Schema::table('workouts', function (Blueprint $t) {
            $t->dropUnique(['routine_id', 'scheduled_date']);
            $t->dropIndex(['client_id', 'status', 'completed_at']);
            $t->dropConstrainedForeignId('routine_id');
            $t->dropColumn(['reminder_time', 'reminder_disabled', 'paused_at', 'paused_seconds', 'rest_started_at', 'rest_target_seconds', 'rest_seconds_total', 'session_seconds', 'energy_kcal', 'energy_source', 'energy_weight_kg', 'energy_met']);
        });
        Schema::table('client_profiles', fn (Blueprint $t) => $t->dropColumn(['workout_reminders_enabled', 'workout_reminder_time']));
        Schema::dropIfExists('personal_routines');
    }
};
