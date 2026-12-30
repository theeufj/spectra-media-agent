<?php

namespace App\Services\AgentWork;

use App\Models\AgentHire;
use App\Models\ContentPost;
use App\Models\Customer;
use App\Models\MarketingDestination;
use App\Models\User;
use App\Services\AgentWork\Execution\Destinations;
use App\Services\AgentWork\Execution\ExecutionBlocked;
use App\Services\AgentWork\Execution\MetaPage;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** One owner-requested aggregate for one publication. Never fetch audience records or send counts to a writer. */
final readonly class PostPerformance
{
    private const METRICS = ['facebook' => 'reactions', 'instagram' => 'likes'];

    public function __construct(private AgentTools $tools, private Destinations $destinations) {}

    private function grant(User $owner, Customer $business, ContentPost $post): array
    {
        $this->tools->requireOwner($owner, $business);
        $action = $post->execution;
        $social = $this->tools->invitedHires($business)->where('role', 'social_media_manager')->where('status', 'active')->first();
        if (! $social || ! $this->tools->current($social, $business)) {
            throw new ExecutionBlocked('Activate Social Media Manager and check its access first.');
        }
        if (! $action || $post->user_id !== $owner->id || $post->customer_id !== $business->id
            || $action->requested_by !== $owner->id || $action->customer_id !== $business->id
            || $action->channel !== $post->channel || ! isset(self::METRICS[$post->channel])
            || ! $action->approved_at || $action->status !== 'succeeded' || ! $action->finished_at
            || $action->finished_at->isFuture() || $action->finished_at->lt(now()->subDays(60))) {
            throw new ExecutionBlocked('Choose a confirmed Facebook or Instagram publication from the last 60 days.');
        }
        $target = MarketingDestination::forCustomer($business)->where('channel', $post->channel)
            ->where('revision', $action->revision)->where('agent_hire_id', $action->agent_hire_id)->find($action->marketing_destination_id);
        $publisher = $target ? $this->destinations->hire($business, $target) : null;
        if (! $target || ! $publisher || $publisher->scope_version !== $action->scope_version) {
            throw new ExecutionBlocked('This publication no longer has the original active destination and access.');
        }

        return [$target, $social];
    }

    public function capture(User $owner, Customer $business, ContentPost $post): void
    {
        [$target, $social] = $this->grant($owner, $business, $post);
        $instagram = $post->channel === 'instagram';
        $reference = $post->execution->receipt['reference'] ?? null;
        $count = MetaPage::engagement($business, $target->binding, $instagram, $reference);

        DB::transaction(function () use ($owner, $business, $post, $social, $target, $count) {
            $business = Customer::lockForUpdate()->findOrFail($business->id);
            $current = ContentPost::forCustomer($business)->lockForUpdate()->findOrFail($post->id);
            [$destination, $agent] = $this->grant(User::findOrFail($owner->id), $business, $current);
            if (! $agent->is($social) || $agent->scope_version !== $social->scope_version || ! $destination->is($target)
                || $destination->revision !== $target->revision || ! $current->execution->is($post->execution)
                || $current->execution->receipt !== $post->execution->receipt || $current->engagement !== $post->engagement) {
                throw new ExecutionBlocked('Access or this result changed. Refresh before sharing.');
            }
            $current->engagement = [
                'agent' => $agent->id, 'scope' => $agent->scope_version, 'metric' => self::METRICS[$post->channel],
                'count' => $count, 'checked' => now()->toIso8601String(), 'format' => isset($post->content['asset_uuid']) ? 'photo' : 'text',
            ];
            $current->save();
        });
    }

    /** Compare the two newest owner-shared posts only at comparable ages and in the same format. */
    public function signals(AgentHire $hire): array
    {
        $business = $hire->customer;
        if (! $business instanceof Customer || $hire->role !== 'social_media_manager' || $hire->status !== 'active'
            || ! ContentPost::forCustomer($business)->whereNotNull('engagement')->exists() || ! $this->tools->current($hire, $business)) {
            return [];
        }
        $owners = $business->users()->wherePivot('role', 'owner')->whereNotNull('email_verified_at')->whereNull('banned_at')->pluck('users.id');
        $signals = [];
        foreach (MarketingDestination::forCustomer($business)->whereIn('channel', array_keys(self::METRICS))->get() as $target) {
            $publisher = $this->destinations->hire($business, $target);
            if (! $publisher) {
                continue;
            }
            $posts = ContentPost::forCustomer($business)->whereNotNull('engagement')->whereIn('user_id', $owners)
                ->where('content_posts.channel', $target->channel)
                ->join('marketing_executions as receipt', 'receipt.content_post_id', '=', 'content_posts.id')
                ->where('receipt.customer_id', $business->id)->where('receipt.marketing_destination_id', $target->id)
                ->where('receipt.channel', $target->channel)->where('receipt.revision', $target->revision)
                ->where('receipt.agent_hire_id', $publisher->id)->where('receipt.scope_version', $publisher->scope_version)
                ->whereColumn('receipt.requested_by', 'content_posts.user_id')->whereNotNull('receipt.approved_at')
                ->where('receipt.status', 'succeeded')->where('receipt.finished_at', '>=', now()->subDays(60))
                ->latest('receipt.finished_at')->limit(20)->get(['content_posts.engagement', 'receipt.finished_at as published']);
            $latest = null;
            foreach ($posts as $post) {
                $sample = $post->engagement;
                if ($sample['agent'] !== $hire->id || $sample['scope'] !== $hire->scope_version) {
                    continue;
                }
                $published = CarbonImmutable::parse($post->getAttribute('published'))->setTimezone($hire->timezone);
                $checked = CarbonImmutable::parse($sample['checked']);
                if ($checked->lt(now()->subDays(30)) || $checked->lt($published)) {
                    continue;
                }
                $age = intdiv($checked->timestamp - $published->timestamp, 86400);
                $score = $sample['count'].' '.$sample['metric'].' on the '.$published->format('j M').' '.$sample['format'].' post';
                if (! $latest) {
                    $latest = $sample + ['age' => $age, 'score' => $score, 'day' => $published->dayOfWeek];
                    $signals[$target->channel] = ['note' => 'Meta reported '.$score.' as of '.$checked->setTimezone($hire->timezone)->format('j M').'. Check another post of the same format at a similar age before comparing.'];
                } elseif ($age > 0 && $age === $latest['age'] && $latest['format'] === $sample['format']) {
                    $note = 'Meta reported '.$latest['score'].' versus '.$score.' after '.$age.' full '.($age === 1 ? 'day' : 'days').'. ';
                    if ($sample['count'] === $latest['count']) {
                        $signals[$target->channel] = ['test_question' => true, 'note' => $note.'Counts were equal. Test the opening question in this draft.'];
                    } else {
                        $weekday = $latest['count'] > $sample['count'] ? $latest['day'] : $published->dayOfWeek;
                        $signals[$target->channel] = ['weekday' => $weekday, 'note' => $note.'Try the same weekday as the stronger post. Compare engagement again at the same age. These counts do not measure sales.'];
                    }
                    break;
                }
            }
        }

        return $signals;
    }
}
