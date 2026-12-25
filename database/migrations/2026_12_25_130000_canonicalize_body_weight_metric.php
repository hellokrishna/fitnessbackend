<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Older body-weight rows used the short name "weight". */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('measurements')->whereIn('metric', ['weight', 'Weight', 'body_weight', 'body weight'])
            ->update(['metric' => 'Body weight']);
    }

    public function down(): void {}
};
