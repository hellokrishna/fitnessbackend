<?php

namespace Database\Seeders;

use App\Models\ClientProfile;
use App\Models\Food;
use App\Models\PlatformPlan;
use App\Models\TrainerProfile;
use App\Models\TrainerSubscription;
use App\Models\User;
use Illuminate\Database\Seeder;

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
        $clientUser = $make('client', 'Demo Client', 'client@demo.local');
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

        foreach ([['Cooked rice (sample)', '100 g', 130, 2.7, 28, 0.3], ['Dal, cooked (sample)', '1 bowl', 180, 11, 28, 3], ['Boiled egg (sample)', '1 egg', 78, 6, 0.6, 5]] as $f) {
            Food::firstOrCreate(['name' => $f[0], 'owner_user_id' => null],
                ['serving_label' => $f[1], 'kcal' => $f[2], 'protein_g' => $f[3], 'carbs_g' => $f[4], 'fat_g' => $f[5], 'source' => 'Unverified demo data']);
        }
    }
}
