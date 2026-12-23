<?php

namespace App\Http\Controllers\Coaching;

use App\Domain\Access;
use App\Domain\CoachingScope;
use App\Http\Controllers\Controller;
use App\Models\HealthRecord;
use App\Models\Relationship;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

/**
 * Client-stated health history (spec §9). Core data rather than an optional module. A trainer sees it
 * only while connected and with share_limitations consent, and every such access is audited.
 */
class HealthController extends Controller
{
    private function own(Request $request, string $id): HealthRecord
    {
        return HealthRecord::where('client_id', Access::client($request->user())->id)->findOrFail($id);
    }

    public function index(Request $request)
    {
        $client = Access::client($request->user());
        $rel = CoachingScope::activeRelationship($request->user());

        return [
            'trainer_name' => $rel?->trainer->display_name,
            'shared_with_trainer' => (bool) $rel?->share_limitations,
            'records' => HealthRecord::where('client_id', $client->id)->latest()->get(),
        ];
    }

    public function save(Request $request, ?string $id = null)
    {
        $client = Access::client($request->user());
        $record = $id ? $this->own($request, $id) : new HealthRecord(['client_id' => $client->id]);
        $data = $request->validate([
            'type' => 'required|in:condition,injury,allergy,limitation,medication,emergency_contact,clearance',
            'title' => 'required|string|max:150', 'details' => 'nullable|string|max:3000',
            'recorded_on' => 'nullable|date|before_or_equal:tomorrow',
            'file' => 'nullable|file|mimes:pdf,jpg,jpeg,png,webp|max:5120',
        ]);
        unset($data['file']);
        if ($file = $request->file('file')) {
            if ($record->file_path) {
                Storage::disk('local')->delete($record->file_path);
            }
            $data['file_path'] = $file->store("health/{$client->id}", 'local');
            $data['file_name'] = mb_substr($file->getClientOriginalName(), 0, 150);
        }
        $record->fill($data)->save();
        Access::audit($request->user(), $id ? 'health_record.updated' : 'health_record.added', $record);

        return $record;
    }

    public function destroy(Request $request, string $id)
    {
        $record = $this->own($request, $id);
        if ($record->file_path) {
            Storage::disk('local')->delete($record->file_path);
        }
        $record->delete();
        Access::audit($request->user(), 'health_record.deleted', $record);

        return response()->noContent();
    }

    public function trainerIndex(Request $request, string $id)
    {
        $rel = CoachingScope::trainerClient($request->user(), $id);
        if (! $rel->share_limitations) {
            return ['shared' => false, 'records' => null];
        }
        $records = HealthRecord::where('client_id', $rel->client_id)->latest()->get();
        Access::audit($request->user(), 'health_record.viewed', $rel, ['count' => $records->count()]);

        return ['shared' => true, 'records' => $records];
    }

    public function file(Request $request, string $id)
    {
        $record = HealthRecord::whereNotNull('file_path')->findOrFail($id);
        $user = $request->user();
        if ($user->role === 'client') {
            abort_unless($record->client_id === Access::client($user)->id, 404);
        } else {
            Relationship::where('trainer_id', Access::trainer($user)->id)->where('client_id', $record->client_id)
                ->where('status', 'active')->where('share_limitations', true)->firstOrFail();
            Access::audit($user, 'health_record.file_opened', $record);
        }

        return CoachingScope::file($record->file_path, $record->file_name);
    }
}
