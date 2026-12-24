<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('smart_ai_notes', function (Blueprint $table) {
            $table->string('model', 120)->nullable();
            $table->unsignedInteger('tokens_in')->nullable();
            $table->unsignedInteger('tokens_out')->nullable();
            $table->unsignedInteger('latency_ms')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('smart_ai_notes', fn (Blueprint $table) => $table->dropColumn(['model', 'tokens_in', 'tokens_out', 'latency_ms']));
    }
};
