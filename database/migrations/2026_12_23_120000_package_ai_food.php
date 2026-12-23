<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Premium packages include AI calorie estimates from food photos. Copied to the client's package when bought. */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['packages', 'client_packages'] as $table) {
            Schema::table($table, fn (Blueprint $t) => $t->boolean('ai_food')->default(false));
        }
    }

    public function down(): void
    {
        foreach (['packages', 'client_packages'] as $table) {
            Schema::table($table, fn (Blueprint $t) => $t->dropColumn('ai_food'));
        }
    }
};
