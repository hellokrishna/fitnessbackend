<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Reward points: clients earn them with their trainer, trainers earn them by inviting other trainers. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('point_entries', function (Blueprint $t) {
            $t->ulid('id')->primary();
            $t->ulid('owner_id')->index(); // a relationship (client points) or a trainer profile (trainer points)
            $t->integer('delta');
            $t->string('reason', 80);
            $t->string('ref', 60)->index(); // what caused it, e.g. workout:{id}
            $t->string('key', 80)->unique(); // exactly-once per change
            $t->timestamps();
        });
        Schema::table('trainer_profiles', function (Blueprint $t) {
            $t->boolean('rewards_on')->default(false);
            $t->unsignedSmallInteger('points_workout')->default(10);
            $t->unsignedSmallInteger('points_referral')->default(100);
            $t->unsignedSmallInteger('points_purchase')->default(50);
            $t->string('trainer_code', 12)->nullable()->unique();
            $t->ulid('referred_by_trainer')->nullable()->index();
        });
        Schema::table('platform_invoices', function (Blueprint $t) {
            $t->unsignedInteger('points_used')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('platform_invoices', fn (Blueprint $t) => $t->dropColumn('points_used'));
        Schema::table('trainer_profiles', function (Blueprint $t) {
            $t->dropUnique(['trainer_code']);
            $t->dropIndex(['referred_by_trainer']);
            $t->dropColumn(['rewards_on', 'points_workout', 'points_referral', 'points_purchase', 'trainer_code', 'referred_by_trainer']);
        });
        Schema::dropIfExists('point_entries');
    }
};
