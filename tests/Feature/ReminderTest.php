<?php

namespace Tests\Feature;

use App\Domain\Coaching;
use App\Domain\Reminders;
use App\Models\Appointment;
use App\Models\ClientProfile;
use App\Models\Notice;
use App\Models\Program;
use App\Models\Relationship;
use App\Models\TrainerProfile;
use App\Models\User;
use App\Models\Workout;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class ReminderTest extends TestCase
{
    use RefreshDatabase;

    private Relationship $rel;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-23 06:00:00', 'UTC')); // 11:45 in Kathmandu
        $user = function (string $name, string $role) {
            $user = new User(['name' => $name, 'email' => strtolower($name).'@test.local', 'password' => 'long-password-123']);
            $user->role = $role;
            $user->save();

            return $user;
        };
        $trainer = TrainerProfile::create(['user_id' => $user('Tara', 'trainer')->id, 'display_name' => 'Tara', 'timezone' => 'Asia/Kathmandu']);
        $client = ClientProfile::create(['user_id' => $user('Ram', 'client')->id, 'timezone' => 'Asia/Kathmandu']);
        $this->rel = Relationship::create(['trainer_id' => $trainer->id, 'client_id' => $client->id, 'status' => 'active', 'started_at' => now()]);
    }

    private function workout(string $title, string $date): Workout
    {
        $program = Program::create(['trainer_id' => $this->rel->trainer_id, 'name' => 'Strength', 'days' => [], 'progression' => 'calendar']);
        $assignment = \App\Models\Assignment::create(['relationship_id' => $this->rel->id, 'program_id' => $program->id, 'program_version' => 1,
            'name' => 'Strength', 'progression' => 'calendar', 'start_date' => $date]);

        return Workout::create(['assignment_id' => $assignment->id, 'relationship_id' => $this->rel->id, 'client_id' => $this->rel->client_id,
            'sequence_index' => 0, 'title' => $title, 'exercises' => [], 'scheduled_date' => $date]);
    }

    private function titles(int $userId): array
    {
        return Notice::where('user_id', $userId)->pluck('title')->all();
    }

    public function test_a_missed_workout_alerts_client_and_trainer_once_when_the_day_ends(): void
    {
        $yesterday = $this->workout('Legs', '2026-12-22');
        $this->workout('Ancient', '2026-11-01');
        $this->workout('Today', '2026-12-23');

        $this->assertSame(2, Reminders::missedWorkouts());
        $this->assertSame(0, Reminders::missedWorkouts());

        $this->assertSame('scheduled', $yesterday->fresh()->status); // still open during the grace day
        $this->assertSame(['Missed workout: Legs'], $this->titles($this->rel->client->user_id));
        $this->assertSame(['Ram missed a workout: Legs'], $this->titles($this->rel->trainer->user_id));
        $this->assertSame(1, Coaching::markMissed()); // only the old one, without another alert
        $this->assertCount(1, $this->titles($this->rel->trainer->user_id));
    }

    public function test_a_missed_workout_is_emailed_to_both_and_each_can_be_dismissed(): void
    {
        $this->seed();
        config(['mail.default' => 'array']);
        TrainerProfile::query()->update(['review_state' => 'approved', 'commercial_state' => 'active']);
        $plan = \App\Models\PlatformPlan::create(['name' => 'Test', 'billing_interval' => 'monthly', 'price_minor' => 1000]);
        \App\Models\TrainerSubscription::create(['trainer_id' => $this->rel->trainer_id, 'plan_id' => $plan->id, 'state' => 'active',
            'starts_at' => now(), 'ends_at' => now()->addYear(), 'terms' => ['client_limit' => null, 'grace_days' => 0]]);
        $this->workout('Legs', '2026-12-22');

        Reminders::missedWorkouts();
        app(\App\Domain\Account\Notifier::class)->process();

        $subjects = app('mailer')->getSymfonyTransport()->messages()->map(fn ($m) => $m->getOriginalMessage()->getSubject())->all();
        $this->assertEqualsCanonicalizing(['Nexis: Missed workout: Legs', 'Nexis: Ram missed a workout: Legs'], $subjects);

        $client = $this->rel->client->user;
        $other = Notice::where('user_id', $this->rel->trainer->user_id)->sole();
        $this->actingAs($client)->postJson('/api/v1/notifications/read', ['id' => $other->id])->assertNoContent();
        $this->assertNull($other->fresh()->read_at); // nobody can mark another person's notice
        $mine = Notice::where('user_id', $client->id)->sole();
        $this->postJson('/api/v1/notifications/read', ['id' => $mine->id])->assertNoContent();
        $this->assertNotNull($mine->fresh()->read_at);
    }

    public function test_the_phone_notification_names_the_client_and_the_workout_only_for_missed_and_skipped(): void
    {
        $text = fn (string $title, string $link) => \App\Domain\Account\Notifier::pushText(new Notice(['title' => $title, 'link' => $link]));

        $this->assertSame(['title' => 'Missed workout', 'body' => 'Ram missed a workout: Legs'], $text('Ram missed a workout: Legs', '/trainer/clients/1/log'));
        $this->assertSame('Ram skipped a set in: Legs', $text('Ram skipped a set in: Legs', '/trainer/clients/1/log')['body']);
        $this->assertSame('Tap to view it in Nexis.', $text('Ram sent you a message', '/trainer/messages')['body']);
    }

    public function test_the_trainer_hears_about_skips_straight_away(): void
    {
        $workout = $this->workout('Legs', '2026-12-23');
        $workout->update(['exercises' => [['exercise_id' => 'x', 'name' => 'Squat', 'tracking_type' => 'strength', 'sets' => 3]]]);
        $client = $this->rel->client->user;

        foreach ([0, 1] as $set) {
            $this->actingAs($client)->putJson("/api/v1/client/workouts/{$workout->id}/sets/0/$set", ['status' => 'skipped', 'client_request_id' => "s$set"])->assertSuccessful();
        }
        $this->actingAs($client)->postJson("/api/v1/client/workouts/{$workout->id}/finish", ['action' => 'skip', 'note' => 'Sore'])->assertOk();

        $this->assertEqualsCanonicalizing(['Ram skipped a set in: Legs', 'Ram skipped a workout: Legs'], $this->titles($this->rel->trainer->user_id));
    }

    public function test_workout_and_gym_session_reminders_go_out_once(): void
    {
        $this->workout('Push day', '2026-12-23');
        $this->workout('Tomorrow', '2026-12-24');
        Appointment::create(['relationship_id' => $this->rel->id, 'trainer_id' => $this->rel->trainer_id, 'starts_at' => now()->addMinutes(45),
            'ends_at' => now()->addMinutes(105), 'mode' => 'in_person', 'status' => 'confirmed']);

        $this->assertSame(['workouts' => 1, 'sessions' => 2, 'missed' => 0], Reminders::run());
        $this->assertSame(['workouts' => 0, 'sessions' => 0, 'missed' => 0], Reminders::run());

        $this->assertEqualsCanonicalizing(["Today's workout: Push day", 'Gym session at 12:30 PM'], $this->titles($this->rel->client->user_id));
        $this->assertSame(['Gym session at 12:30 PM with Ram'], $this->titles($this->rel->trainer->user_id));
    }
}
