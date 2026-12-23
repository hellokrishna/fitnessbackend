<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The Nexis Smart AI subscription a trainee buys from the platform, and what the AI made for them. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('smart_ai_subscriptions', function (Blueprint $t) {
            $t->ulid('id')->primary();
            $t->foreignUlid('client_id')->constrained('client_profiles');
            $t->unsignedBigInteger('amount_minor');
            $t->char('currency', 3);
            $t->date('paid_on');
            $t->string('reference', 100)->nullable();
            $t->string('proof_path');
            $t->string('status', 12)->index(); // submitted | active | rejected | ended
            $t->string('review_note')->nullable();
            $t->foreignId('reviewed_by')->nullable()->constrained('users');
            $t->timestamp('reviewed_at')->nullable();
            $t->timestamp('starts_at')->nullable();
            $t->timestamp('expires_at')->nullable();
            $t->timestamps();
        });

        Schema::create('smart_ai_notes', function (Blueprint $t) {
            $t->ulid('id')->primary();
            $t->foreignUlid('client_id')->constrained('client_profiles');
            $t->string('type', 10); // food | workout | diet | coach
            $t->text('question')->nullable();
            $t->json('output')->nullable();
            $t->string('status', 10); // pending | ready | saved | removed
            $t->timestamps();
            $t->index(['client_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('smart_ai_notes');
        Schema::dropIfExists('smart_ai_subscriptions');
    }
};
