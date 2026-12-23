<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The meals the trainer set for each date of a published program, copied so later program edits do not change them. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('assignments', fn (Blueprint $t) => $t->json('meals')->nullable());
    }

    public function down(): void
    {
        Schema::table('assignments', fn (Blueprint $t) => $t->dropColumn('meals'));
    }
};