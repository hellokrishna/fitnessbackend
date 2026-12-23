<?php

namespace App\Http\Controllers\Coaching;

use App\Domain\Access;
use App\Domain\CoachingScope;
use App\Http\Controllers\Controller;
use App\Models\Habit;
use App\Models\HabitLog;
use App\Models\Relationship;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

class HabitController extends Controller
{
    private const KEY = 'client.habit_tracking';

    private function rules(): array
    {
        return [
            'title' => 'required|string|max:120', 'description' => 'nullable|string|max:500', 'target' => 'nullable|string|max:60',
            'weekdays' => 'required|array|min:1|max:7', 'weekdays.*' => 'integer|between:0,6|distinct', 'is_active' => 'boolean',
        ];
    }

    private function withLogs($query)
    {
        return $query->with(['logs' => fn ($q) => $q->whereDate('logged_on', '>=', now()->subDays(30)->toDateString())->orderByDesc('logged_on')])
            ->orderByDesc('is_active')->orderBy('title')->get();
    }

    public function trainerIndex(Request $request, string $id)
    {
        $rel = CoachingScope::trainerClient($request->user(), $id, self::KEY);

        return $this->withLogs(Habit::where('relationship_id', $rel->id));
    }

    public function store(Request $request, string $id)
    {
        $rel = CoachingScope::trainerClient($request->user(), $id, self::KEY);
        $habit = Habit::create($request->validate($this->rules()) + ['relationship_id' => $rel->id]);
        Access::notify($rel->client->user_id, "New habit from your trainer: {$habit->title}", '/client/habits');

        return $habit;
    }

    public function update(Request $request, string $id)
    {
        $trainer = Access::trainer($request->user());
        $habit = Habit::whereIn('relationship_id', Relationship::where('trainer_id', $trainer->id)->where('status', 'active')->select('id'))->findOrFail($id);
        CoachingScope::trainerClient($request->user(), $habit->relationship_id, self::KEY);
        $habit->update($request->validate($this->rules()));

        return $habit;
    }

    public function index(Request $request)
    {
        $client = Access::client($request->user());
        $rel = CoachingScope::clientFeature($request->user(), self::KEY);

        return [
            'today' => now($client->timezone)->toDateString(),
            'habits' => $this->withLogs(Habit::where('relationship_id', $rel->id)),
        ];
    }

    public function log(Request $request, string $id)
    {
        $client = Access::client($request->user());
        $rel = CoachingScope::clientFeature($request->user(), self::KEY);
        $habit = Habit::where('relationship_id', $rel->id)->findOrFail($id);
        abort_unless($habit->is_active, 409, 'This habit is no longer active.');
        $today = Carbon::parse(now($client->timezone)->toDateString());
        $data = $request->validate([
            'logged_on' => 'required|date_format:Y-m-d|before_or_equal:'.$today->toDateString().'|after_or_equal:'.$today->copy()->subDays(14)->toDateString(),
            'status' => 'required|in:complete,partial,na', 'note' => 'nullable|string|max:300',
        ]);

        $log = HabitLog::updateOrCreate(
            ['habit_id' => $habit->id, 'logged_on' => $data['logged_on'].' 00:00:00'],
            ['status' => $data['status'], 'note' => $data['note'] ?? null],
        );
        \App\Domain\Activity::tell($rel, 'habit', 'logged their habits', 'Habits');

        return $log;
    }
}
