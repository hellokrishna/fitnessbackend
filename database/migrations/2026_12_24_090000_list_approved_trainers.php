<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Approved trainers appear on the public website unless an administrator already removed them. */
return new class extends Migration
{
    public function up(): void
    {
        $hidden = DB::table('audit_events')->where('action', 'trainer.unlisted')->pluck('subject_id');
        DB::table('trainer_profiles')
            ->where('review_state', 'approved')
            ->when($hidden->isNotEmpty(), fn ($query) => $query->whereNotIn('id', $hidden))
            ->update(['listed' => true]);
    }

    public function down(): void {}
};
