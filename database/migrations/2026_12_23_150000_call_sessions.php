<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** In-app voice and video calls. Only the connection details are stored; audio and video are never recorded. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('call_sessions', function (Blueprint $t) {
            $t->ulid('id')->primary();
            $t->foreignUlid('relationship_id')->constrained('relationships');
            $t->foreignId('caller_id')->constrained('users');
            $t->string('mode', 10);
            $t->string('status', 12)->index();
            $t->mediumText('offer')->nullable();
            $t->mediumText('answer')->nullable();
            $t->timestamp('answered_at')->nullable();
            $t->timestamp('ended_at')->nullable();
            // Each side checks in while on the call, so a closed tab cannot leave a call open.
            $t->timestamp('caller_seen_at')->nullable();
            $t->timestamp('callee_seen_at')->nullable();
            $t->timestamps();
            $t->index(['relationship_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('call_sessions');
    }
};
