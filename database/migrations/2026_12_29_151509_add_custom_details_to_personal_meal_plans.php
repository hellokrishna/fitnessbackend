<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('personal_meal_plans', function (Blueprint $table) {
            $table->string('title', 120)->nullable();
            $table->string('planned_time', 5)->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('personal_meal_plans', function (Blueprint $table) {
            $table->dropColumn(['title', 'planned_time']);
        });
    }
};
