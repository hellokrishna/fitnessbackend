<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private function make(string $name, Closure $columns): void
    {
        Schema::create($name, function (Blueprint $t) use ($columns) {
            $t->ulid('id')->primary();
            $columns($t);
            $t->timestamps();
        });
    }

    private function owner(Blueprint $t, string $column, string $table): void
    {
        $t->foreignUlid($column)->constrained($table)->cascadeOnDelete();
    }

    public function up(): void
    {
        $this->make('habits', function (Blueprint $t) {
            $this->owner($t, 'relationship_id', 'relationships');
            $t->string('title', 120);
            $t->string('description', 500)->nullable();
            $t->string('target', 60)->nullable(); // free text amount and unit
            $t->json('weekdays'); // 0 = Sunday
            $t->boolean('is_active')->default(true);
        });

        $this->make('habit_logs', function (Blueprint $t) {
            $this->owner($t, 'habit_id', 'habits');
            $t->date('logged_on');
            $t->string('status', 8); // complete | partial | na
            $t->string('note', 300)->nullable();
            $t->unique(['habit_id', 'logged_on']);
        });

        $this->make('progress_photos', function (Blueprint $t) {
            $this->owner($t, 'client_id', 'client_profiles');
            // Sharing is per relationship, so a new trainer never inherits an old consent.
            $t->foreignUlid('shared_relationship_id')->nullable()->constrained('relationships')->nullOnDelete();
            $t->timestamp('shared_at')->nullable();
            $t->string('angle', 8);
            $t->date('taken_on');
            $t->string('caption', 200)->nullable();
            $t->string('path');
            $t->index(['client_id', 'taken_on']);
        });

        $this->make('meal_photos', function (Blueprint $t) {
            $this->owner($t, 'client_id', 'client_profiles');
            // Kept (as null) when a meal is deleted so the stored file can still be purged.
            $t->foreignUlid('meal_id')->nullable()->constrained('meals')->nullOnDelete();
            $t->string('path');
        });

        $this->make('meal_templates', function (Blueprint $t) {
            $this->owner($t, 'trainer_id', 'trainer_profiles');
            $t->string('name', 120);
            $t->text('description')->nullable();
            $t->json('sections');
        });

        $this->make('meal_template_assignments', function (Blueprint $t) {
            $this->owner($t, 'relationship_id', 'relationships');
            $t->foreignUlid('meal_template_id')->nullable()->constrained('meal_templates')->nullOnDelete();
            $t->json('snapshot'); // what the client was actually given
            $t->string('note', 500)->nullable();
            $t->string('status', 10)->default('active');
            $t->timestamp('acknowledged_at')->nullable();
        });

        $this->make('health_records', function (Blueprint $t) {
            $this->owner($t, 'client_id', 'client_profiles');
            $t->string('type', 20);
            $t->text('title'); // encrypted
            $t->text('details')->nullable(); // encrypted
            $t->date('recorded_on')->nullable();
            $t->string('file_path')->nullable();
            $t->text('file_name')->nullable(); // encrypted
        });

        $this->make('machines', function (Blueprint $t) {
            $t->string('name', 120);
            $t->string('brand', 80)->nullable();
            $t->string('model', 80)->nullable();
            $t->string('category', 60)->nullable();
            $t->text('instructions')->nullable();
            $t->string('equipment_tags', 255)->nullable();
            $t->string('media_url', 500)->nullable();
            $t->string('status', 10)->default('published');
        });

        Schema::create('exercise_machine', function (Blueprint $t) {
            $t->foreignUlid('machine_id')->constrained('machines')->cascadeOnDelete();
            $t->foreignUlid('exercise_id')->constrained('exercises')->cascadeOnDelete();
            $t->primary(['machine_id', 'exercise_id']);
        });

        $this->make('appointment_series', function (Blueprint $t) {
            $this->owner($t, 'relationship_id', 'relationships');
            $t->string('frequency', 10);
            $t->unsignedInteger('occurrences');
        });

        Schema::table('appointments', function (Blueprint $t) {
            $t->foreignUlid('series_id')->nullable()->constrained('appointment_series')->nullOnDelete();
        });

        $this->make('availability_exceptions', function (Blueprint $t) {
            $this->owner($t, 'trainer_id', 'trainer_profiles');
            $t->date('starts_on');
            $t->date('ends_on');
            $t->string('reason', 200)->nullable();
        });

        $this->make('attendance_checkins', function (Blueprint $t) {
            $this->owner($t, 'appointment_id', 'appointments');
            $t->string('status', 10)->default('pending');
            $t->timestamp('checked_in_at');
            $t->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('decided_at')->nullable();
            $t->unique('appointment_id');
        });

        Schema::table('assignments', function (Blueprint $t) {
            $t->timestamp('paused_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('assignments', fn (Blueprint $t) => $t->dropColumn('paused_at'));
        Schema::table('appointments', fn (Blueprint $t) => $t->dropConstrainedForeignId('series_id'));
        foreach (['attendance_checkins', 'availability_exceptions', 'appointment_series', 'exercise_machine', 'machines', 'health_records',
            'meal_template_assignments', 'meal_templates', 'meal_photos', 'progress_photos', 'habit_logs', 'habits'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
