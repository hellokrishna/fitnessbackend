<?php

namespace Tests\Feature;

use App\Models\CatalogCategory;
use App\Models\Feature;
use App\Models\Food;
use App\Models\PlatformPlan;
use App\Models\TrainerProfile;
use App\Models\TrainerSubscription;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class TrainerFoodTest extends TestCase
{
    use RefreshDatabase;

    protected bool $seed = true;

    private function user(string $name, string $role): User
    {
        $user = new User(['name' => $name, 'email' => strtolower(str_replace(' ', '', $name)).uniqid().'@test.local', 'password' => 'long-password-123']);
        $user->role = $role;
        $user->email_verified_at = now();
        $user->save();

        return $user;
    }

    private function trainer(string $name): User
    {
        $user = $this->user($name, 'trainer');
        $trainer = TrainerProfile::create(['user_id' => $user->id, 'display_name' => $name, 'review_state' => 'approved', 'commercial_state' => 'active', 'timezone' => 'Asia/Kathmandu']);
        $plan = PlatformPlan::create(['name' => "Plan $name", 'billing_interval' => 'monthly', 'price_minor' => 1000]);
        TrainerSubscription::create(['trainer_id' => $trainer->id, 'plan_id' => $plan->id, 'state' => 'active',
            'starts_at' => now()->subDay(), 'ends_at' => now()->addYear(), 'terms' => ['client_limit' => null, 'grace_days' => 0]]);

        return $user->fresh();
    }

    private function admin(): User
    {
        return $this->user('Admin', 'super_admin')->fresh();
    }

    private function enableDiets(): void
    {
        Feature::where('key', 'nutrition.meal_templates')->update(['released' => true, 'default_enabled' => true]);
    }

    public function test_guests_cannot_create_a_trainer_food(): void
    {
        $this->postJson('/api/v1/trainer/foods', ['name' => 'Poha', 'serving_label' => '1 bowl'])->assertUnauthorized();
    }

    public function test_clients_are_forbidden_from_creating_a_trainer_food(): void
    {
        $this->actingAs($this->user('Ram', 'client'));

        $this->postJson('/api/v1/trainer/foods', ['name' => 'Poha', 'serving_label' => '1 bowl'])->assertForbidden();
    }

    public function test_trainer_food_requires_a_name_and_serving(): void
    {
        $this->actingAs($this->trainer('Tara'));

        $this->postJson('/api/v1/trainer/foods', [])->assertUnprocessable()
            ->assertJsonValidationErrors(['name', 'serving_label']);
    }

    public function test_trainer_creates_a_food_without_a_picture_and_a_new_type(): void
    {
        $trainer = $this->trainer('Tara');
        $this->actingAs($trainer);

        $this->postJson('/api/v1/trainer/food-categories', ['name' => 'Breakfast bowls'])->assertOk()
            ->assertJsonPath('name', 'Breakfast bowls');
        $food = $this->postJson('/api/v1/trainer/foods', [
            'name' => 'Vegetable poha', 'serving_label' => '1 bowl', 'category' => 'Breakfast bowls', 'kcal' => 280,
        ])->assertCreated()->assertJsonPath('name', 'Vegetable poha')->assertJsonPath('image_url', null)->json();

        $this->assertDatabaseHas('foods', ['id' => $food['id'], 'owner_user_id' => $trainer->id, 'category' => 'Breakfast bowls']);
        $this->assertTrue(CatalogCategory::where(['type' => 'foods', 'name' => 'Breakfast bowls'])->exists());
        $this->getJson('/api/v1/trainer/foods')->assertOk()->assertJsonFragment(['id' => $food['id'], 'name' => 'Vegetable poha']);
    }

    public function test_another_trainer_cannot_see_or_use_a_private_food(): void
    {
        $this->enableDiets();
        $owner = $this->trainer('Tara');
        $other = $this->trainer('Nima');
        $this->actingAs($owner);
        $id = $this->postJson('/api/v1/trainer/foods', ['name' => 'Sel roti', 'serving_label' => '1 piece'])->assertCreated()->json('id');

        $this->actingAs($other);
        $this->getJson('/api/v1/trainer/foods')->assertOk()->assertJsonMissing(['id' => $id]);
        $this->postJson('/api/v1/trainer/meal-templates', [
            'name' => 'Morning', 'sections' => [['title' => 'Breakfast', 'guidance' => 'Sel roti and tea', 'food_ids' => [$id]]],
        ])->assertUnprocessable();
    }

    public function test_trainer_can_type_breakfast_and_attach_their_own_food(): void
    {
        $this->enableDiets();
        $trainer = $this->trainer('Tara');
        $this->actingAs($trainer);
        $id = $this->postJson('/api/v1/trainer/foods', ['name' => 'Sel roti', 'serving_label' => '1 piece'])->assertCreated()->json('id');

        $this->postJson('/api/v1/trainer/meal-templates', [
            'name' => 'Local morning',
            'sections' => [['title' => 'Breakfast', 'guidance' => 'Two sel roti, one boiled egg and milk.', 'food_ids' => [$id]]],
        ])->assertCreated()->assertJsonPath('sections.0.title', 'Breakfast')
            ->assertJsonPath('sections.0.foods.0', 'Sel roti (1 piece)');
        $this->getJson('/api/v1/trainer/meal-templates')->assertOk()->assertJsonFragment(['id' => $id, 'name' => 'Sel roti']);
    }

    public function test_super_admin_lists_a_trainer_food_and_adds_a_photo_later(): void
    {
        Storage::fake('local');
        $trainer = $this->trainer('Tara');
        $this->actingAs($trainer);
        $id = $this->postJson('/api/v1/trainer/foods', ['name' => 'Sel roti', 'serving_label' => '1 piece', 'category' => 'Snacks'])->assertCreated()->json('id');

        $this->actingAs($this->admin());
        $listed = collect($this->getJson('/api/v1/admin/catalog/foods?q=Sel roti')->assertOk()->json('data'))->firstWhere('id', $id);
        $this->assertSame('Tara', $listed['created_by']);
        $this->assertNull($listed['image_url']);

        $url = $this->post("/api/v1/admin/catalog-image/foods/{$id}", ['image' => UploadedFile::fake()->image('roti.png', 40, 40)],
            ['Accept' => 'application/json'])->assertOk()->json('image_url');
        $this->assertNotNull($url);
        $this->get($url)->assertOk();
        $this->assertNotNull(Food::find($id)->getAttributes()['image_path']);
    }

    public function test_super_admin_cannot_manage_a_trainee_custom_food(): void
    {
        $client = $this->user('Ram', 'client');
        $food = Food::create(['name' => 'Home pickle', 'serving_label' => '1 spoon', 'owner_user_id' => $client->id, 'source' => 'Entered by trainee']);
        $this->actingAs($this->admin());

        $this->getJson('/api/v1/admin/catalog/foods?q=Home pickle')->assertOk()->assertJsonMissing(['id' => $food->id]);
        $this->post("/api/v1/admin/catalog-image/foods/{$food->id}", ['image' => UploadedFile::fake()->image('a.png', 40, 40)],
            ['Accept' => 'application/json'])->assertNotFound();
    }

    public function test_sharing_a_trainer_food_makes_it_available_to_every_trainer(): void
    {
        $owner = $this->trainer('Tara');
        $other = $this->trainer('Nima');
        $this->actingAs($owner);
        $id = $this->postJson('/api/v1/trainer/foods', ['name' => 'Sel roti', 'serving_label' => '1 piece', 'category' => 'Snacks'])->assertCreated()->json('id');

        $this->actingAs($this->admin());
        $this->postJson("/api/v1/admin/catalog/foods/{$id}", [
            'name' => 'Sel roti', 'serving_label' => '1 piece', 'category' => 'Snacks', 'source' => 'Entered by trainer',
            'status' => 'published', 'share' => true,
        ])->assertOk();
        $this->assertNull(Food::find($id)->owner_user_id);

        $this->actingAs($other);
        $this->getJson('/api/v1/trainer/foods')->assertOk()->assertJsonFragment(['id' => $id]);
    }
}
