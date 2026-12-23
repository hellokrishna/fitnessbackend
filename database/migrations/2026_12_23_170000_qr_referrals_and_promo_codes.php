<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Each trainer's permanent QR, client referrals with their discount, and trainer promo codes. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('trainer_profiles', function (Blueprint $t) {
            $t->string('join_code', 12)->nullable()->unique();
            $t->unsignedTinyInteger('referral_percent')->default(0);
        });
        Schema::table('relationships', function (Blueprint $t) {
            $t->string('referral_code', 12)->nullable()->unique();
            $t->ulid('referred_by')->nullable()->index();
        });
        Schema::create('promo_codes', function (Blueprint $t) {
            $t->ulid('id')->primary();
            $t->ulid('trainer_id');
            $t->string('code', 20);
            $t->unsignedTinyInteger('percent');
            $t->ulid('package_id')->nullable();
            $t->unsignedInteger('max_uses')->nullable();
            $t->date('expires_on')->nullable();
            $t->boolean('is_active')->default(true);
            $t->timestamps();
            $t->unique(['trainer_id', 'code']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('promo_codes');
        Schema::table('relationships', function (Blueprint $t) {
            $t->dropUnique(['referral_code']);
            $t->dropIndex(['referred_by']);
            $t->dropColumn(['referral_code', 'referred_by']);
        });
        Schema::table('trainer_profiles', function (Blueprint $t) {
            $t->dropUnique(['join_code']);
            $t->dropColumn(['join_code', 'referral_percent']);
        });
    }
};
