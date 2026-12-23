<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('workouts', fn (Blueprint $t) => $t->timestamp('started_at')->nullable()->after('exercises'));
        Schema::table('set_logs', fn (Blueprint $t) => $t->timestamp('performed_at')->nullable()->after('status'));

        // Chat, form-check videos and coaching videos attached to one workout (or one exercise in it).
        Schema::create('workout_posts', function (Blueprint $t) {
            $t->ulid('id')->primary();
            $t->foreignUlid('workout_id')->constrained('workouts')->cascadeOnDelete();
            $t->unsignedInteger('exercise_index')->nullable();
            $t->foreignId('sender_id')->constrained('users');
            $t->text('body')->nullable();
            $t->string('path')->nullable();
            $t->string('media_kind', 10)->nullable(); // image | video
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('workout_posts');
        Schema::table('set_logs', fn (Blueprint $t) => $t->dropColumn('performed_at'));
        Schema::table('workouts', fn (Blueprint $t) => $t->dropColumn('started_at'));
    }
};
