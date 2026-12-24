<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('machines', function (Blueprint $table) {
            $table->foreignUlid('trainer_id')->nullable()->constrained('trainer_profiles'); // null = global
            $table->index(['trainer_id', 'status', 'name']);
        });
    }

    public function down(): void
    {
        Schema::table('machines', function (Blueprint $table) {
            $table->dropConstrainedForeignId('trainer_id');
            $table->dropIndex(['trainer_id', 'status', 'name']);
        });
    }
};
