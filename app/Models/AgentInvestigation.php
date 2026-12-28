<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCustomer;
use App\Models\Concerns\HasPublicUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property array|null $weekly_decisions
 * @property array $delegations
 * @property array|null $content_results
 * @property array|null $automation_results
 */
final class AgentInvestigation extends Model
{
    use BelongsToCustomer, HasPublicUuid;

    protected $fillable = ['customer_id', 'requested_by', 'agent_connection_id', 'request_id', 'goal', 'objective', 'marketing_plan_id', 'plan_revision', 'planned_for', 'plan_reason', 'content_results', 'automation_status', 'automation_results', 'budget_result', 'delegations', 'share_with_ai'];

    protected $hidden = ['weekly_decisions', 'customer_id', 'requested_by', 'agent_connection_id', 'request_id', 'objective', 'marketing_plan_id', 'plan_revision', 'planned_for', 'plan_reason', 'content_results', 'automation_status', 'automation_results', 'budget_result', 'delegations'];

    /** @return BelongsTo<MarketingPlan, $this> */
    public function marketingPlan(): BelongsTo
    {
        return $this->belongsTo(MarketingPlan::class);
    }

    protected function casts(): array
    {
        return ['weekly_decisions' => 'encrypted:array', 'objective' => 'encrypted', 'plan_reason' => 'encrypted', 'content_results' => 'encrypted:array', 'automation_results' => 'encrypted:array', 'delegations' => 'array', 'share_with_ai' => 'boolean'];
    }
}
