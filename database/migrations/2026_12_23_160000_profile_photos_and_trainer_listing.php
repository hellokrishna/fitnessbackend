<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A photo for every account, and the trainer's own choice to appear on the public website. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', fn (Blueprint $t) => $t->string('photo_path')->nullable());
        Schema::table('trainer_profiles', fn (Blueprint $t) => $t->boolean('listed')->default(false));
    }

    public function down(): void
    {
        Schema::table('users', fn (Blueprint $t) => $t->dropColumn('photo_path'));
        Schema::table('trainer_profiles', fn (Blueprint $t) => $t->dropColumn('listed'));
    }
};
