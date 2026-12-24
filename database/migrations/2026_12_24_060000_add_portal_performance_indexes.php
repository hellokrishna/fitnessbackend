<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Index the tenant/owner first, then the filters and ordering used by portal queries. */
    private const INDEXES = [
        'relationships' => [
            'relationships_trainer_status_created_idx' => ['trainer_id', 'status', 'created_at'],
            'relationships_client_status_idx' => ['client_id', 'status'],
        ],
        'workouts' => [
            'workouts_relationship_date_status_idx' => ['relationship_id', 'scheduled_date', 'status'],
            'workouts_relationship_completed_idx' => ['relationship_id', 'completed_at'],
            'workouts_assignment_sequence_status_idx' => ['assignment_id', 'sequence_index', 'status'],
            'workouts_client_date_sequence_idx' => ['client_id', 'scheduled_date', 'sequence_index'],
        ],
        'assignments' => [
            'assignments_relationship_status_idx' => ['relationship_id', 'status'],
        ],
        'meal_template_assignments' => [
            'meal_assignments_relationship_status_idx' => ['relationship_id', 'status'],
        ],
        'trainer_subscriptions' => [
            'subscriptions_trainer_state_ends_idx' => ['trainer_id', 'state', 'ends_at'],
        ],
        'commission_statements' => [
            'commission_trainer_status_due_idx' => ['trainer_id', 'status', 'due_on'],
        ],
        'notices' => [
            'notices_user_read_idx' => ['user_id', 'read_at'],
        ],
        'measurements' => [
            'measurements_client_date_idx' => ['client_id', 'measured_on'],
        ],
    ];

    public function up(): void
    {
        foreach (self::INDEXES as $table => $indexes) {
            Schema::table($table, function (Blueprint $blueprint) use ($indexes) {
                foreach ($indexes as $name => $columns) {
                    $blueprint->index($columns, $name);
                }
            });
        }
    }

    public function down(): void
    {
        foreach (self::INDEXES as $table => $indexes) {
            // InnoDB may replace an implicit foreign-key index with a composite index.
            // Restore an owner index before dropping the composites if nothing else covers that FK.
            if (in_array(Schema::getConnection()->getDriverName(), ['mysql', 'mariadb'], true)) {
                $remaining = collect(Schema::getIndexes($table))->reject(fn ($index) => isset($indexes[$index['name']]));
                foreach (collect($indexes)->map(fn ($columns) => $columns[0])->unique() as $owner) {
                    if (! $remaining->contains(fn ($index) => ($index['columns'][0] ?? null) === $owner)) {
                        Schema::table($table, fn (Blueprint $blueprint) => $blueprint->index($owner));
                    }
                }
            }
            Schema::table($table, function (Blueprint $blueprint) use ($indexes) {
                foreach (array_keys($indexes) as $name) {
                    $blueprint->dropIndex($name);
                }
            });
        }
    }
};
