<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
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
        $this->make('account_securities', function (Blueprint $t) {
            $t->foreignId('user_id')->unique()->constrained();
            $t->text('totp_secret')->nullable(); // encrypted
            $t->timestamp('totp_confirmed_at')->nullable();
            $t->unsignedBigInteger('totp_last_step')->nullable();
            $t->json('recovery_codes')->nullable(); // sha256 hashes
            $t->string('google_sub')->nullable()->unique();
            $t->string('verified_phone', 20)->nullable()->index();
            $t->boolean('password_set')->default(true);
            $t->string('terms_version', 40)->nullable();
            $t->string('privacy_version', 40)->nullable();
        });

        $this->make('closure_requests', function (Blueprint $t) {
            $t->foreignId('user_id')->constrained();
            $t->string('reason', 1000)->nullable();
            $t->string('status', 12)->default('pending')->index(); // pending | approved | rejected | cancelled
            $t->string('admin_note')->nullable();
            $t->foreignId('handled_by')->nullable()->constrained('users');
            $t->timestamp('handled_at')->nullable();
        });

        $this->make('notification_preferences', function (Blueprint $t) {
            $t->foreignId('user_id')->unique()->constrained();
            $t->boolean('email')->default(true);
            $t->boolean('push')->default(true);
            $t->boolean('sms')->default(false);
            $t->string('quiet_start', 5)->nullable();
            $t->string('quiet_end', 5)->nullable();
            $t->string('timezone', 64)->default('Asia/Kathmandu');
        });

        $this->make('push_subscriptions', function (Blueprint $t) {
            $t->foreignId('user_id')->constrained();
            $t->string('endpoint_hash', 64)->unique();
            $t->text('endpoint');
            $t->string('public_key');
            $t->string('auth_token');
            $t->string('session_hash', 64)->nullable()->index();
        });

        $this->make('notice_deliveries', function (Blueprint $t) {
            $t->foreignUlid('notice_id')->constrained('notices')->cascadeOnDelete();
            $t->foreignId('user_id')->constrained();
            $t->string('channel', 8);
            $t->string('dedupe_key', 40)->unique();
            $t->string('status', 10)->default('pending'); // pending | sending | sent | failed | skipped
            $t->boolean('essential')->default(false);
            $t->unsignedTinyInteger('attempts')->default(0);
            $t->timestamp('next_attempt_at')->nullable();
            $t->string('last_error')->nullable();
            $t->timestamp('sent_at')->nullable();
            $t->index(['status', 'next_attempt_at']);
        });

        $this->make('message_attachments', function (Blueprint $t) {
            $t->foreignUlid('message_id')->unique()->constrained('messages')->cascadeOnDelete();
            $t->string('kind', 8); // image | file | voice
            $t->string('path');
            $t->string('original_name');
            $t->string('mime', 100);
            $t->unsignedBigInteger('size');
            $t->unsignedInteger('duration_seconds')->nullable();
        });

        $this->make('chat_blocks', function (Blueprint $t) {
            $t->foreignUlid('relationship_id')->constrained('relationships');
            $t->foreignId('blocker_id')->constrained('users');
            $t->unique(['relationship_id', 'blocker_id']);
        });

        $this->make('abuse_reports', function (Blueprint $t) {
            $t->foreignUlid('relationship_id')->constrained('relationships');
            $t->foreignId('reporter_id')->constrained('users');
            $t->foreignUlid('message_id')->nullable()->constrained('messages')->nullOnDelete();
            $t->string('reason', 20);
            $t->string('details', 1000)->nullable();
            $t->string('status', 10)->default('open')->index();
            $t->string('resolution')->nullable();
            $t->foreignId('handled_by')->nullable()->constrained('users');
        });

        $this->make('platform_settings', function (Blueprint $t) {
            $t->string('key', 60)->unique();
            $t->mediumText('value')->nullable();
        });

        // Registries seeded before this module existed: these keys could not have been switched on by choice yet.
        DB::table('features')->whereIn('key', require config_path('released/account.php'))->where('released', false)
            ->update(['released' => true, 'default_enabled' => true]);
    }

    public function down(): void
    {
        foreach (['platform_settings', 'abuse_reports', 'chat_blocks', 'message_attachments', 'notice_deliveries',
            'push_subscriptions', 'notification_preferences', 'closure_requests', 'account_securities'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
