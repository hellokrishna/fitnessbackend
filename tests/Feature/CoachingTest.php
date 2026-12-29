<?php

namespace Tests\Feature;

use App\Models\Appointment;
use App\Models\AuditEvent;
use App\Models\ClientProfile;
use App\Models\Exercise;
use App\Models\Feature;
use App\Models\Food;
use App\Models\MealPhoto;
use App\Models\PlatformPlan;
use App\Models\ProgressPhoto;
use App\Models\Relationship;
use App\Models\TrainerProfile;
use App\Models\TrainerSubscription;
use App\Models\User;
use App\Models\Workout;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class CoachingTest extends TestCase
{
    use RefreshDatabase;

    protected bool $seed = true;

    private const KEYS = ['client.habit_tracking', 'progress.photo_tracking', 'progress.advanced_analytics', 'nutrition.photo_logging',
        'nutrition.meal_templates', 'schedule.recurring_appointments', 'attendance.client_checkin'];

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Carbon::setTestNow(Carbon::parse('2026-12-23 06:00:00', 'UTC')); // 11:45 in Kathmandu
    }

    private function user(string $role): User
    {
        $user = new User(['name' => ucfirst($role).' '.uniqid(), 'email' => uniqid().'@test.local', 'password' => 'long-password-123']);
        $user->role = $role;
        $user->email_verified_at = now();
        $user->save();

        return $user;
    }

    private function trainer(): User
    {
        $user = $this->user('trainer');
        $trainer = TrainerProfile::create(['user_id' => $user->id, 'display_name' => $user->name, 'review_state' => 'approved', 'commercial_state' => 'active', 'timezone' => 'Asia/Kathmandu']);
        $plan = PlatformPlan::create(['name' => 'Test', 'billing_interval' => 'monthly', 'price_minor' => 1000]);
        TrainerSubscription::create(['trainer_id' => $trainer->id, 'plan_id' => $plan->id, 'state' => 'active', 'starts_at' => now(), 'ends_at' => now()->addYear(),
            'terms' => ['client_limit' => null, 'grace_days' => 0]]);

        return $user;
    }

    private function client(User $trainer, array $consent = []): array
    {
        $user = $this->user('client');
        $client = ClientProfile::create(['user_id' => $user->id]);
        $rel = Relationship::create($consent + ['trainer_id' => $trainer->trainer->id, 'client_id' => $client->id, 'status' => 'active',
            'started_at' => now()->subDay(), 'share_nutrition' => true, 'share_progress' => true, 'share_limitations' => true]);

        return [$user, $rel];
    }

    private function as(User $user): static
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs($user->fresh());
    }

    private function enable(): void
    {
        Feature::whereIn('key', self::KEYS)->update(['released' => true, 'default_enabled' => true]);
    }

    private function image(string $name = 'a.jpg'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='));
    }

    public function test_module_features_are_released_and_gated(): void
    {
        foreach (self::KEYS as $key) {
            $this->assertTrue((bool) Feature::where('key', $key)->value('released'), $key);
        }
        $trainer = $this->trainer();
        [$client, $rel] = $this->client($trainer);
        Feature::whereIn('key', self::KEYS)->update(['default_enabled' => false]);

        $this->as($client)->getJson('/api/v1/client/habits')->assertForbidden();
        $this->as($client)->getJson('/api/v1/client/analytics')->assertForbidden();
        $this->as($client)->getJson('/api/v1/client/meal-guidance')->assertForbidden();
        // Sharing needs the trainer's feature; keeping a private photo does not.
        $this->as($client)->post('/api/v1/client/photos', ['photo' => $this->image(), 'angle' => 'front', 'taken_on' => '2026-12-23', 'share' => '1'], ['Accept' => 'application/json'])->assertForbidden();
        $this->as($client)->post('/api/v1/client/photos', ['photo' => $this->image(), 'angle' => 'front', 'taken_on' => '2026-12-23'], ['Accept' => 'application/json'])->assertCreated()->assertJsonPath('shared', false);
        $this->as($trainer)->getJson("/api/v1/trainer/clients/{$rel->id}/habits")->assertForbidden();
        $this->as($trainer)->getJson('/api/v1/trainer/meal-templates')->assertForbidden();
        $this->as($trainer)->postJson('/api/v1/trainer/series', ['relationship_id' => $rel->id, 'starts_at' => now()->addDay()->toIso8601String(),
            'minutes' => 60, 'mode' => 'online', 'frequency' => 'weekly', 'occurrences' => 3])->assertForbidden();
        $this->as($client)->getJson('/api/v1/trainer/leave')->assertForbidden();
    }

    public function test_habits_are_logged_by_the_owning_client_only(): void
    {
        $this->enable();
        $trainer = $this->trainer();
        [$client, $rel] = $this->client($trainer);
        [$other] = $this->client($trainer);
        $habit = $this->as($trainer)->postJson("/api/v1/trainer/clients/{$rel->id}/habits", ['title' => 'Walk', 'weekdays' => [1, 3]])->assertCreated()->json('id');

        $log = ['logged_on' => '2026-12-23', 'status' => 'partial'];
        $this->as($client)->postJson("/api/v1/client/habits/$habit/log", $log)->assertSuccessful();
        $this->as($client)->postJson("/api/v1/client/habits/$habit/log", ['status' => 'complete'] + $log)->assertSuccessful();
        $this->as($client)->getJson('/api/v1/client/habits')->assertOk()->assertJsonCount(1, 'habits.0.logs')->assertJsonPath('habits.0.logs.0.status', 'complete');
        $this->as($client)->postJson("/api/v1/client/habits/$habit/log", ['logged_on' => '2026-12-30', 'status' => 'complete'])->assertStatus(422);
        $this->as($other)->postJson("/api/v1/client/habits/$habit/log", $log)->assertNotFound();
        $this->as($this->trainer())->getJson("/api/v1/trainer/clients/{$rel->id}/habits")->assertNotFound();
        $this->as($this->trainer())->postJson("/api/v1/trainer/habits/$habit", ['title' => 'x', 'weekdays' => [1]])->assertNotFound();
    }

    public function test_progress_photos_are_private_until_shared_and_revocable(): void
    {
        $this->enable();
        $trainer = $this->trainer();
        $stranger = $this->trainer();
        [$client, $rel] = $this->client($trainer);
        $id = $this->as($client)->post('/api/v1/client/photos', ['photo' => $this->image(), 'angle' => 'front', 'taken_on' => '2026-12-23'], ['Accept' => 'application/json'])
            ->assertCreated()->assertJsonPath('shared', false)->assertJsonMissingPath('path')->json('id');
        $path = ProgressPhoto::find($id)->path;
        Storage::disk('local')->assertExists($path);

        $this->as($client)->get("/api/v1/photos/$id/file")->assertOk();
        $this->as($trainer)->getJson("/api/v1/photos/$id/file")->assertNotFound();
        $this->as($trainer)->getJson("/api/v1/trainer/clients/{$rel->id}/photos")->assertOk()->assertJsonCount(0, 'photos');

        $this->as($client)->postJson("/api/v1/client/photos/$id/share", ['share' => true])->assertOk()->assertJsonPath('shared', true);
        $this->as($trainer)->get("/api/v1/photos/$id/file")->assertOk();
        $this->as($trainer)->getJson("/api/v1/trainer/clients/{$rel->id}/photos")->assertJsonCount(1, 'photos');
        $this->as($stranger)->getJson("/api/v1/photos/$id/file")->assertNotFound();

        $rel->update(['share_progress' => false]);
        $this->as($trainer)->getJson("/api/v1/photos/$id/file")->assertNotFound();
        $rel->update(['share_progress' => true]);
        $this->as($client)->postJson("/api/v1/client/photos/$id/share", ['share' => false])->assertOk();
        $this->as($trainer)->getJson("/api/v1/photos/$id/file")->assertNotFound();

        // A reconnection does not revive an earlier share.
        $this->as($client)->postJson("/api/v1/client/photos/$id/share", ['share' => true]);
        $rel->update(['started_at' => now()->addHour()]);
        $this->as($trainer)->getJson("/api/v1/photos/$id/file")->assertNotFound();

        [$intruder] = $this->client($trainer);
        $this->as($intruder)->deleteJson("/api/v1/client/photos/$id")->assertNotFound();
        $this->as($client)->deleteJson("/api/v1/client/photos/$id")->assertNoContent();
        Storage::disk('local')->assertMissing($path);
    }

    public function test_meal_photos_follow_nutrition_consent_and_are_purged(): void
    {
        $this->enable();
        $trainer = $this->trainer();
        [$client, $rel] = $this->client($trainer);
        $food = Food::create(['name' => 'Dal', 'serving_label' => 'bowl', 'source' => 'test']);
        $meal = fn () => $this->as($client)->postJson('/api/v1/client/meals', ['eaten_on' => '2026-12-23', 'meal_type' => 'lunch',
            'items' => [['food_id' => $food->id, 'servings' => 1]]])->json('id');
        $upload = fn (string $m) => $this->as($client)->post("/api/v1/client/meals/$m/photos", ['photo' => $this->image()], ['Accept' => 'application/json'])->assertCreated()->json('id');

        $first = $meal();
        $photo = $upload($first);
        $this->as($trainer)->get("/api/v1/meal-photos/$photo/file")->assertOk();
        $rel->update(['share_nutrition' => false]);
        $this->as($trainer)->getJson("/api/v1/meal-photos/$photo/file")->assertNotFound();
        $this->as($trainer)->getJson("/api/v1/trainer/clients/{$rel->id}/meal-photos")->assertExactJson([]);

        $path = MealPhoto::find($photo)->path;
        $this->as($client)->deleteJson("/api/v1/client/meals/$first/with-photos")->assertNoContent();
        Storage::disk('local')->assertMissing($path);

        // Deleting through the original endpoint is cleaned up on the next listing.
        $second = $meal();
        $orphan = MealPhoto::find($upload($second))->path;
        $this->as($client)->deleteJson("/api/v1/client/meals/$second")->assertNoContent();
        $this->as($client)->getJson('/api/v1/client/meal-photos')->assertExactJson([]);
        Storage::disk('local')->assertMissing($orphan);
    }

    public function test_meal_guidance_is_snapshotted_and_scoped(): void
    {
        $this->enable();
        $trainer = $this->trainer();
        [$client, $rel] = $this->client($trainer);
        [$other] = $this->client($this->trainer());
        $food = Food::create(['name' => 'Curd', 'serving_label' => 'cup', 'source' => 'test']);
        $body = ['name' => 'Balanced', 'sections' => [['title' => 'Breakfast', 'guidance' => 'Include protein', 'food_ids' => [$food->id]]]];
        $template = $this->as($trainer)->postJson('/api/v1/trainer/meal-templates', $body)->assertCreated()->json('id');
        $assignment = $this->as($trainer)->postJson("/api/v1/trainer/meal-templates/$template/assign", ['relationship_id' => $rel->id])->assertSuccessful()->json('id');
        $this->as($trainer)->postJson("/api/v1/trainer/meal-templates/$template", ['name' => 'Changed'] + $body)->assertOk();

        $this->as($client)->getJson('/api/v1/client/meal-guidance')->assertOk()->assertJsonPath('0.snapshot.name', 'Balanced')
            ->assertJsonPath('0.snapshot.sections.0.foods.0', 'Curd (cup)');
        $this->as($client)->postJson("/api/v1/client/meal-guidance/$assignment/acknowledge")->assertOk();
        $this->as($other)->postJson("/api/v1/client/meal-guidance/$assignment/acknowledge")->assertNotFound();
        $this->as($this->trainer())->postJson("/api/v1/trainer/meal-templates/$template/assign", ['relationship_id' => $rel->id])->assertNotFound();
    }

    public function test_trainer_can_assign_a_structured_custom_diet_to_a_trainee(): void
    {
        $this->enable();
        $trainer = $this->trainer();
        [$client, $rel] = $this->client($trainer);
        $body = ['name' => 'Custom meal plan', 'sections' => [['title' => 'Breakfast', 'time' => '08:00',
            'items' => [['name' => 'Homemade oats', 'portion' => '1 bowl', 'kcal' => 230, 'protein_g' => 9]]]]];

        $url = "/api/v1/trainer/clients/{$rel->id}/custom-diet";
        $this->as($this->trainer())->postJson($url, $body)->assertNotFound();
        $this->as($trainer)->postJson($url, $body)->assertCreated()->assertJsonPath('snapshot.sections.0.items.0.portion', '1 bowl');
        $this->as($client)->getJson('/api/v1/client/meal-guidance')->assertOk()->assertJsonPath('0.snapshot.sections.0.time', '08:00')
            ->assertJsonPath('0.snapshot.sections.0.items.0.name', 'Homemade oats')->assertJsonPath('0.snapshot.sections.0.items.0.kcal', 230);
    }

    public function test_health_records_are_encrypted_consented_and_audited(): void
    {
        $trainer = $this->trainer();
        [$client, $rel] = $this->client($trainer, ['share_limitations' => false]);
        $id = $this->as($client)->post('/api/v1/client/health', ['type' => 'allergy', 'title' => 'Peanut allergy', 'details' => 'Carries medication',
            'file' => UploadedFile::fake()->create('clearance.pdf', 20, 'application/pdf')], ['Accept' => 'application/json'])
            ->assertCreated()->assertJsonPath('has_file', true)->assertJsonMissingPath('file_path')->json('id');
        $raw = DB::table('health_records')->where('id', $id)->first();
        $this->assertStringNotContainsString('Peanut', $raw->title);
        $this->assertStringNotContainsString('medication', $raw->details);

        $this->as($trainer)->getJson("/api/v1/trainer/clients/{$rel->id}/health")->assertOk()->assertJsonPath('records', null);
        $this->as($trainer)->getJson("/api/v1/health/$id/file")->assertNotFound();
        $rel->update(['share_limitations' => true]);
        $this->as($trainer)->getJson("/api/v1/trainer/clients/{$rel->id}/health")->assertJsonPath('records.0.title', 'Peanut allergy');
        $this->as($trainer)->get("/api/v1/health/$id/file")->assertOk();
        foreach (['health_record.viewed', 'health_record.file_opened'] as $action) {
            $this->assertTrue(AuditEvent::where('action', $action)->where('actor_id', $trainer->id)->exists(), $action);
        }
        $this->as($this->trainer())->getJson("/api/v1/health/$id/file")->assertNotFound();
        [$intruder] = $this->client($trainer);
        $this->as($intruder)->getJson("/api/v1/health/$id/file")->assertNotFound();
        $this->as($intruder)->deleteJson("/api/v1/client/health/$id")->assertNotFound();
        $this->as($client)->deleteJson("/api/v1/client/health/$id")->assertNoContent();
    }

    public function test_machine_mapping_and_csv_import(): void
    {
        $admin = $this->user('super_admin');
        $exercise = Exercise::where('name', 'Leg press')->first();
        $this->as($admin)->postJson('/api/v1/admin/machines', ['name' => 'Leg sled', 'status' => 'published', 'exercise_ids' => [$exercise->id]])
            ->assertCreated()->assertJsonPath('exercises.0.name', 'Leg press');
        $this->as($admin)->postJson('/api/v1/admin/machines', ['name' => 'Leg sled', 'status' => 'published', 'exercise_ids' => []])->assertStatus(422);
        $this->as($this->trainer())->getJson('/api/v1/trainer/machines')->assertOk()->assertJsonFragment(['name' => 'Leg sled']);
        $this->as($this->trainer())->getJson('/api/v1/admin/machines')->assertForbidden();

        $csv = "name,category,tracking_type\nHack squat,strength,strength\nBack squat,strength,strength\nHack squat,strength,strength\nBad,flying,strength\n";
        $send = fn (string $url, array $extra = []) => $this->as($admin)->post($url, ['file' => UploadedFile::fake()->createWithContent('e.csv', $csv)] + $extra, ['Accept' => 'application/json']);
        $send('/api/v1/admin/import/exercises/preview')->assertOk()->assertJsonPath('ready', 1)->assertJsonPath('duplicates', 2)->assertJsonPath('invalid', 1)
            ->assertJsonPath('rows.3.line', 5);
        $this->assertFalse(Exercise::where('name', 'Hack squat')->exists());
        $send('/api/v1/admin/import/exercises', ['status' => 'published'])->assertOk()->assertJsonPath('imported', 1);
        $send('/api/v1/admin/import/exercises', ['status' => 'published'])->assertOk()->assertJsonPath('imported', 0);
        $csv = "name,nope\nx,y\n";
        $send('/api/v1/admin/import/foods/preview')->assertStatus(422);
    }

    public function test_recurring_sessions_leave_and_cancellation(): void
    {
        $this->enable();
        $trainer = $this->trainer();
        [$client, $rel] = $this->client($trainer);
        $start = Carbon::parse('2026-12-28 04:00:00', 'UTC');
        $body = ['relationship_id' => $rel->id, 'starts_at' => $start->toIso8601String(), 'minutes' => 60, 'mode' => 'in_person', 'frequency' => 'weekly', 'occurrences' => 4];

        $this->as($trainer)->postJson('/api/v1/trainer/leave', ['starts_on' => '2027-01-04', 'ends_on' => '2027-01-04'])->assertCreated()->assertJsonPath('affected', 0);
        $this->as($trainer)->postJson('/api/v1/trainer/series', $body)->assertStatus(422)->assertJsonValidationErrors('conflicts');
        $this->assertSame(0, Appointment::count());
        $series = $this->as($trainer)->postJson('/api/v1/trainer/series', $body + ['skip_conflicts' => true])->assertCreated()->assertJsonPath('created', 3)->json('series_id');
        $this->as($trainer)->postJson('/api/v1/trainer/series', $body + ['skip_conflicts' => true])->assertStatus(422); // all clash

        // The existing booking endpoint also respects leave.
        $this->as($trainer)->postJson('/api/v1/appointments', ['relationship_id' => $rel->id, 'starts_at' => '2027-01-04T05:00:00Z', 'minutes' => 30, 'mode' => 'online'])
            ->assertStatus(422)->assertJsonPath('message', 'The trainer is on leave on that date.');

        $second = Appointment::where('series_id', $series)->orderBy('starts_at')->skip(1)->first();
        [$intruder] = $this->client($trainer);
        $this->as($intruder)->postJson("/api/v1/appointment-series/$series/cancel", ['from_appointment_id' => $second->id])->assertNotFound();
        $this->as($client)->postJson("/api/v1/appointment-series/$series/cancel", ['from_appointment_id' => $second->id])->assertOk()->assertJsonPath('cancelled', 2);
        $this->assertSame(1, Appointment::where('series_id', $series)->where('status', 'confirmed')->count());
    }

    public function test_self_check_in_waits_for_trainer_confirmation(): void
    {
        $this->enable();
        $trainer = $this->trainer();
        [$client, $rel] = $this->client($trainer);
        $appointment = Appointment::create(['relationship_id' => $rel->id, 'trainer_id' => $rel->trainer_id, 'starts_at' => now()->addMinutes(10),
            'ends_at' => now()->addMinutes(70), 'mode' => 'in_person', 'status' => 'confirmed']);

        $this->as($client)->getJson('/api/v1/client/sessions')->assertOk()->assertJsonPath('sessions.0.can_check_in', true);
        $checkin = $this->as($client)->postJson("/api/v1/client/appointments/{$appointment->id}/checkin")->assertCreated()->json('id');
        $this->assertSame('confirmed', $appointment->fresh()->status); // not attendance yet
        $this->as($this->trainer())->postJson("/api/v1/trainer/checkins/$checkin", ['decision' => 'confirm'])->assertNotFound();
        $this->as($trainer)->getJson('/api/v1/trainer/checkins')->assertOk()->assertJsonCount(1);
        $this->as($trainer)->postJson("/api/v1/trainer/checkins/$checkin", ['decision' => 'confirm'])->assertStatus(409); // not started

        Carbon::setTestNow(now()->addMinutes(20));
        $this->as($trainer)->postJson("/api/v1/trainer/checkins/$checkin", ['decision' => 'confirm', 'consume_credit' => true])
            ->assertOk()->assertJsonPath('status', 'confirmed')->assertJsonPath('credit_consumed', false);
        $this->assertSame('completed', $appointment->fresh()->status);
        $this->as($trainer)->postJson("/api/v1/trainer/checkins/$checkin", ['decision' => 'reject'])->assertStatus(409);
    }

    public function test_builder_phase_clone_and_assignment_lifecycle_with_analytics(): void
    {
        $this->enable();
        $trainer = $this->trainer();
        [$client, $rel] = $this->client($trainer);
        $exercise = Exercise::where('name', 'Bench press')->first();
        $day = fn (int $offset, array $extra) => ['title' => "D$offset", 'day_offset' => $offset,
            'exercises' => [['exercise_id' => $exercise->id, 'sets' => 1, 'reps' => '8'] + $extra]];
        $program = $this->as($trainer)->postJson('/api/v1/trainer/builder/programs', ['name' => 'P', 'progression' => 'calendar',
            'days' => [$day(2, ['phase' => 'cooldown']), $day(0, ['phase' => 'warmup', 'load' => 40, 'load_unit' => 'lb', 'notes' => 'slow'])]])
            ->assertSuccessful()->assertJsonPath('days.0.exercises.0.phase', 'warmup')->assertJsonPath('days.1.exercises.0.phase', 'cooldown')
            ->assertJsonPath('days.0.exercises.0.load_unit', 'lb')->assertJsonPath('days.0.exercises.0.notes', 'slow')->json('id');
        $this->as($trainer)->postJson("/api/v1/trainer/programs/$program/clone")->assertCreated()->assertJsonPath('name', 'P (copy)')->assertJsonPath('days.0.exercises.0.phase', 'warmup');
        $this->as($this->trainer())->postJson("/api/v1/trainer/programs/$program/clone")->assertNotFound();

        $assignment = $this->as($trainer)->postJson("/api/v1/trainer/programs/$program/assign", ['relationship_id' => $rel->id, 'start_date' => '2026-12-23'])->assertSuccessful()->json('id');
        [$first, $second] = Workout::where('assignment_id', $assignment)->orderBy('sequence_index')->get()->all();
        $log = fn (string $w, int $load) => $this->as($client)->putJson("/api/v1/client/workouts/$w/sets/0/0",
            ['status' => 'completed', 'client_request_id' => uniqid(), 'reps' => 5, 'load' => $load, 'load_unit' => 'kg']);
        $log($first->id, 50)->assertSuccessful();
        $this->as($client)->postJson("/api/v1/client/workouts/{$first->id}/finish", ['action' => 'complete'])->assertOk();

        $this->as($trainer)->postJson("/api/v1/trainer/assignments/$assignment", ['action' => 'resume'])->assertStatus(409);
        $this->as($this->trainer())->postJson("/api/v1/trainer/assignments/$assignment", ['action' => 'pause'])->assertNotFound();
        $this->as($trainer)->postJson("/api/v1/trainer/assignments/$assignment", ['action' => 'pause'])->assertOk();
        Carbon::setTestNow(now()->addDays(3));
        $log($second->id, 60)->assertStatus(409); // paused
        $this->as($trainer)->postJson("/api/v1/trainer/assignments/$assignment", ['action' => 'resume'])->assertOk();
        $this->assertSame('2026-12-28', $second->fresh()->scheduled_date->toDateString());
        $this->assertSame('2026-12-23', $first->fresh()->scheduled_date->toDateString());
        $this->as($trainer)->postJson("/api/v1/trainer/assignments/$assignment", ['action' => 'cancel'])->assertOk();
        $this->assertSame('cancelled', $second->fresh()->status);
        $this->assertSame('completed', $first->fresh()->status);

        foreach (['/api/v1/client/analytics', "/api/v1/trainer/clients/{$rel->id}/analytics"] as $url) {
            $this->as($url[8] === 'c' ? $client : $trainer)->getJson($url)->assertOk()->assertJsonPath('0.unit', 'kg')
                ->assertJsonPath('0.personal_best.value', 50)->assertJsonPath('0.best_total.value', 250);
        }
        $this->as($this->trainer())->getJson("/api/v1/trainer/clients/{$rel->id}/analytics")->assertNotFound();
        $this->as($trainer)->getJson("/api/v1/trainer/clients/{$rel->id}/assignments")->assertOk()->assertJsonPath('0.status', 'cancelled');
    }
}
