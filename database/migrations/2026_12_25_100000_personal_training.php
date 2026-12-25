<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $mysql = in_array(DB::getDriverName(), ['mysql', 'mariadb'], true);
        if ($mysql) {
            Schema::table('workouts', function (Blueprint $t) {
                $t->dropForeign(['assignment_id']);
                $t->dropForeign(['relationship_id']);
            });
        }
        Schema::table('workouts', function (Blueprint $t) {
            $t->ulid('assignment_id')->nullable()->change();
            $t->ulid('relationship_id')->nullable()->change();
            $t->string('source', 12)->default('trainer');
            $t->index(['client_id', 'source', 'scheduled_date']);
        });
        if ($mysql) {
            Schema::table('workouts', function (Blueprint $t) {
                $t->foreign('assignment_id')->references('id')->on('assignments');
                $t->foreign('relationship_id')->references('id')->on('relationships');
            });
        }
        Schema::create('personal_meal_plans', function (Blueprint $t) {
            $t->ulid('id')->primary();
            $t->foreignUlid('client_id')->constrained('client_profiles');
            $t->date('planned_on');
            $t->string('meal_type', 12);
            $t->json('items');
            $t->foreignUlid('meal_id')->nullable()->constrained('meals')->nullOnDelete();
            $t->timestamp('logged_at')->nullable();
            $t->timestamps();
            $t->index(['client_id', 'planned_on']);
        });
    }

    public function down(): void
    {
        // Do not silently destroy personal training history during a rollback.
        if (DB::table('workouts')->whereNull('assignment_id')->exists()
            || DB::table('personal_meal_plans')->exists()) {
            throw new RuntimeException('Export personal workouts and meal plans before rolling back.');
        }
        $mysql = in_array(DB::getDriverName(), ['mysql', 'mariadb'], true);
        if ($mysql) {
            Schema::table('workouts', function (Blueprint $t) {
                $t->dropForeign(['assignment_id']);
                $t->dropForeign(['relationship_id']);
            });
        }
        Schema::dropIfExists('personal_meal_plans');
        Schema::table('workouts', function (Blueprint $t) {
            $t->dropIndex(['client_id', 'source', 'scheduled_date']);
            $t->dropColumn('source');
            $t->ulid('assignment_id')->nullable(false)->change();
            $t->ulid('relationship_id')->nullable(false)->change();
        });
        if ($mysql) {
            Schema::table('workouts', function (Blueprint $t) {
                $t->foreign('assignment_id')->references('id')->on('assignments');
                $t->foreign('relationship_id')->references('id')->on('relationships');
            });
        }
    }
};
