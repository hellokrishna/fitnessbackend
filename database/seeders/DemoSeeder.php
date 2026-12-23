<?php

namespace Database\Seeders;

use App\Models\ClientProfile;
use App\Models\PlatformPlan;
use App\Models\TrainerProfile;
use App\Models\TrainerSubscription;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Storage;

/** Local testing only. Refuses to run anywhere else. Prices and nutrient values are sample data. */
class DemoSeeder extends Seeder
{
    public function run(): void
    {
        abort_unless(app()->environment('local'), 1, 'DemoSeeder only runs in the local environment.');

        $make = function (string $role, string $name, string $email) {
            $user = User::firstOrNew(['email' => $email]);
            $user->fill(['name' => $name, 'password' => 'demo-password-123']);
            $user->role = $role;
            $user->email_verified_at = now();
            $user->save();

            return $user;
        };

        $make('super_admin', 'Demo Admin', 'admin@demo.local');
        $trainerUser = $make('trainer', 'Demo Trainer', 'trainer@demo.local');
        $clientUser = $make('client', 'Demo Trainee', 'client@demo.local');
        ClientProfile::firstOrCreate(['user_id' => $clientUser->id]);

        $trainer = TrainerProfile::updateOrCreate(['user_id' => $trainerUser->id], [
            'display_name' => 'Demo Trainer', 'bio' => 'Sample profile for local testing.', 'specialties' => 'Strength',
            'review_state' => 'approved', 'commercial_state' => 'active',
        ]);
        $plan = PlatformPlan::firstOrCreate(['name' => 'Demo plan'], [
            'billing_interval' => 'monthly', 'price_minor' => 59900, 'onboarding_fee_minor' => 50000, 'commission_bps' => 200,
        ]);
        TrainerSubscription::firstOrCreate(['trainer_id' => $trainer->id], [
            'plan_id' => $plan->id, 'state' => 'active', 'starts_at' => now(), 'ends_at' => now()->addMonth(),
            'terms' => $plan->only(['name', 'billing_interval', 'currency', 'price_minor', 'onboarding_fee_minor', 'commission_bps', 'client_limit', 'grace_days']),
        ]);

        // Sample public trainers with generated portraits, so the website carousel has something to show.
        $photo = function (User $user, int $number) {
            if (! $user->photo_path) {
                $path = "avatars/{$user->id}/demo.jpg";
                Storage::disk('local')->put($path, file_get_contents(__DIR__."/demo-photos/trainer-$number.jpg"));
                $user->forceFill(['photo_path' => $path])->save();
            }
        };
        $photo($trainerUser, 2);
        $trainer->update(['listed' => true, 'specialties' => 'Strength, Muscle gain', 'experience' => '6 years coaching',
            'bio' => 'Sample profile: structured strength programs that fit a busy week.']);

        foreach ([
            [1, 'Asha Demo', 'asha@demo.local', 'Fat loss, Conditioning', '8 years coaching', 'Sample profile: friendly, habit-first coaching for lasting fat loss.'],
            [3, 'Maya Demo', 'maya@demo.local', 'Mobility, Posture', '10 years coaching', 'Sample profile: move without stiffness, at your own pace.'],
            [4, 'Rajan Demo', 'rajan@demo.local', 'Strength, Sports performance', '12 years coaching', 'Sample profile: barbell basics to competition preparation.'],
        ] as [$number, $name, $email, $specialties, $experience, $bio]) {
            $user = $make('trainer', $name, $email);
            $photo($user, $number);
            $extra = TrainerProfile::updateOrCreate(['user_id' => $user->id], [
                'display_name' => $name, 'bio' => $bio, 'specialties' => $specialties, 'experience' => $experience,
                'review_state' => 'approved', 'commercial_state' => 'active', 'listed' => true,
            ]);
            TrainerSubscription::firstOrCreate(['trainer_id' => $extra->id], [
                'plan_id' => $plan->id, 'state' => 'active', 'starts_at' => now(), 'ends_at' => now()->addYear(),
                'terms' => $plan->only(['name', 'billing_interval', 'currency', 'price_minor', 'onboarding_fee_minor', 'commission_bps', 'client_limit', 'grace_days']),
            ]);
        }
    }
}
