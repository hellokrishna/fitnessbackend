<?php

namespace App\Domain;

use App\Domain\Entitlements\FeatureEvaluator;
use App\Models\ClientInvoice;
use App\Models\MealTemplate;
use App\Models\MealTemplateAssignment;
use App\Models\Program;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Gives the client the workout program and diet plan that come with a package they have paid for. */
class OnlinePlan
{
    public static function deliver(ClientInvoice $invoice, User $by): void
    {
        $rel = $invoice->relationship()->first();
        if ($rel->status !== 'active') {
            return; // the receipt stands, but nothing is assigned on an ended connection
        }
        $trainer = $rel->trainer;

        if ($id = $invoice->terms['program_id'] ?? null) {
            $program = Program::where('trainer_id', $trainer->id)->find($id);
            if ($program) {
                Coaching::assign($program, $rel, now($rel->client->timezone)->startOfDay());
            } else {
                self::missing($trainer->user_id, 'workout program', $rel->id, $rel->client->user->name);
            }
        }

        if ($id = $invoice->terms['meal_template_id'] ?? null) {
            $template = app(FeatureEvaluator::class)->decide($trainer, 'nutrition.meal_templates')['enabled']
                ? MealTemplate::where('trainer_id', $trainer->id)->find($id) : null;
            if (! $template) {
                self::missing($trainer->user_id, 'diet plan', $rel->id, $rel->client->user->name);

                return;
            }
            DB::transaction(function () use ($template, $rel, $by) {
                $assignment = MealTemplateAssignment::updateOrCreate(
                    ['relationship_id' => $rel->id, 'meal_template_id' => $template->id, 'status' => 'active'],
                    ['snapshot' => $template->only(['name', 'description', 'sections']), 'note' => null, 'acknowledged_at' => null],
                );
                Access::audit($by, 'meal_guidance.assigned', $assignment);
                Access::notify($rel->client->user_id, "Meal guidance from your trainer: {$template->name}", '/client/nutrition');
            });
        }
    }

    private static function missing(int $trainerUserId, string $what, string $relationshipId, string $client): void
    {
        Access::notify($trainerUserId, Str::limit("Assign a $what to $client yourself: the one in their package is no longer available", 250),
            "/trainer/clients/$relationshipId");
    }
}
