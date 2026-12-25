<?php

namespace Database\Seeders;

use App\Models\Feature;
use Illuminate\Database\Seeder;

/** Safe for every environment: the feature registry and the starter catalog. No users or prices. */
class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        // released = a real working implementation exists. Everything else stays visibly unavailable.
        $released = ['client.checkins', 'workout.rest_timer', 'schedule.client_self_booking'];
        foreach (glob(config_path('released/*.php')) as $file) {
            $released = array_merge($released, require $file);
        }
        $keys = [
            'AI' => ['ai.workout_assistant', 'ai.food_recognition', 'ai.progress_summary', 'ai.smart_rescheduling', 'ai.performance_suggestions',
                'ai.voice_to_workout', 'ai.smart_client_alerts', 'ai.template_recommendations', 'ai.personalized_reminders', 'ai.automated_reports', 'ai.equipment_filtering'],
            'Optional' => ['client.checkins', 'client.habit_tracking', 'workout.advanced_progression', 'workout.rest_timer', 'workout.offline_logging',
                'nutrition.meal_templates', 'nutrition.photo_logging', 'progress.photo_tracking', 'progress.advanced_analytics', 'schedule.recurring_appointments',
                'schedule.client_self_booking', 'attendance.client_checkin', 'reports.advanced', 'reports.pdf_export'],
            'Communication' => ['communication.voice_messages', 'communication.voice_calls', 'communication.video_calls', 'communication.email',
                'communication.whatsapp_share', 'notifications.push', 'notifications.sms'],
            'Integration' => ['integration.machine_data'],
        ];
        foreach ($keys as $category => $list) {
            foreach ($list as $key) {
                $feature = Feature::firstOrNew(['key' => $key]);
                $feature->fill(['category' => $category, 'released' => in_array($key, $released),
                    'label' => ucfirst(str_replace('_', ' ', explode('.', $key)[1]))]);
                // Newly released features start on; AI is opt-in by plan or per-trainer override.
                if (! $feature->exists || ($feature->released && ! $feature->getOriginal('released'))) {
                    $feature->default_enabled = $feature->released && $category !== 'AI';
                }
                $feature->save();
            }
        }

        $this->call(CatalogSeeder::class);
        $this->call(FitnessPlanSeeder::class);
    }
}
