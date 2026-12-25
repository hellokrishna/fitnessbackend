<?php

namespace App\Domain\Account;

use App\Models\AccountSecurity;
use App\Models\HealthRecord;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use ZipArchive;

/**
 * A copy of the signed-in person's own data. Tables are listed explicitly and every query is scoped to the
 * user. A trainer's export never includes what clients logged; a client's never includes private trainer notes.
 */
class AccountExport
{
    /** Internal columns that are credentials or server file locations. */
    private const HIDDEN = ['password', 'remember_token', 'token_hash', 'path', 'proof_path', 'qr_path', 'file_path', 'video_path', 'image_path', 'photo_path'];

    /** Server path => name inside the archive. */
    private array $files = [];

    public function zip(User $user): string
    {
        $this->files = [];
        $data = $this->account($user) + match ($user->role) {
            'client' => $this->client($user),
            'trainer' => $this->trainer($user),
            default => ['audit_events' => $this->rows('audit_events', fn ($q) => $q->where('actor_id', $user->id))],
        };

        $path = tempnam(sys_get_temp_dir(), 'nexis-export-');
        $zip = new ZipArchive;
        abort_unless($zip->open($path, ZipArchive::OVERWRITE) === true, 500, 'The export could not be created.');
        $zip->addFromString('data.json', json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $zip->addFromString('README.txt', "Nexis Personal Trainer data export for {$user->email}, created ".now()->toIso8601String()
            ." (UTC).\ndata.json holds your records; files/ holds uploads you made. Money is in minor units (paisa).\n");
        foreach ($this->files as $source => $name) {
            if (Storage::disk('local')->exists($source)) {
                $zip->addFile(Storage::disk('local')->path($source), "files/$name");
            }
        }
        $zip->close();

        return $path;
    }

    private function rows(string $table, \Closure $scope): array
    {
        if (! Schema::hasTable($table)) {
            return [];
        }
        $query = DB::table($table);
        $scope($query);

        return $query->get()->map(function ($row) use ($table) {
            $row = (array) $row;
            foreach (['path', 'proof_path', 'qr_path', 'file_path', 'video_path'] as $column) {
                if (! empty($row[$column])) {
                    $this->files[$row[$column]] = "$table/".($row['id'] ?? uniqid()).'.'.pathinfo($row[$column], PATHINFO_EXTENSION);
                }
            }

            return array_diff_key($row, array_flip(self::HIDDEN));
        })->all();
    }

    private function account(User $user): array
    {
        $security = AccountSecurity::of($user->id);
        $mine = fn ($q) => $q->where('user_id', $user->id);

        if ($user->photo_path) {
            $this->files[$user->photo_path] = 'profile-photo.jpg';
        }

        return [
            'account' => $user->only(['id', 'name', 'email', 'phone', 'role', 'status', 'created_at', 'email_verified_at'])
                + $security->only(['terms_version', 'privacy_version', 'verified_phone']),
            'notification_preferences' => $this->rows('notification_preferences', $mine),
            'notifications' => $this->rows('notices', $mine),
            'closure_requests' => $this->rows('closure_requests', $mine),
            'workout_posts' => $this->rows('workout_posts', fn ($q) => $q->where('sender_id', $user->id)),
            'abuse_reports_made' => $this->rows('abuse_reports', fn ($q) => $q->where('reporter_id', $user->id)),
        ];
    }

    private function messages(User $user, \Closure $relationships): array
    {
        $messages = $this->rows('messages', fn ($q) => $q->whereIn('relationship_id', $relationships));
        // Only files this person uploaded are copied.
        $attachments = DB::table('message_attachments')->join('messages', 'messages.id', '=', 'message_attachments.message_id')
            ->where('messages.sender_id', $user->id)->select('message_attachments.*')->get();
        foreach ($attachments as $a) {
            $this->files[$a->path] = "chat/{$a->id}.".pathinfo($a->path, PATHINFO_EXTENSION);
        }

        return $messages;
    }

    private function client(User $user): array
    {
        $profile = $user->client;
        $own = fn ($q) => $q->where('client_id', $profile->id);
        $rels = fn ($q) => $q->select('id')->from('relationships')->where('client_id', $profile->id);
        $byRel = fn ($q) => $q->whereIn('relationship_id', $rels);
        $invoices = fn ($q) => $q->select('id')->from('client_invoices')->whereIn('relationship_id', $rels);

        $data = [
            'profile' => $profile->toArray(),
            'connections' => $this->rows('relationships', $own),
            'programs_assigned' => $this->rows('assignments', $byRel),
            'workouts' => $this->rows('workouts', $own),
            'set_logs' => $this->rows('set_logs', fn ($q) => $q->whereIn('workout_id', fn ($w) => $w->select('id')->from('workouts')->where('client_id', $profile->id))),
            'custom_foods' => $this->rows('foods', fn ($q) => $q->where('owner_user_id', $user->id)),
            'meals' => $this->rows('meals', $own),
            'measurements' => $this->rows('measurements', $own),
            'goals' => $this->rows('goals', $own),
            'checkins' => $this->rows('checkins', $byRel),
            'shared_trainer_notes' => $this->rows('trainer_notes', fn ($q) => $q->whereIn('relationship_id', $rels)->where('shared', true)),
            'appointments' => $this->rows('appointments', $byRel),
            'invoices' => $this->rows('client_invoices', $byRel),
            'payment_proofs' => $this->rows('payment_proofs', fn ($q) => $q->whereIn('invoice_id', $invoices)),
            'payments' => $this->rows('payments', fn ($q) => $q->whereIn('invoice_id', $invoices)),
            'packages' => $this->rows('client_packages', $byRel),
            'refunds_and_reversals' => $this->rows('payment_reversals', fn ($q) => $q->whereIn('invoice_id', $invoices)),
            'messages' => $this->messages($user, $rels),
            'habits' => $this->rows('habits', $byRel),
            'habit_logs' => $this->rows('habit_logs', fn ($q) => $q->whereIn('habit_id', fn ($h) => $h->select('id')->from('habits')->whereIn('relationship_id', $rels))),
            'progress_photos' => $this->rows('progress_photos', $own),
            'meal_photos' => $this->rows('meal_photos', $own),
            'meal_guidance' => $this->rows('meal_template_assignments', $byRel),
            'ai_consents' => $this->rows('ai_consents', $own),
            'smart_ai_payments' => $this->rows('smart_ai_subscriptions', $own),
            'smart_ai_notes' => $this->rows('smart_ai_notes', $own),
            'personal_meal_plans' => $this->rows('personal_meal_plans', $own),
            'personal_routines' => $this->rows('personal_routines', $own),
            'fitness_plan_purchases' => $this->rows('fitness_plan_purchases', $own),
            'fitness_plan_runs' => $this->rows('fitness_plan_runs', $own),
            'health_records' => [],
        ];
        // Health records are encrypted at rest, so they are read through their model.
        if (class_exists(HealthRecord::class) && Schema::hasTable('health_records')) {
            foreach (HealthRecord::where('client_id', $profile->id)->get() as $record) {
                if ($record->file_path) {
                    $this->files[$record->file_path] = "health_records/{$record->id}.".pathinfo($record->file_path, PATHINFO_EXTENSION);
                }
                $data['health_records'][] = array_diff_key($record->toArray(), array_flip(self::HIDDEN));
            }
        }

        return $data;
    }

    private function trainer(User $user): array
    {
        $profile = $user->trainer;
        $own = fn ($q) => $q->where('trainer_id', $profile->id);
        $rels = fn ($q) => $q->select('id')->from('relationships')->where('trainer_id', $profile->id);
        // Conversations follow the same rule as the app: trainers lose access when a connection ends.
        $active = fn ($q) => $q->select('id')->from('relationships')->where('trainer_id', $profile->id)->where('status', 'active');

        return [
            'profile' => $profile->toArray(),
            'subscriptions' => $this->rows('trainer_subscriptions', $own),
            'platform_invoices' => $this->rows('platform_invoices', $own),
            'commission_entries' => $this->rows('commission_entries', $own),
            'commission_statements' => $this->rows('commission_statements', $own),
            'refunds_and_reversals' => $this->rows('payment_reversals', $own),
            'programs' => $this->rows('programs', $own),
            'custom_exercises' => $this->rows('exercises', $own),
            'exercise_guides' => $this->rows('exercise_guides', $own),
            'meal_templates' => $this->rows('meal_templates', $own),
            'packages' => $this->rows('packages', $own),
            'payment_methods' => $this->rows('payment_methods', $own),
            'availability' => $this->rows('availability_rules', $own),
            'availability_exceptions' => $this->rows('availability_exceptions', $own),
            'appointments' => $this->rows('appointments', $own),
            'connections' => $this->rows('relationships', $own),
            'my_client_notes' => $this->rows('trainer_notes', fn ($q) => $q->whereIn('relationship_id', $rels)),
            'messages' => $this->messages($user, $active),
        ];
    }
}
