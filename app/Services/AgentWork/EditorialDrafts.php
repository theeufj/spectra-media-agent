<?php

namespace App\Services\AgentWork;

use App\Models\Customer;
use App\Services\AgentWork\Execution\Destinations;
use App\Services\AgentWork\Knowledge\BusinessKnowledge;
use App\Services\AgentWork\Outcomes\ActionPlan;

/** Editable suggestions for the owner's existing draft and preview screens. */
final readonly class EditorialDrafts
{
    public function __construct(private AgentTools $tools, private BusinessKnowledge $knowledge) {}

    public function captions(Customer $business, ?string $work = null): array
    {
        $result = [];
        $today = now($business->timezone ?: 'UTC')->toDateString();
        foreach ($this->latest($business, 'social_media_manager', 'plan_social', $work) as $finding) {
            if (in_array($finding['draft_for'] ?? null, Destinations::SOCIAL, true)) {
                $day = $finding['suggested_day'] ?? null;
                $result[] = ['channel' => $finding['draft_for'], 'message' => $finding['detail'],
                    'day' => $day && $day >= $today ? $day : null];
            }
        }

        return $result;
    }

    public function page(Customer $business, ?string $work = null): array
    {
        $result = [];
        foreach ($this->latest($business, 'content_marketing_manager', 'plan_content', $work) as $finding) {
            if (in_array($finding['draft_for'] ?? null, ['title', 'excerpt'], true)) {
                $result[$finding['draft_for']] = $finding['detail'];
            }
        }

        return $result;
    }

    public function image(Customer $business, string $work): ?string
    {
        foreach ($this->latest($business, 'content_marketing_manager', 'plan_content', $work) as $finding) {
            if (($finding['draft_for'] ?? null) === 'image') {
                return $finding['detail'];
            }
        }

        return null;
    }

    private function latest(Customer $business, string $role, string $action, ?string $work): array
    {
        $hire = $this->tools->invitedHires($business)->where('status', 'active')->where('role', $role)->first();
        if (! $hire || ! $this->tools->current($hire, $business)) {
            return [];
        }
        // A failed, pending or stale run must not quietly fall back to an older draft.
        $item = $hire->workItems()->forCustomer($business)->where('scope_version', $hire->scope_version)
            ->where('action', $action)->where('target', $business->website)->latest('id')->first();
        if (! $item || ($work !== null && $item->uuid !== $work) || $item->status !== 'completed' || $item->needs_refresh || ($item->revision && ! $item->is_current)
            || ! $item->getAttribute('finished_at')?->gte(now()->subWeek())) {
            return [];
        }
        $report = $item->events()->forCustomer($business)->where('event', 'completed')->latest('id')->first()?->evidence;
        if (! $report || ActionPlan::hasMissingImports($report) || ! $this->knowledge->current($hire, $report['knowledge_sources'] ?? [])) {
            return [];
        }

        return $report['findings'] ?? [];
    }
}
