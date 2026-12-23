<?php

namespace App\Http\Controllers;

use App\Domain\Access;
use App\Domain\Entitlements\FeatureEvaluator;
use App\Domain\Reports;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/** Each export rebuilds the report from the signed-in user, so authorization is rechecked at download. */
class ReportController extends Controller
{
    private function range(Request $request, string $defaultZone): Reports
    {
        $data = $request->validate([
            'from' => 'nullable|date_format:Y-m-d', 'to' => 'nullable|date_format:Y-m-d', 'timezone' => 'nullable|timezone:all',
        ]);
        $zone = $data['timezone'] ?? $defaultZone;
        $to = $data['to'] ?? now($zone)->toDateString();
        $from = $data['from'] ?? Carbon::parse($to)->subDays(29)->toDateString();
        abort_if($from > $to, 422, 'The start date must not be after the end date.');
        abort_if(Carbon::parse($from)->diffInDays(Carbon::parse($to)) > 366, 422, 'Choose a range of one year or less.');

        return new Reports($from, $to, $zone);
    }

    private function trainerReport(Request $request, FeatureEvaluator $features): array
    {
        $t = Access::trainer($request->user());
        $reports = $this->range($request, $t->timezone);

        return [$reports, $reports->trainer($t, $features->decide($t, 'reports.advanced')['enabled'])];
    }

    private function clientReport(Request $request): array
    {
        $c = Access::client($request->user());
        $reports = $this->range($request, $c->timezone ?? 'Asia/Kathmandu');

        return [$reports, $reports->client($c)];
    }

    private function adminReport(Request $request): array
    {
        $reports = $this->range($request, config('finance.commission_timezone'));

        return [$reports, $reports->admin()];
    }

    public function trainer(Request $request, FeatureEvaluator $features)
    {
        return $this->trainerReport($request, $features)[1];
    }

    public function client(Request $request)
    {
        return $this->clientReport($request)[1];
    }

    public function admin(Request $request)
    {
        return $this->adminReport($request)[1];
    }

    public function trainerExport(Request $request, FeatureEvaluator $features)
    {
        return $this->download($request, ...$this->trainerReport($request, $features));
    }

    public function clientExport(Request $request)
    {
        return $this->download($request, ...$this->clientReport($request));
    }

    public function adminExport(Request $request)
    {
        return $this->download($request, ...$this->adminReport($request));
    }

    private function download(Request $request, Reports $reports, array $report)
    {
        $key = $request->validate(['section' => 'required|string|max:40'])['section'];
        $section = collect($report['sections'])->firstWhere('key', $key);
        // A locked (not entitled) section does not exist in the report, so it cannot be exported either.
        abort_unless($section, 403, 'That report is not available.');
        Access::audit($request->user(), 'report.exported', null, ['section' => $key, 'from' => $reports->from, 'to' => $reports->to]);

        return response($reports->csv($section), 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => "attachment; filename=\"nexis-$key-{$reports->from}-to-{$reports->to}.csv\"",
            'Cache-Control' => 'private, no-store',
        ]);
    }
}
