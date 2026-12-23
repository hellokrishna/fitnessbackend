<?php

namespace App\Domain\Ai\Modules;

use App\Models\AiRequest;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

class AutomatedReport extends RecordsModule
{
    public function instructions(): string
    {
        return 'Draft a trainee progress report narrative from the supplied metrics and records only. Do not restate numbers that are not supplied. '
            .'Return JSON: {"title": string, "sections": [{"heading": string, "body": string, "refs": [ref]}]}.';
    }

    public function validate(array $output, array $context, AiRequest $request, bool $draft): array
    {
        $data = $this->check($output, [
            'title' => 'required|string|max:150', 'sections' => 'required|array|min:1|max:8', 'sections.*.heading' => 'required|string|max:100',
            'sections.*.body' => 'required|string|max:1500', 'sections.*.refs' => 'present|array|max:30', 'sections.*.refs.*' => 'string',
        ]);
        $this->refsRule($data, $context, 'sections');

        return $data;
    }

    public function publish(AiRequest $request, array $output, array $decision, User $reviewer): ?Model
    {
        $metrics = self::metrics($this->relationship($request, $request->input['relationship_id']), $request->input['from'], $request->input['to'])['metrics'];
        $lines = [$output['title'].' (AI-assisted, trainer reviewed)'];
        foreach ($output['sections'] as $s) {
            $lines[] = "{$s['heading']}\n{$s['body']}";
        }
        $lines[] = 'Recorded figures: '.collect($metrics)->filter(fn ($v) => $v !== null)->map(fn ($v, $k) => str_replace('_', ' ', $k).": $v")->implode('; ');

        return $this->note($request, implode("\n\n", $lines), $decision, $reviewer);
    }
}
