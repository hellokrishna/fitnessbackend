<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('fitness_plan_listings', function (Blueprint $t) {
            $t->ulid('id')->primary();
            $t->foreignUlid('trainer_id')->nullable()->constrained('trainer_profiles');
            $t->string('seed_key')->nullable()->unique();
            $t->string('title', 120);
            $t->text('description');
            $t->string('level', 20);
            $t->string('kind', 16);
            $t->unsignedInteger('price_minor');
            $t->json('content');
            $t->unsignedSmallInteger('workout_days');
            $t->unsignedSmallInteger('meal_days');
            $t->string('status', 16)->default('draft');
            $t->string('review_note', 500)->nullable();
            $t->timestamps();
            $t->index(['status', 'kind']);
        });
        Schema::create('fitness_plan_purchases', function (Blueprint $t) {
            $t->ulid('id')->primary();
            $t->foreignUlid('listing_id')->constrained('fitness_plan_listings');
            $t->foreignUlid('client_id')->constrained('client_profiles');
            $t->string('title', 120);
            $t->unsignedInteger('amount_minor');
            $t->string('status', 16);
            $t->json('original');
            $t->json('content');
            $t->date('paid_on')->nullable();
            $t->string('reference', 100)->nullable();
            $t->string('proof_path')->nullable();
            $t->string('review_note', 500)->nullable();
            $t->timestamp('reviewed_at')->nullable();
            $t->foreignId('reviewed_by')->nullable()->constrained('users');
            $t->timestamps();
            $t->unique(['client_id', 'listing_id']);
            $t->index(['status', 'created_at']);
        });
        Schema::create('fitness_plan_runs', function (Blueprint $t) {
            $t->ulid('id')->primary();
            $t->foreignUlid('purchase_id')->constrained('fitness_plan_purchases');
            $t->foreignUlid('client_id')->constrained('client_profiles');
            $t->date('starts_on');
            $t->date('ends_on');
            $t->unsignedSmallInteger('workout_count');
            $t->unsignedSmallInteger('meal_count');
            $t->timestamps();
            $t->unique(['purchase_id', 'starts_on']);
        });
        Schema::table('workouts', function (Blueprint $t) {
            $t->foreignUlid('fitness_plan_run_id')->nullable()->constrained('fitness_plan_runs');
        });
        Schema::table('personal_meal_plans', function (Blueprint $t) {
            $t->foreignUlid('fitness_plan_run_id')->nullable()->constrained('fitness_plan_runs');
        });
    }

    public function down(): void
    {
        if (DB::table('fitness_plan_purchases')->exists() || DB::table('fitness_plan_listings')->exists()) {
            throw new RuntimeException('Export fitness plan sales and listings before rolling back.');
        }
        Schema::table('personal_meal_plans', fn (Blueprint $t) => $t->dropConstrainedForeignId('fitness_plan_run_id'));
        Schema::table('workouts', fn (Blueprint $t) => $t->dropConstrainedForeignId('fitness_plan_run_id'));
        Schema::dropIfExists('fitness_plan_runs');
        Schema::dropIfExists('fitness_plan_purchases');
        Schema::dropIfExists('fitness_plan_listings');
    }
};
