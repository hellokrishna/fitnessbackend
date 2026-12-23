<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Trainers whose payment was confirmed before confirmation also approved the profile. */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('trainer_profiles')
            ->whereIn('review_state', ['draft', 'submitted', 'under_review'])
            ->whereIn('id', DB::table('platform_invoices')->where('status', 'paid')->select('trainer_id'))
            ->update(['review_state' => 'approved', 'review_note' => null]);
    }

    public function down(): void {}
};
