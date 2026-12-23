<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** An online coaching package can carry a workout program and a diet plan, assigned once payment is verified. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('packages', function (Blueprint $t) {
            $t->ulid('program_id')->nullable();
            $t->ulid('meal_template_id')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('packages', fn (Blueprint $t) => $t->dropColumn(['program_id', 'meal_template_id']));
    }
};
