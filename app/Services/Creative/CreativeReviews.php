<?php

namespace App\Services\Creative;

use App\Models\AgentHire;
use App\Models\CreativeReview;
use App\Models\Customer;
use App\Models\StudioAsset;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final readonly class CreativeReviews
{
    public function __construct(private StudioWorkspace $studio) {}

    /**
     * Participants are chosen from this business. Creating a review never grants membership.
     *
     * @return BelongsToMany<User, Customer>
     */
    public function reviewers(Customer $customer, User $owner): BelongsToMany
    {
        return $customer->users()->where('users.id', '!=', $owner->id)
            ->whereNotNull('users.email_verified_at')->whereNull('users.banned_at');
    }

    /** @return Builder<CreativeReview> */
    public function current(Customer $customer, AgentHire $hire): Builder
    {
        return CreativeReview::forCustomer($customer)->whereNull('revoked_at')
            ->whereHas('asset', fn ($asset) => $asset->where('customer_id', $customer->id)
                ->where('agent_hire_id', $hire->id)->where('status', 'ready'))
            ->whereIn('owner_id', $customer->users()->wherePivot('role', 'owner')
                ->whereNotNull('users.email_verified_at')->whereNull('users.banned_at')
                ->select('users.id')->getQuery());
    }

    /**
     * Only show named review participants. An owner has no implicit right to a co-owner's feedback.
     *
     * @return Builder<CreativeReview>
     */
    public function inbox(Customer $customer, AgentHire $hire, User $user): Builder
    {
        return $this->current($customer, $hire)
            ->where(fn ($reviews) => $reviews->where('owner_id', $user->id)->orWhere('reviewer_id', $user->id));
    }

    /**
     * The MCP caller checks the active assignment and passes only this page's authorised asset IDs.
     * Return each version's actual caption and feedback without participant identities.
     *
     * @param  list<int>  $assetIds
     * @return array<int, list<array>>
     */
    public function feedbackByAsset(User $owner, Customer $business, AgentHire $hire, array $assetIds): array
    {
        if (! $assetIds || $hire->customer_id !== $business->id || $hire->status === 'paused') {
            return [];
        }

        $reviews = $this->current($business, $hire)->where('owner_id', $owner->id)->whereIn('asset_id', $assetIds)
            ->whereIn('reviewer_id', $this->reviewers($business, $owner)->select('users.id')->getQuery())
            ->latest('updated_at')->get();
        $feedback = [];
        foreach ($reviews as $review) {
            $feedback[$review->asset_id][] = [
                'review_uuid' => $review->uuid, 'status' => $review->status,
                'caption' => $review->caption, 'comment' => $review->comment,
                'updated_at' => $review->updated_at->toISOString(),
            ];
        }

        return $feedback;
    }

    public function share(User $owner, Customer $customer, array $input): void
    {
        DB::transaction(function () use ($owner, $customer, $input) {
            $business = Customer::lockForUpdate()->findOrFail($customer->id);
            $hire = $this->studio->access($owner, $business);
            $asset = StudioAsset::forCustomer($business)->where('agent_hire_id', $hire->id)
                ->where('status', 'ready')->where('uuid', $input['asset'])->firstOrFail();
            abort_unless($owner->can('view', $asset), 404);

            $recipients = $this->reviewers($business, $owner)->whereIn('users.uuid', $input['reviewers'])->pluck('users.id');
            if ($recipients->count() !== count($input['reviewers'])) {
                throw ValidationException::withMessages(['reviewers' => 'Choose current, verified members of this business.']);
            }

            $sent = CreativeReview::forCustomer($business)->where('owner_id', $owner->id);
            if ((clone $sent)->whereNull('revoked_at')->where('asset_id', $asset->id)->whereIn('reviewer_id', $recipients)->exists()) {
                throw ValidationException::withMessages(['reviewers' => 'This version is already shared with someone on the list. Check the reviewers.']);
            }
            $parent = $asset->parent_uuid;
            $version = $parent ? 1 + (int) $sent->whereHas('asset', fn ($query) => $query->where('uuid', $parent))->max('version') : 1;
            foreach ($recipients as $recipient) {
                $review = new CreativeReview;
                $review->customer_id = $business->id;
                $review->owner_id = $owner->id;
                $review->asset_id = $asset->id;
                $review->reviewer_id = $recipient;
                $review->version = $version;
                $review->caption = $input['caption'] ?? null;
                $review->save();
            }
        });
    }

    /** Lock the business before the review so concurrent retries cannot consume duplicate attempts. */
    public function revise(User $owner, Customer $customer, CreativeReview $review, string $instruction): void
    {
        DB::transaction(function () use ($owner, $customer, $review, $instruction) {
            $business = Customer::lockForUpdate()->findOrFail($customer->id);
            $hire = $this->studio->access($owner, $business);
            $locked = $this->current($business, $hire)->lockForUpdate()->findOrFail($review->id);
            abort_unless($owner->can('update', $locked), 404);
            if ($locked->status !== 'changes_requested' || ($locked->revision && $locked->revision->status !== 'failed')) {
                throw ValidationException::withMessages(['prompt' => 'This review is not waiting for a new revision. Refresh to see the latest work.']);
            }
            $asset = $locked->asset;
            $image = $this->studio->queue($owner, $business, [
                'title' => 'Creative revision '.($locked->version + 1), 'count' => 1,
                'format' => $asset->format === 'original' ? 'square' : $asset->format,
                'parent_uuid' => $asset->uuid, 'prompt' => $instruction, 'caption' => $locked->caption,
            ])->sole();

            // This relationship is private. Only another explicit share creates a review of the new image.
            $locked->revision_asset_id = $image->id;
            $locked->save();
        });
    }
}
