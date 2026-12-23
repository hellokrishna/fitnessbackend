<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['exercises', 'machines', 'foods'] as $table) {
            Schema::table($table, fn (Blueprint $t) => $t->string('image_path')->nullable());
        }
        Schema::table('exercises', fn (Blueprint $t) => $t->string('category', 60)->change());
        Schema::table('foods', fn (Blueprint $t) => $t->string('category', 60)->nullable());

        Schema::create('catalog_categories', function (Blueprint $t) {
            $t->ulid('id')->primary();
            $t->string('type', 10); // exercises | machines | foods
            $t->string('name', 60);
            $t->timestamps();
            $t->unique(['type', 'name']);
        });

        // What the seeder has already added, so a renamed or deleted item never comes back.
        Schema::create('catalog_seeds', function (Blueprint $t) {
            $t->string('key', 100)->primary();
            $t->ulid('item_id')->nullable();
        });

        $rows = ['exercises' => ['strength', 'cardio', 'mobility', 'other'],
            'machines' => DB::table('machines')->whereNotNull('category')->distinct()->pluck('category')->all()];
        foreach ($rows as $type => $names) {
            foreach (collect($names)->filter()->unique(fn ($n) => Str::lower($n)) as $name) {
                DB::table('catalog_categories')->insert(['id' => (string) Str::ulid(), 'type' => $type, 'name' => $name,
                    'created_at' => now(), 'updated_at' => now()]);
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('catalog_seeds');
        Schema::dropIfExists('catalog_categories');
        Schema::table('foods', fn (Blueprint $t) => $t->dropColumn('category'));
        foreach (['exercises', 'machines', 'foods'] as $table) {
            Schema::table($table, fn (Blueprint $t) => $t->dropColumn('image_path'));
        }
    }
};
