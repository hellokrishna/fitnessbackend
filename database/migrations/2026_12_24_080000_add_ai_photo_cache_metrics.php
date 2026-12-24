<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['ai_requests', 'smart_ai_notes'] as $name) {
            Schema::table($name, fn (Blueprint $table) => $table->boolean('cache_hit')->default(false));
        }
        Schema::table('ai_consents', fn (Blueprint $table) => $table->uuid('cache_epoch')->nullable());
        Schema::table('smart_ai_notes', fn (Blueprint $table) => $table->index(['type', 'created_at'], 'smart_ai_type_created_idx'));
    }

    public function down(): void
    {
        Schema::table('ai_consents', fn (Blueprint $table) => $table->dropColumn('cache_epoch'));
        Schema::table('smart_ai_notes', fn (Blueprint $table) => $table->dropIndex('smart_ai_type_created_idx'));
        foreach (['ai_requests', 'smart_ai_notes'] as $name) {
            Schema::table($name, fn (Blueprint $table) => $table->dropColumn('cache_hit'));
        }
    }
};
