<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Compensating records: receipts are never edited or deleted.
        Schema::create('payment_reversals', function (Blueprint $t) {
            $t->ulid('id')->primary();
            $t->foreignUlid('payment_id')->constrained('payments');
            $t->foreignUlid('invoice_id')->constrained('client_invoices');
            $t->foreignUlid('trainer_id')->constrained('trainer_profiles');
            $t->string('number')->unique();
            $t->string('type', 10); // refund | reversal
            $t->unsignedBigInteger('amount_minor');
            $t->string('currency', 3);
            $t->string('reason');
            $t->date('refunded_on');
            $t->unsignedInteger('credits_removed')->default(0);
            $t->string('request_key', 64);
            $t->foreignId('actor_id')->constrained('users');
            $t->timestamps();
            $t->unique(['payment_id', 'request_key']);
            $t->index(['trainer_id', 'created_at']);
        });

        Schema::table('client_invoices', function (Blueprint $t) {
            $t->string('void_reason')->nullable();
            $t->timestamp('voided_at')->nullable();
        });

        Schema::create('commission_statements', function (Blueprint $t) {
            $t->ulid('id')->primary();
            $t->foreignUlid('trainer_id')->constrained('trainer_profiles');
            $t->string('number')->unique();
            $t->string('currency', 3);
            $t->date('period_start');
            $t->date('period_end');
            $t->unsignedBigInteger('amount_minor');
            $t->string('status', 12)->default('issued')->index(); // issued | submitted | settled
            $t->date('due_on');
            $t->string('reference')->nullable();
            $t->string('proof_path')->nullable();
            $t->string('review_note')->nullable();
            $t->timestamp('submitted_at')->nullable();
            $t->timestamp('settled_at')->nullable();
            $t->foreignId('generated_by')->constrained('users');
            $t->foreignId('settled_by')->nullable()->constrained('users');
            $t->timestamps();
        });

        // A payment now has one accrual plus one negative entry per reversal.
        Schema::table('commission_entries', function (Blueprint $t) {
            $t->index('payment_id', 'commission_entries_payment_idx');
            $t->dropUnique(['payment_id']);
            $t->bigInteger('base_minor')->change();
            $t->bigInteger('amount_minor')->change();
            $t->foreignUlid('reversal_id')->nullable()->unique()->constrained('payment_reversals');
            $t->foreignUlid('statement_id')->nullable()->constrained('commission_statements');
        });

        Schema::table('platform_invoices', function (Blueprint $t) {
            // One automatic renewal invoice per subscription period, however often the job runs.
            $t->ulid('renews_subscription_id')->nullable()->unique();
        });

        Schema::create('reminder_logs', function (Blueprint $t) {
            $t->ulid('id')->primary();
            $t->string('key', 120)->unique();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('reminder_logs');
        Schema::table('platform_invoices', fn (Blueprint $t) => $t->dropColumn('renews_subscription_id'));
        Schema::table('commission_entries', function (Blueprint $t) {
            $t->dropConstrainedForeignId('reversal_id');
            $t->dropConstrainedForeignId('statement_id');
        });
        Schema::dropIfExists('commission_statements');
        Schema::table('client_invoices', fn (Blueprint $t) => $t->dropColumn(['void_reason', 'voided_at']));
        Schema::dropIfExists('payment_reversals');
    }
};
