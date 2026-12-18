<?php

namespace App\Http\Controllers;

use App\Jobs\MonitorAgentHealth;
use App\Models\AgentActivity;
use App\Services\Health\AutomationHealth;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

class AgentActivityController extends Controller
{
    public function healthPage()
    {
        return Inertia::render('Admin/AgentHealth', $this->healthSummary());
    }

    /** Keep the existing API job list and add the same incidents as the page. */
    public function health()
    {
        $summary = $this->healthSummary();
        $summary['data'] = $summary['jobs'];
        unset($summary['jobs']);

        return response()->json($summary);
    }

    private function healthSummary(): array
    {
        $snapshot = app(AutomationHealth::class)->snapshot();
        $open = DB::table('agent_health_incidents')->whereNull('closed_at')->pluck('escalated_at', 'open_key');
        foreach ($snapshot['issues'] as &$issue) {
            $key = AutomationHealth::identity($issue).':'.$issue['incident'];
            $issue['escalated_at'] = $open->get($key) ? Carbon::parse($open->get($key))->toIso8601String() : null;
            unset($issue['recent']);
        }
        unset($issue);
        $recent = DB::table('agent_health_incidents')->whereNotNull('closed_at')->latest('closed_at')->take(8)
            ->get(['id', 'job', 'campaign_id', 'reason', 'first_seen_at', 'closed_at'])
            ->map(fn ($row) => ['id' => $row->id, 'job' => $row->job, 'campaign_id' => $row->campaign_id,
                'reason' => $row->reason, 'started' => Carbon::parse($row->first_seen_at)->toIso8601String(),
                'closed' => Carbon::parse($row->closed_at)->toIso8601String()]);
        $last = Cache::get(MonitorAgentHealth::LAST_CHECK);

        return $snapshot + [
            'tracked' => array_keys(MonitorAgentHealth::EXPECTED_MAX_GAP_HOURS + MonitorAgentHealth::TRACE_MAX_GAP_HOURS),
            'closed' => $recent, 'last_scan' => $last,
            'scan_late' => ! $last || Carbon::parse($last)->lt(now()->subMinutes(45)),
        ];
    }

    public function index(Request $request)
    {
        $user = $request->user();
        $customerId = session('active_customer_id');

        if (! $customerId || ! $user->customers()->where('customers.id', $customerId)->exists()) {
            return response()->json(['data' => []]);
        }

        $activities = AgentActivity::where('customer_id', $customerId)
            ->when($request->input('campaign_id'), fn ($q, $id) => $q->where('campaign_id', $id))
            ->orderBy('created_at', 'desc')
            ->limit($request->input('limit', 20))
            ->get();

        return response()->json(['data' => $activities]);
    }
}
