<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\Client;
use App\Services\ClientReportService;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * Weekly client report — a QBR-ready service summary generated on demand from
 * the client's own data. Thin controller: report building, AI, and email live
 * in {@see ClientReportService}.
 */
class ClientReportController extends Controller
{
    public function __construct(
        private readonly ClientReportService $reportService,
    ) {}

    /**
     * Render the weekly report page for a client. An optional `?week=YYYY-MM-DD`
     * query param selects any day within the target week (defaults to the
     * current week). The report is kept on the server under an id, so that
     * {@see email()} can send this text. An email attempt with a kept report
     * leaves its id in the session for the next request only. When that request
     * is this page, it shows the kept report again, or, if the report is no longer
     * kept by then, builds a new one and says so. When another request of the
     * session comes first, for example from a second tab, this page builds a new
     * report without saying so.
     */
    public function show(Request $request, Client $client)
    {
        $week = $this->parseWeekStart($request);
        $userId = (int) $request->user()->id;

        $shownId = $request->session()->get('weekly_report_shown');
        $report = $this->reportService->shownReport($client, $userId, $week, $shownId);
        $replacesAttempted = $report === null && $shownId !== null;

        if ($report === null) {
            $report = $this->reportService->weeklyReport($client, $week);
            $shownId = $this->reportService->keepShownReport($client, $userId, $report);
        }

        return view('clients.weekly-report', [
            'client' => $client,
            'report' => $report,
            'shownId' => $shownId,
            'replacesAttempted' => $replacesAttempted,
        ]);
    }

    /**
     * Email the report this user was shown to the client's primary contact, then
     * return to the report page with a status message. The report is not built
     * again here: when the shown one is not found, nothing is sent.
     */
    public function email(Request $request, Client $client)
    {
        $week = $this->parseWeekStart($request);
        $shownId = $request->input('shown');
        $report = $this->reportService->shownReport($client, (int) $request->user()->id, $week, $shownId);

        if ($report === null) {
            return redirect()->route('clients.weekly-report', [
                'client' => $client,
                'week' => ($week ?? Carbon::now())->copy()->startOfWeek()->toDateString(),
            ])->with('error', 'Nothing was sent: no report kept for you matches this request. A shown report can be emailed for up to '
                .ClientReportService::SHOWN_REPORT_MINUTES.' minutes. The report below was built just now and can differ from the one you saw. Read it, then email it.');
        }

        $result = $this->reportService->emailReport(
            $client,
            $report['markdown'],
            $report['week_start'],
            $report['week_end'],
        );

        $back = redirect()->route('clients.weekly-report', [
            'client' => $client,
            'week' => $report['week_start']->toDateString(),
        ])->with('weekly_report_shown', $shownId);

        return $result['sent']
            ? $back->with('success', "Weekly report emailed to {$result['to']}.")
            : $back->with('error', $result['reason']);
    }

    /**
     * Parse the optional week selector into a Carbon date, ignoring garbage.
     */
    private function parseWeekStart(Request $request): ?Carbon
    {
        // input() covers both the GET query string (show) and the POST body (email).
        $week = $request->input('week');

        if (! is_string($week) || trim($week) === '') {
            return null;
        }

        try {
            return Carbon::parse($week);
        } catch (\Throwable) {
            return null;
        }
    }
}
