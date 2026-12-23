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
        $this->make('ai_requests', function (Blueprint $t) {
            $t->foreignUlid('trainer_id')->constrained('trainer_profiles');
            $t->foreignId('user_id')->constrained('users'); // caller
            $t->foreignUlid('client_id')->nullable()->constrained('client_profiles');
            $t->foreignUlid('relationship_id')->nullable()->constrained('relationships');
            $t->string('feature', 60);
            $t->string('state', 16)->default('queued');
            $t->text('input')->nullable(); // encrypted parameters, never photos
            $t->longText('output')->nullable(); // encrypted provider draft
            $t->longText('approved_output')->nullable(); // encrypted human-approved content
            $t->string('provider')->nullable();
            $t->string('model')->nullable();
            $t->string('prompt_version', 20);
            $t->unsignedInteger('tokens_in')->nullable();
            $t->unsignedInteger('tokens_out')->nullable();
            $t->unsignedInteger('latency_ms')->nullable();
            $t->string('error_code', 60)->nullable();
            $t->string('idempotency_key', 64);
            $t->string('input_hash', 64);
            $t->string('quota_period', 7);
            $t->string('quota_state', 10)->default('reserved'); // reserved | committed | released
            $t->string('image_path')->nullable(); // temporary, deleted after processing
            $t->string('published_type', 40)->nullable(); // AI-origin record of what approval created
            $t->string('published_id', 26)->nullable();
            $t->foreignId('reviewed_by')->nullable()->constrained('users');
            $t->timestamp('reviewed_at')->nullable();
            $t->unique(['user_id', 'idempotency_key']);
            $t->index(['trainer_id', 'created_at']);
            $t->index(['feature', 'state']);
        });

        $this->make('ai_usage', function (Blueprint $t) {
            $t->foreignUlid('trainer_id')->constrained('trainer_profiles');
            $t->string('period', 7);
            $t->unsignedInteger('used')->default(0);
            $t->unique(['trainer_id', 'period']);
        });

        $this->make('ai_quotas', function (Blueprint $t) {
            $t->string('scope', 10); // default | plan | trainer
            $t->string('scope_id', 26)->default('');
            $t->unsignedInteger('monthly_limit');
            $t->unique(['scope', 'scope_id']);
        });

        $this->make('ai_consents', function (Blueprint $t) {
            $t->foreignUlid('client_id')->constrained('client_profiles');
            $t->string('purpose', 20); // coaching_data | food_photo | reminders
            $t->timestamp('granted_at')->nullable();
            $t->timestamp('revoked_at')->nullable();
            $t->unique(['client_id', 'purpose']);
        });

        $this->make('ai_reminders', function (Blueprint $t) {
            $t->foreignUlid('relationship_id')->constrained('relationships');
            $t->foreignUlid('ai_request_id')->constrained('ai_requests');
            $t->string('window_start', 5);
            $t->string('window_end', 5);
            $t->json('weekdays');
            $t->string('message', 200);
            $t->boolean('active')->default(true);
            $t->date('last_sent_on')->nullable();
        });
    }

    public function down(): void
    {
        foreach (['ai_reminders', 'ai_consents', 'ai_quotas', 'ai_usage', 'ai_requests'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
