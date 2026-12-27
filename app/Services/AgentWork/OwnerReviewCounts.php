<?php

namespace App\Services\AgentWork;

use App\Models\ContentPost;
use App\Models\Customer;
use App\Models\MarketingExecution;
use App\Models\User;

final readonly class OwnerReviewCounts
{
    public function __construct(private AgentTools $tools) {}

    /** The workspace needs only counts. Never retrieve private post content, execution payloads or previews. */
    public function forOwner(User $owner, Customer $business): array
    {
        $this->tools->requireOwner($owner, $business);
        $now = now();
        $reviews = fn ($query) => $query->where('requested_by', $owner->id)->where('status', 'review')
            ->where('expires_at', '>', $now);
        $live = MarketingExecution::forCustomer($business)->whereNull('content_post_id')->where($reviews)->count();

        // Use the same date as Content Studio, including unscheduled drafts at local month boundaries.
        $posts = ContentPost::forCustomer($business)->where('user_id', $owner->id)
            ->selectRaw("to_char(timezone(?, COALESCE(publish_at, created_at) AT TIME ZONE 'UTC'), 'YYYY-MM') AS month, count(*) AS total",
                [$business->timezone ?: 'UTC'])
            ->groupBy('month')->orderBy('month');

        return [
            'live' => $live,
            'posts' => (clone $posts)->whereHas('execution', $reviews)->pluck('total', 'month')->all(),
            'drafts' => $posts->whereDoesntHave('execution')->pluck('total', 'month')->all(),
        ];
    }
}
