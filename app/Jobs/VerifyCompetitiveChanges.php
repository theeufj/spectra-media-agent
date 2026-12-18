<?php

namespace App\Jobs;

use App\Models\Recommendation;
use App\Services\Agents\Optimization\RecommendationReadback;
use App\Services\Competition\CompetitiveRecommendationService;
use App\Services\Observatory\AgentTrace;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

class VerifyCompetitiveChanges implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 600;

    public function handle(CompetitiveRecommendationService $service): void
    {
        $trace = app(AgentTrace::class);
        Recommendation::whereNull('source')->where('status', 'pending_verification')
            ->where('created_at', '>=', now()->subDays(30))->eachById(function (Recommendation $row) use ($trace) {
                $verified = false;
                try {
                    $verified = RecommendationReadback::reconcile($row);
                } catch (\Throwable $error) {
                    report($error);
                }
                $trace->step('platform_readback', $verified ? 'verified' : 'unverified', [
                    'recommendation_id' => $row->id, 'action' => $row->type, 'platform' => $row->platform,
                    'reason' => $verified ? 'requested_state_confirmed' : 'still_awaiting_confirmation',
                ], $row->campaign_id);
            });
        Recommendation::where('source', 'competitor')->whereIn('status', ['applied', 'needs_verification', 'verified'])
            ->where('updated_at', '>=', now()->subDays(30))->eachById(function (Recommendation $rec) use ($service, $trace) {
                try {
                    if ($rec->status !== 'verified') {
                        $service->verify($rec);
                    }
                    if ($rec->fresh()->status === 'verified') {
                        $service->measure($rec->fresh());
                    }
                } catch (\Throwable $e) {
                    report($e);
                    $trace->step('platform_readback', 'unavailable', [
                        'recommendation_id' => $rec->id, 'action' => $rec->type, 'platform' => $rec->platform,
                        'error_type' => class_basename($e),
                    ], $rec->campaign_id);
                }
            });
    }
}
