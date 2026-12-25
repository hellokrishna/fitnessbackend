<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A trainer invite can be accepted as a trainer or a trainee. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('client_profiles', function (Blueprint $t) {
            $t->ulid('referred_by_trainer')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('client_profiles', function (Blueprint $t) {
            $t->dropIndex(['referred_by_trainer']);
            $t->dropColumn('referred_by_trainer');
        });
    }
};
