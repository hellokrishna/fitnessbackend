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

    public function up(): void
    {
        Schema::table('users', function (Blueprint $t) {
            $t->string('role', 20)->default('client')->index();
            $t->string('status', 20)->default('active');
            $t->string('phone', 20)->nullable()->unique();
        });

        $this->make('trainer_profiles', function (Blueprint $t) {
            $t->foreignId('user_id')->unique()->constrained();
            $t->string('display_name');
            $t->text('bio')->nullable();
            $t->string('specialties')->nullable();
            $t->string('experience')->nullable();
            $t->string('timezone')->default('Asia/Kathmandu');
            $t->string('review_state', 20)->default('draft')->index();
            $t->string('review_note')->nullable();
            $t->string('commercial_state', 20)->default('pending_payment')->index();
        });

        $this->make('client_profiles', function (Blueprint $t) {
            $t->foreignId('user_id')->unique()->constrained();
            $t->string('timezone')->default('Asia/Kathmandu');
            $t->string('weight_unit', 4)->default('kg');
            $t->text('preferences')->nullable();
            $t->text('limitations')->nullable(); // encrypted, client-stated
        });

        $this->make('platform_plans', function (Blueprint $t) {
            $t->string('name');
            $t->string('billing_interval', 10); // monthly | yearly
            $t->string('currency', 3)->default('NPR');
            $t->unsignedBigInteger('price_minor');
            $t->unsignedBigInteger('onboarding_fee_minor')->default(0);
            $t->unsignedInteger('commission_bps')->default(0);
            $t->unsignedInteger('client_limit')->nullable();
            $t->unsignedInteger('grace_days')->default(0);
            $t->boolean('is_active')->default(true);
        });

        $this->make('trainer_subscriptions', function (Blueprint $t) {
            $t->foreignUlid('trainer_id')->constrained('trainer_profiles');
            $t->foreignUlid('plan_id')->constrained('platform_plans');
            $t->json('terms'); // snapshot: price, fee, commission, limits
            $t->string('state', 20)->default('pending_payment');
            $t->timestamp('starts_at')->nullable();
            $t->timestamp('ends_at')->nullable()->index();
        });

        $this->make('platform_invoices', function (Blueprint $t) {
            $t->foreignUlid('trainer_id')->constrained('trainer_profiles');
            $t->foreignUlid('subscription_id')->constrained('trainer_subscriptions');
            $t->string('number')->unique();
            $t->string('currency', 3);
            $t->unsignedBigInteger('amount_minor');
            $t->string('status', 20)->default('issued')->index();
            $t->string('reference')->nullable();
            $t->string('proof_path')->nullable();
            $t->string('review_note')->nullable();
            $t->timestamp('paid_at')->nullable();
        });

        $this->make('relationships', function (Blueprint $t) {
            $t->foreignUlid('trainer_id')->constrained('trainer_profiles');
            $t->foreignUlid('client_id')->constrained('client_profiles');
            $t->string('status', 20)->index(); // requested | active | declined | ended
            $t->boolean('share_nutrition')->default(true);
            $t->boolean('share_progress')->default(true);
            $t->boolean('share_limitations')->default(false);
            $t->timestamp('started_at')->nullable();
            $t->timestamp('ended_at')->nullable();
            $t->unique(['trainer_id', 'client_id']);
        });

        $this->make('invitations', function (Blueprint $t) {
            $t->foreignUlid('trainer_id')->constrained('trainer_profiles');
            $t->string('token_hash', 64)->unique();
            $t->string('email')->nullable();
            $t->boolean('reusable')->default(false);
            $t->unsignedInteger('uses')->default(0);
            $t->timestamp('expires_at');
            $t->timestamp('revoked_at')->nullable();
        });

        $this->make('features', function (Blueprint $t) {
            $t->string('key')->unique();
            $t->string('label');
            $t->string('category');
            $t->boolean('released')->default(false);
            $t->boolean('global_enabled')->default(true);
            $t->boolean('default_enabled')->default(false);
        });

        $this->make('plan_features', function (Blueprint $t) {
            $t->foreignUlid('plan_id')->constrained('platform_plans');
            $t->foreignUlid('feature_id')->constrained('features');
            $t->boolean('enabled');
            $t->unique(['plan_id', 'feature_id']);
        });

        $this->make('trainer_feature_overrides', function (Blueprint $t) {
            $t->foreignUlid('trainer_id')->constrained('trainer_profiles');
            $t->foreignUlid('feature_id')->constrained('features');
            $t->string('state', 10); // enable | disable
            $t->timestamp('expires_at')->nullable();
            $t->string('note');
            $t->foreignId('actor_id')->constrained('users');
            $t->unique(['trainer_id', 'feature_id']);
        });

        $this->make('audit_events', function (Blueprint $t) {
            $t->foreignId('actor_id')->nullable()->constrained('users');
            $t->string('action')->index();
            $t->string('subject_type')->nullable();
            $t->string('subject_id')->nullable();
            $t->json('meta')->nullable();
        });

        $this->make('exercises', function (Blueprint $t) {
            $t->foreignUlid('trainer_id')->nullable()->constrained('trainer_profiles'); // null = global
            $t->string('name');
            $t->string('category', 20);
            $t->string('muscle_group')->nullable();
            $t->string('equipment')->nullable();
            $t->string('tracking_type', 10); // strength | time | distance
            $t->text('instructions')->nullable();
            $t->string('media_url', 500)->nullable();
            $t->string('status', 10)->default('published');
            $t->index(['trainer_id', 'status', 'name']);
        });

        $this->make('programs', function (Blueprint $t) {
            $t->foreignUlid('trainer_id')->constrained('trainer_profiles');
            $t->string('name');
            $t->text('description')->nullable();
            $t->string('progression', 12);
            $t->unsignedInteger('version')->default(1);
            $t->json('days');
        });

        $this->make('assignments', function (Blueprint $t) {
            $t->foreignUlid('relationship_id')->constrained('relationships');
            $t->foreignUlid('program_id')->constrained('programs');
            $t->unsignedInteger('program_version');
            $t->string('name');
            $t->string('progression', 12);
            $t->date('start_date');
            $t->string('status', 12)->default('active');
        });

        $this->make('workouts', function (Blueprint $t) {
            $t->foreignUlid('assignment_id')->constrained('assignments');
            $t->foreignUlid('relationship_id')->constrained('relationships');
            $t->foreignUlid('client_id')->constrained('client_profiles');
            $t->unsignedInteger('sequence_index');
            $t->string('title');
            $t->date('scheduled_date')->index();
            $t->string('status', 12)->default('scheduled');
            $t->json('exercises'); // immutable snapshot of prescribed targets
            $t->timestamp('completed_at')->nullable();
            $t->text('client_note')->nullable();
            $t->text('trainer_review')->nullable();
            $t->timestamp('released_at')->nullable();
            $t->index(['client_id', 'status', 'scheduled_date']);
        });

        $this->make('set_logs', function (Blueprint $t) {
            $t->foreignUlid('workout_id')->constrained('workouts');
            $t->unsignedInteger('exercise_index');
            $t->unsignedInteger('set_index');
            $t->unsignedInteger('reps')->nullable();
            $t->decimal('load', 8, 2)->nullable();
            $t->string('load_unit', 4)->nullable();
            $t->unsignedInteger('duration_seconds')->nullable();
            $t->unsignedInteger('distance_meters')->nullable();
            $t->string('status', 10)->default('completed');
            $t->string('client_request_id', 64);
            $t->unsignedInteger('version')->default(1);
            $t->unique(['workout_id', 'exercise_index', 'set_index']);
        });

        $this->make('foods', function (Blueprint $t) {
            $t->foreignId('owner_user_id')->nullable()->constrained('users'); // null = global
            $t->string('name')->index();
            $t->string('serving_label');
            $t->decimal('kcal', 8, 2)->nullable();
            $t->decimal('protein_g', 8, 2)->nullable();
            $t->decimal('carbs_g', 8, 2)->nullable();
            $t->decimal('fat_g', 8, 2)->nullable();
            $t->string('source')->nullable();
            $t->string('status', 10)->default('published');
        });

        $this->make('meals', function (Blueprint $t) {
            $t->foreignUlid('client_id')->constrained('client_profiles');
            $t->date('eaten_on');
            $t->string('meal_type', 10);
            $t->json('items'); // nutrient snapshot at time of logging
            $t->text('notes')->nullable();
            $t->text('trainer_feedback')->nullable();
            $t->index(['client_id', 'eaten_on']);
        });

        $this->make('measurements', function (Blueprint $t) {
            $t->foreignUlid('client_id')->constrained('client_profiles');
            $t->string('metric', 40);
            $t->decimal('value', 9, 2);
            $t->string('unit', 10);
            $t->date('measured_on');
            $t->index(['client_id', 'metric', 'measured_on']);
        });

        $this->make('goals', function (Blueprint $t) {
            $t->foreignUlid('client_id')->constrained('client_profiles');
            $t->string('title');
            $t->text('notes')->nullable();
            $t->date('target_date')->nullable();
            $t->string('status', 10)->default('active');
        });

        $this->make('checkins', function (Blueprint $t) {
            $t->foreignUlid('relationship_id')->constrained('relationships');
            $t->date('checked_on');
            $t->unsignedTinyInteger('energy')->nullable();
            $t->unsignedTinyInteger('soreness')->nullable();
            $t->unsignedTinyInteger('sleep')->nullable();
            $t->boolean('pain_flag')->default(false);
            $t->text('notes')->nullable();
            $t->unique(['relationship_id', 'checked_on']);
        });

        $this->make('trainer_notes', function (Blueprint $t) {
            $t->foreignUlid('relationship_id')->constrained('relationships');
            $t->text('body');
            $t->boolean('shared')->default(false);
        });

        $this->make('payment_methods', function (Blueprint $t) {
            $t->foreignUlid('trainer_id')->constrained('trainer_profiles');
            $t->string('label');
            $t->text('instructions')->nullable();
            $t->string('qr_path')->nullable();
            $t->boolean('is_active')->default(true);
        });

        $this->make('packages', function (Blueprint $t) {
            $t->foreignUlid('trainer_id')->constrained('trainer_profiles');
            $t->string('name');
            $t->text('description')->nullable();
            $t->string('currency', 3)->default('NPR');
            $t->unsignedBigInteger('price_minor');
            $t->unsignedInteger('session_count')->default(0);
            $t->unsignedInteger('validity_days');
            $t->boolean('is_active')->default(true);
        });

        $this->make('client_invoices', function (Blueprint $t) {
            $t->foreignUlid('relationship_id')->constrained('relationships');
            $t->string('number')->unique();
            $t->json('terms'); // package snapshot
            $t->string('currency', 3);
            $t->unsignedBigInteger('amount_minor');
            $t->unsignedBigInteger('paid_minor')->default(0);
            $t->string('status', 16)->default('issued');
        });

        $this->make('payment_proofs', function (Blueprint $t) {
            $t->foreignUlid('invoice_id')->constrained('client_invoices');
            $t->unsignedBigInteger('amount_minor');
            $t->string('reference')->nullable();
            $t->date('paid_on');
            $t->string('proof_path');
            $t->string('status', 16)->default('submitted');
            $t->string('review_note')->nullable();
        });

        $this->make('payments', function (Blueprint $t) {
            $t->foreignUlid('invoice_id')->constrained('client_invoices');
            $t->foreignUlid('proof_id')->unique()->constrained('payment_proofs');
            $t->string('receipt_number')->unique();
            $t->unsignedBigInteger('amount_minor');
            $t->foreignId('verified_by')->constrained('users');
        });

        $this->make('commission_entries', function (Blueprint $t) {
            $t->foreignUlid('trainer_id')->constrained('trainer_profiles');
            $t->foreignUlid('payment_id')->unique()->constrained('payments');
            $t->unsignedBigInteger('base_minor');
            $t->unsignedInteger('rate_bps');
            $t->unsignedBigInteger('amount_minor');
            $t->string('currency', 3);
            $t->string('status', 12)->default('accrued');
        });

        $this->make('client_packages', function (Blueprint $t) {
            $t->foreignUlid('relationship_id')->constrained('relationships');
            $t->foreignUlid('invoice_id')->unique()->constrained('client_invoices');
            $t->string('name');
            $t->timestamp('starts_at');
            $t->timestamp('expires_at');
        });

        $this->make('credit_ledger', function (Blueprint $t) {
            $t->foreignUlid('client_package_id')->constrained('client_packages');
            $t->string('event', 10);
            $t->integer('delta');
            $t->string('source_key')->unique(); // exactly-once per cause
        });

        $this->make('availability_rules', function (Blueprint $t) {
            $t->foreignUlid('trainer_id')->constrained('trainer_profiles');
            $t->unsignedTinyInteger('weekday'); // 0 = Sunday
            $t->time('start_time');
            $t->time('end_time');
        });

        $this->make('appointments', function (Blueprint $t) {
            $t->foreignUlid('relationship_id')->constrained('relationships');
            $t->foreignUlid('trainer_id')->constrained('trainer_profiles');
            $t->timestamp('starts_at')->nullable();
            $t->timestamp('ends_at')->nullable();
            $t->string('mode', 10);
            $t->string('status', 12);
            $t->string('note')->nullable();
            $t->index(['trainer_id', 'starts_at', 'status']);
        });

        $this->make('messages', function (Blueprint $t) {
            $t->foreignUlid('relationship_id')->constrained('relationships');
            $t->foreignId('sender_id')->constrained('users');
            $t->text('body');
            $t->string('client_key', 64);
            $t->timestamp('read_at')->nullable();
            $t->unique(['sender_id', 'client_key']);
        });

        $this->make('notices', function (Blueprint $t) {
            $t->foreignId('user_id')->constrained('users');
            $t->string('title');
            $t->string('link')->nullable();
            $t->timestamp('read_at')->nullable();
        });
    }

    public function down(): void
    {
        foreach ([
            'notices', 'messages', 'appointments', 'availability_rules', 'credit_ledger', 'client_packages',
            'commission_entries', 'payments', 'payment_proofs', 'client_invoices', 'packages', 'payment_methods',
            'trainer_notes', 'checkins', 'goals', 'measurements', 'meals', 'foods', 'set_logs', 'workouts',
            'assignments', 'programs', 'exercises', 'audit_events', 'trainer_feature_overrides', 'plan_features',
            'features', 'invitations', 'relationships', 'platform_invoices', 'trainer_subscriptions',
            'platform_plans', 'client_profiles', 'trainer_profiles',
        ] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::table('users', fn (Blueprint $t) => $t->dropColumn(['role', 'status', 'phone']));
    }
};
