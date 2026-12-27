<?php

namespace App\Services\AgentWork\Marketing;

use App\Models\AgentHire;
use App\Models\AgentInvestigation;
use App\Models\ContentPost;
use App\Models\Customer;
use App\Models\MarketingPlan;
use App\Services\AgentWork\AgentWork;
use App\Services\AgentWork\Execution\Destinations;
use App\Services\AgentWork\Knowledge\CreativeKnowledge;
use App\Services\AgentWork\Outcomes\ActionPlan;
use App\Services\AgentWork\WorkUnavailable;
use App\Services\Creative\StudioContext;

final readonly class PlanContent
{
    public function __construct(
        private AgentWork $work,
        private StudioContext $studio,
        private CreativeKnowledge $knowledge,
    ) {}

    /**
     * The planner holds the business, plan and run locks and saves these results
     * in the same transaction. No preview, scheduled time or publication is created.
     *
     * @return array<string, string>
     */
    public function prepare(Customer $business, MarketingPlan $plan, AgentInvestigation $run): array
    {
        if ($plan->status !== 'active' || $plan->customer_id !== $business->id || $run->customer_id !== $business->id
            || $run->marketing_plan_id !== $plan->id || $run->plan_revision !== $plan->revision || ! $plan->user_id
            || $run->requested_by !== $plan->user_id || $run->agent_connection_id !== null) {
            return [];
        }
        $channels = array_intersect(Destinations::SOCIAL, $plan->settings['channels'] ?? []);
        if (! $channels || $run->content_results !== null) {
            return $run->content_results ?? [];
        }
        // Research-only weeks have no creative deliverable.
        $assignment = $run->delegations['ad_creative_producer'] ?? null;
        if (! $assignment || ($assignment['status'] ?? null) === 'excluded') {
            return [];
        }

        $team = [];
        $roles = ['ad_creative_producer'];
        if (in_array('google_business_profile', $channels, true)) {
            $roles[] = 'seo_auditor';
        }
        $hires = $business->agentHires()->whereIn('role', $roles)->where('status', 'active')
            ->orderBy('id')->lockForUpdate()->get();
        foreach ($hires as $hire) {
            $hire->setRelation('customer', $business);
            if (in_array($hire->uuid.':'.$hire->scope_version, $plan->team, true) && $this->work->investigationAction($hire)) {
                $team[$hire->role] = $hire;
            }
        }

        $copy = isset($team['ad_creative_producer']) ? $this->copy($business, $run, $team['ad_creative_producer']) : null;
        $results = [];
        foreach ($channels as $channel) {
            if (! $copy) {
                $results[$channel] = 'needs_copy';

                continue;
            }
            if (! isset($team[Destinations::CHANNELS[$channel]['agent']])) {
                $results[$channel] = 'needs_agent';

                continue;
            }
            $caption = $this->caption($channel, $copy);
            if (! BrandRules::allows($caption, $plan->settings['automation'] ?? [])) {
                $results[$channel] = 'brand_review';

                continue;
            }
            ContentPost::create([
                'customer_id' => $business->id, 'user_id' => $plan->user_id, 'revision' => 1,
                'channel' => $channel, 'content' => ['message' => $caption],
                'publish_at' => null,
            ]);
            $results[$channel] = 'drafted';
        }

        return $results;
    }

    /** Never substitute an unrelated recent draft for this plan's own work. */
    private function copy(Customer $business, AgentInvestigation $run, AgentHire $hire): ?array
    {
        $ref = $run->delegations[$hire->role] ?? [];
        if (empty($ref['work_uuid']) || ($ref['agent_uuid'] ?? null) !== $hire->uuid || ($ref['version'] ?? null) !== $hire->scope_version) {
            return null;
        }
        $item = $hire->workItems()->forCustomer($business)->where('scope_version', $hire->scope_version)
            ->where('action', 'draft')->where('target', $business->website)->latest('id')->lockForUpdate()->first();
        if (! $item || $item->uuid !== $ref['work_uuid'] || $item->status !== 'completed' || $item->needs_refresh
            || ($item->revision && ! $item->is_current) || ! $item->getAttribute('finished_at')?->gte(now()->subWeek())) {
            return null;
        }
        $report = $item->events()->forCustomer($business)->where('event', 'completed')->latest('id')->first()?->evidence;
        if (! $report || ActionPlan::hasMissingImports($report) || ! $this->knowledge->current($hire, $report['knowledge_sources'] ?? [])) {
            return null;
        }

        $copy = $this->studio->copy($business, $hire);
        if (! $copy['headlines'] || ! $copy['descriptions'] || ! $copy['brief']) {
            return null;
        }
        try {
            // Local mode checks current rate terms without doing retrieval or calling a provider.
            $rate = $this->knowledge->forTask($hire, $copy['brief'], local: true)['rate'];
            $this->knowledge->checkFigures($copy, $copy['brief'], $rate);
        } catch (WorkUnavailable) {
            return null;
        }

        return $copy;
    }

    /** Only the producer's copy goes into a post. Keep the brief, plan, metrics and visual directions private. */
    private function caption(string $channel, array $copy): string
    {
        $index = $channel === 'instagram' ? 1 : 0;
        $headline = $copy['headlines'][$index] ?? $copy['headlines'][0];
        $description = $copy['descriptions'][$index] ?? $copy['descriptions'][0];

        return $channel === 'google_business_profile' || str_starts_with($description, $headline)
            ? $description : $headline."\n\n".$description;
    }
}
