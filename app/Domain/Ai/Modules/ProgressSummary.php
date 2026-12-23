<?php

namespace App\Domain\Ai\Modules;

use App\Models\AiRequest;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

class ProgressSummary extends RecordsModule
{
    public function instructions(): string
    {
        return 'Write a factual progress summary using only the supplied records and cite their refs. Do not infer causes. Return JSON: '
            .'{"summary": string, "highlights": [{"text": string, "refs": [ref]}], "concerns": [{"text": string, "refs": [ref]}], "data_limitations": string}.';
    }

    public function validate(array $output, array $context, AiRequest $request, bool $draft): array
    {
        $data = $this->check($output, [
            'summary' => 'required|string|max:2000', 'data_limitations' => 'nullable|string|max:500',
            'highlights' => 'nullable|array|max:10', 'highlights.*.text' => 'required|string|max:400', 'highlights.*.refs' => 'present|array|max:20',
            'highlights.*.refs.*' => 'string', 'concerns' => 'nullable|array|max:10', 'concerns.*.text' => 'required|string|max:400',
            'concerns.*.refs' => 'present|array|max:20', 'concerns.*.refs.*' => 'string',
        ]);
        $this->refsRule($data, $context, 'highlights');
        $this->refsRule($data, $context, 'concerns');

        return $data;
    }

    public function publish(AiRequest $request, array $output, array $decision, User $reviewer): ?Model
    {
        $lines = ["Progress summary {$request->input['from']} to {$request->input['to']} (AI-assisted, trainer reviewed)", $output['summary']];
        foreach (['highlights' => 'Highlights', 'concerns' => 'To watch'] as $key => $title) {
            if (! empty($output[$key])) {
                $lines[] = "$title:\n- ".implode("\n- ", array_column($output[$key], 'text'));
            }
        }

        return $this->note($request, implode("\n\n", $lines), $decision, $reviewer);
    }
}
