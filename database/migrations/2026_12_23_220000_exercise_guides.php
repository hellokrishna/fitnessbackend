<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('exercise_guides', function (Blueprint $t) {
            $t->ulid('id')->primary();
            $t->foreignUlid('trainer_id')->constrained('trainer_profiles')->cascadeOnDelete();
            $t->foreignUlid('exercise_id')->constrained('exercises')->cascadeOnDelete();
            $t->string('muscle', 80)->nullable();
            $t->text('how_to')->nullable();
            $t->text('form_tips')->nullable();
            $t->text('mistakes')->nullable();
            $t->string('video_path')->nullable();
            $t->string('video_url', 500)->nullable();
            $t->timestamps();
            $t->unique(['trainer_id', 'exercise_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('exercise_guides');
    }
};
