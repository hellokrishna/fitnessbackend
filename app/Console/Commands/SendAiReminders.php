<?php

namespace App\Console\Commands;

use App\Domain\Access;
use App\Domain\Ai\AiService;
use App\Models\AiConsent;
use App\Models\AiReminder;
use Illuminate\Console\Command;

/** Delivers trainer-approved reminder windows as in-app notices, at most once a day each. */
class SendAiReminders extends Command
{
    protected $signature = 'ai:send-reminders';

    protected $description = 'Send approved AI-suggested reminders that are due';

    public function handle(AiService $ai): int
    {
        $sent = 0;
        foreach (AiReminder::with('relationship.client', 'relationship.trainer')->where('active', true)->cursor() as $reminder) {
            $rel = $reminder->relationship;
            $now = now($rel->client->timezone);
            $time = $now->format('H:i');
            if ($rel->status !== 'active' || ! in_array($now->dayOfWeek, $reminder->weekdays, true)
                || $time < $reminder->window_start || $time > $reminder->window_end
                || $reminder->last_sent_on?->toDateString() === $now->toDateString()
                || ! AiConsent::has($rel->client_id, 'reminders')
                || ! $ai->decide($rel->trainer, 'ai.personalized_reminders')['enabled']) {
                continue;
            }
            $reminder->update(['last_sent_on' => $now->toDateString()]);
            Access::notify($rel->client->user_id, $reminder->message, '/client/today');
            $sent++;
        }
        $ai->expireStale();
        $this->info("$sent reminders sent");

        return self::SUCCESS;
    }
}
