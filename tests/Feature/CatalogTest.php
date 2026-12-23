<?php

namespace Tests\Feature;

use App\Models\CatalogCategory;
use App\Models\Exercise;
use App\Models\Food;
use App\Models\Machine;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class CatalogTest extends TestCase
{
    use RefreshDatabase;

    protected bool $seed = true;

    private function admin(): User
    {
        $user = new User(['name' => 'Admin', 'email' => 'catalog-admin@example.com', 'password' => 'password-123456']);
        $user->role = 'super_admin';
        $user->email_verified_at = now();
        $user->save();

        return $user->fresh();
    }

    public function test_every_seeded_item_has_a_picture_and_category(): void
    {
        $this->seed();

        foreach ([Exercise::class, Machine::class, Food::class] as $model) {
            $this->assertGreaterThan(0, $model::count());
            foreach ($model::all() as $item) {
                $this->assertNotNull($item->category, $item->name);
                $this->get($item->image_url)->assertOk()->assertHeader('Content-Type', 'image/jpeg');
            }
        }
    }

    public function test_seeding_again_keeps_what_the_administrator_changed(): void
    {
        $this->seed();
        $count = Food::count();
        Food::where('name', 'Banana')->first()->delete();
        Food::where('name', 'Apple')->update(['name' => 'Red apple']);

        $this->seed();

        $this->assertSame($count - 1, Food::count());
        $this->assertFalse(Food::whereIn('name', ['Banana', 'Apple'])->exists());
    }

    public function test_administrator_manages_items_pictures_and_categories(): void
    {
        Storage::fake('local');
        $this->seed();
        $this->actingAs($this->admin());
        $food = Food::where('name', 'Banana')->first();

        $url = $this->post("/api/v1/admin/catalog-image/foods/{$food->id}", ['image' => UploadedFile::fake()->image('a.png', 40, 40)],
            ['Accept' => 'application/json'])->assertOk()->json('image_url');
        $this->assertNotSame($food->image_url, $url);
        $this->get($url)->assertOk();

        $fruit = CatalogCategory::where(['type' => 'foods', 'name' => 'Fruit'])->first();
        $this->deleteJson("/api/v1/admin/categories/{$fruit->id}")->assertStatus(409);
        $this->postJson("/api/v1/admin/categories/{$fruit->id}", ['name' => 'Fresh fruit'])->assertOk();
        $this->assertSame('Fresh fruit', $food->fresh()->category);

        $new = $this->postJson('/api/v1/admin/categories', ['type' => 'exercises', 'name' => 'Yoga'])->assertCreated()->json();
        $this->deleteJson("/api/v1/admin/categories/{$new['id']}")->assertNoContent();

        $this->deleteJson("/api/v1/admin/catalog/foods/{$food->id}")->assertOk()->assertJson(['archived' => false]);
        $this->assertNull(Food::find($food->id));
    }
}
