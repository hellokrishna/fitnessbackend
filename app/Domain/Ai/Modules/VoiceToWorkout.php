<?php

namespace App\Domain\Ai\Modules;

use App\Models\AiRequest;

/** Works on a transcript; the trainer dictates with their device keyboard or types. No audio is uploaded. */
class VoiceToWorkout extends ProgramDraft
{
    public function rules(): array
    {
        return ['transcript' => 'required|string|min:10|max:4000'];
    }

    public function context(AiRequest $request): array
    {
        return [
            'data' => ['transcript' => $this->clean($request->input['transcript'], $request), 'catalog' => $this->exerciseList($this->catalog($request))],
            'available' => [], 'history' => [],
        ];
    }

    public function instructions(): string
    {
        return 'Convert the dictated transcript into a program. Do not add exercises the trainer did not say. '
            .'List every spoken exercise you cannot match to the catalog in unmatched_terms. '.self::SCHEMA
            .' A spoken load may be included only if the history supports it; otherwise mention it in notes.';
    }
}
