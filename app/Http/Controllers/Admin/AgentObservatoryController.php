<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AgentActivity;
use App\Services\GoogleAds\GoogleFindingReview;
use App\Services\Observatory\AgentEffectiveness;
use App\Services\Observatory\Evidence;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/** Read-only, inside the admin group. A trace can contain a batch spanning multiple customers. */
final class AgentObservatoryController extends Controller
{
    public function __invoke(Request $request, AgentEffectiveness $report): Response
    {
        $filters = $request->validate([
            'days' => ['sometimes', 'integer', 'in:1,7,30,90'],
            'campaign_id' => ['nullable', 'integer', 'min:1', 'max:2147483647'],
            'job' => ['nullable', 'string', 'max:150', 'regex:/^[A-Za-z0-9_.-]+$/'],
            'origin' => ['nullable', 'in:schedule,console,request,user,unknown'],
            'view' => ['nullable', 'in:all,issues,writes,outcomes,legacy'],
            'trace_id' => ['nullable', 'uuid'], 'run' => ['nullable', 'uuid'], 'page' => ['nullable', 'integer', 'min:1', 'max:100000'],
        ]);
        $days = (int) ($filters['days'] ?? 1);
        $campaign = $request->integer('campaign_id') ?: null;
        $view = $filters['view'] ?? 'all';
        $until = CarbonImmutable::now('UTC')->addSecond()->startOfSecond();
        $from = $until->subDays($days);
        $metrics = $report->between($from, $until, $campaign);
        $history = $view === 'legacy';

        if ($history) {
            $query = DB::table('agent_runs')->whereNull('run_id')->where('created_at', '>=', $from)
                ->select(['id', 'job', 'campaign_id', 'status', 'actions_taken', 'warnings', 'errors', 'duration_ms', 'created_at as started_at',
                    'details->blocked_reason as blocked', 'details->delivery_status as delivery', 'details->action as action'])
                ->when($campaign, fn ($q) => $q->where(fn ($q) => $q->where('campaign_id', $campaign)
                    ->orWhere('scope', 'Campaign '.$campaign)->orWhereRaw("details->>'campaign_id' = ?", [(string) $campaign])));
        } else {
            $query = DB::table('agent_executions as a')->where('started_at', '>=', $from)
                ->when($campaign, fn ($q) => $q->where(fn ($q) => $q->where('campaign_id', $campaign)
                    ->orWhereIn('run_id', DB::table('agent_steps')->select('run_id')->where('campaign_id', $campaign))))
                ->when($filters['origin'] ?? null, fn ($q, $source) => $q->where('origin', $source))
                ->when($filters['trace_id'] ?? null, fn ($q, $id) => $q->where('trace_id', $id))
                ->when($view === 'issues', fn ($q) => $q->where(fn ($q) => $q->whereIn('status', ['failed', 'attention', 'partial'])
                    ->orWhere(fn ($q) => $q->where('status', 'running')->where('started_at', '<', now()->subHour()))))
                ->when(in_array($view, ['writes', 'outcomes'], true), fn ($q) => $q->whereIn('run_id',
                    DB::table('agent_steps')->select('run_id')
                        ->when($campaign, fn ($q) => $q->where('campaign_id', $campaign))
                        ->whereIn('event', $view === 'writes' ? ['write_intent', 'platform_write', 'deployment_submission', 'platform_readback'] :
                            ['strength_follow_up', 'sitelink_policy', 'strategy_generation', 'trial_outcome', 'reach_recovery_verified', 'bounded_expansion_rolled_back', 'creative_comparison', 'competitive_outcome'])));
        }
        $jobs = (clone $query)->select('job')->distinct()->orderBy('job')->pluck('job');
        $rows = $query->when($filters['job'] ?? null, fn ($q, $job) => $q->where('job', $job))
            ->orderByDesc('started_at')->orderByDesc($history ? 'id' : 'run_id')->simplePaginate(18);
        $items = collect($rows->items());
        $steps = $history ? collect() : DB::table('agent_steps')->whereIn('run_id', $items->pluck('run_id'))
            ->select(['id', 'run_id', 'campaign_id', 'event', 'status', 'created_at', 'evidence->reason as reason',
                'evidence->blocked_reason as blocked', 'evidence->action as action', 'evidence->delivery_status as delivery'])
            ->when($campaign, fn ($q) => $q->where('campaign_id', $campaign))
            ->orderBy('id')->get()->groupBy('run_id');
        foreach ($items as $item) {
            $receipts = $steps->get($item->run_id ?? '', collect());
            $item->step_count = $receipts->count();
            $item->writes = $receipts->where('event', 'platform_write')->countBy('status');
            $facts = $history ? collect([$item]) : $receipts->reverse();
            $item->reason = $facts->map(fn ($r) => Evidence::code($r->blocked) ?? Evidence::code($r->reason) ?? Evidence::code($r->delivery) ?? Evidence::code($r->action))->filter()->first();
            if ($history) {
                unset($item->blocked,$item->action,$item->delivery);
            }
        }

        $selected = $history ? null : ($filters['run'] ?? $items->first()?->run_id);
        $focus = $selected ? DB::table('agent_executions')->where('run_id', $selected)
            ->when($campaign, fn ($q) => $q->where(fn ($q) => $q->where('campaign_id', $campaign)
                ->orWhereIn('run_id', DB::table('agent_steps')->select('run_id')->where('campaign_id', $campaign))))
            ->first() : null;
        $timeline = [];
        $related = [];
        $followUps = [];
        if ($focus) {
            $timeline = DB::table('agent_steps')->where('run_id', $selected)
                ->when($campaign, fn ($q) => $q->where('campaign_id', $campaign))->orderBy('id')
                ->get(['id', 'campaign_id', 'event', 'status', 'evidence', 'created_at'])->map(function ($step) {
                    $step->evidence = Evidence::safe(json_decode($step->evidence, true) ?: []);

                    return $step;
                });
            // Fetch staged public-facing text separately, only for the selected run and receipt.
            // Never add copy, generation prompts or raw provider responses to the trace evidence.
            $proposals = $timeline->whereIn('event', [GoogleFindingReview::COPY, GoogleFindingReview::EXTENSIONS])
                ->where('status', 'staged');
            if ($proposals->isNotEmpty()) {
                $receipts = AgentActivity::where('run_id', $selected)->where('status', 'staged')
                    ->whereIn('id', $proposals->pluck('evidence.receipt_id')->filter(fn ($id) => is_int($id)))
                    ->get()->keyBy('id');
                foreach ($proposals as $step) {
                    $receipt = $receipts->get($step->evidence['receipt_id'] ?? null);
                    if ($receipt && $receipt->campaign_id === $step->campaign_id && $receipt->action === $step->event) {
                        $draft = $receipt->details['draft_assets'] ?? [];
                        $snippet = $draft['structured_snippet'] ?? [];
                        $step->suggestions = collect([
                            'headlines' => $draft['headlines'] ?? [], 'descriptions' => $draft['descriptions'] ?? [],
                            'callouts' => $draft['callouts'] ?? [], 'snippet' => [$snippet['header'] ?? null, ...($snippet['values'] ?? [])],
                        ])->map(fn ($items) => array_values(array_filter($items, fn ($v) => is_string($v) && mb_strlen($v) <= 90)))
                            ->filter()->all();
                    }
                }
            }
            // Hourly checks are separate scheduled roots. The immutable trial start and campaign
            // identify follow-up observations without claiming these were children of the first job.
            $trial = $timeline->first(fn ($step) => ! empty($step->evidence['trial_id']) && $step->campaign_id);
            if ($trial) {
                $followUps = DB::table('agent_steps')->where('campaign_id', $trial->campaign_id)
                    ->where('evidence->trial_id', $trial->evidence['trial_id'])
                    ->where('run_id', '!=', $focus->run_id)
                    ->whereIn('event', ['platform_write', 'trial_outcome'])
                    ->latest('id')->limit(24)->get(['run_id', 'event', 'status', 'created_at',
                        'evidence->performance->clicks as clicks', 'evidence->performance->impressions as impressions']);
            }
            $related = DB::table('agent_executions')->where('trace_id', $focus->trace_id)->where('run_id', '!=', $focus->run_id)
                ->when($campaign, fn ($q) => $q->where('campaign_id', $campaign))
                ->orderByDesc('started_at')->limit(60)->get(['job', 'status', 'campaign_id', 'attempt', 'run_id', 'started_at']);
        }

        return Inertia::render('Admin/AgentObservatory', [
            'filters' => [...$filters, 'days' => $days, 'view' => $view],
            'period' => ['from' => $from->toIso8601String(), 'until' => $until->toIso8601String()],
            'metrics' => $metrics, 'jobs' => $jobs, 'runs' => $items, 'more' => $rows->hasMorePages(),
            'focus' => $focus, 'timeline' => $timeline, 'related' => $related, 'followUps' => $followUps,
        ]);
    }
}
