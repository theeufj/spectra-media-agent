<?php

namespace App\Policies;

use App\Models\AgentConnection;
use App\Models\AgentFollowUp;
use App\Models\AgentKnowledgeChunk;
use App\Models\AgentKnowledgeConnection;
use App\Models\AgentKnowledgeSource;
use App\Models\AgentWeeklyReview;
use App\Models\ContentPost;
use App\Models\Customer;
use App\Models\MarketingDestination;
use App\Models\MarketingExecution;
use App\Models\MarketingPlan;
use App\Models\StudioAsset;
use App\Models\StudioBrand;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

/** Private workspace assets require an owner, including for staff accounts. */
final class PrivateWorkspacePolicy extends CustomerOwnedPolicy
{
    public function before(User $user, string $ability): ?bool
    {
        return null;
    }

    protected function owns(User $user, Model $model): bool
    {
        return ($model instanceof AgentWeeklyReview || $model instanceof MarketingPlan || $model instanceof ContentPost || $model instanceof MarketingDestination || $model instanceof MarketingExecution || $model instanceof AgentConnection || $model instanceof AgentFollowUp || $model instanceof StudioAsset || $model instanceof StudioBrand
            || $model instanceof AgentKnowledgeConnection || $model instanceof AgentKnowledgeSource || $model instanceof AgentKnowledgeChunk)
            && $model->customer instanceof Customer && $user->isOwnerOf($model->customer);
    }
}
