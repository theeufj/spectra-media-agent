<?php

namespace App\Http\Controllers;

use App\Models\ContentPost;
use App\Models\Customer;
use App\Models\MarketingDestination;
use App\Models\MarketingExecution;
use App\Models\MarketingPlan;
use App\Models\StudioAsset;
use App\Services\AgentWork\AgentTools;
use App\Services\AgentWork\EditorialDrafts;
use App\Services\AgentWork\Execution\ActionRecovery;
use App\Services\AgentWork\Execution\Destinations;
use App\Services\AgentWork\Execution\ExecutionBlocked;
use App\Services\AgentWork\Execution\MarketingActions;
use App\Services\AgentWork\Execution\PostImages;
use App\Services\AgentWork\Execution\PublishingAccess;
use App\Services\AgentWork\Marketing\BrandRules;
use App\Services\AgentWork\PostPerformance;
use App\Services\Creative\StudioContext;
use App\Services\Creative\StudioWorkspace;
use Carbon\CarbonImmutable;
use DateTimeZone;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

final class ContentStudioController extends Controller
{
    public function __construct(private readonly AgentTools $tools, private readonly StudioWorkspace $studio, private readonly MarketingActions $actions) {}

    private function owner(Request $request, Customer $customer, ?ContentPost $post = null): void
    {
        $this->tools->requireOwner($request->user(), $customer);
        if ($post) {
            abort_unless($post->customer_id === $customer->id && $post->user_id === $request->user()->id, 404);
        }
    }

    public function index(Request $request, Customer $customer, Destinations $destinations, StudioContext $copy, PublishingAccess $access, EditorialDrafts $drafts): Response
    {
        $this->owner($request, $customer);
        $query = $request->validate(['month' => ['sometimes', 'date_format:Y-m', 'regex:/^(19|20|21)[0-9]{2}-[01][0-9]$/D'], 'focus' => 'nullable|uuid', 'draft' => 'nullable|uuid']);
        $zone = $customer->timezone ?: 'UTC';
        $today = CarbonImmutable::now($zone);
        $month = $query['month'] ?? $today->format('Y-m');
        $start = CarbonImmutable::parse($month.'-01', $zone);
        $end = $start->addMonth();
        $hire = $this->studio->hire($customer);
        $targets = $destinations->options($customer, true);
        $assigned = $customer->agentHires()->where('operator_managed', true)->where('status', 'active')->pluck('role');
        $bound = MarketingDestination::forCustomer($customer)->whereIn('channel', Destinations::SOCIAL)
            ->whereNotNull('binding')->get()->keyBy('channel');
        $channels = [];
        foreach (Destinations::SOCIAL as $key) {
            $destination = $bound->get($key);
            $binding = $destination?->binding;
            $channels[$key] = [
                'assigned' => $assigned->contains(Destinations::CHANNELS[$key]['agent']),
                'bound' => $destination !== null,
                'revision' => $destination?->revision,
                'destination' => ! $binding ? null : match ($key) {
                    'instagram' => 'Instagram #'.$binding['instagram_id'],
                    'facebook' => 'Page #'.$binding['page_id'],
                    'google_business_profile' => 'Location #'.$binding['location_id'],
                },
                'label' => $key === 'facebook' ? 'Facebook' : Destinations::CHANNELS[$key]['name'],
                'connected' => isset($targets[$key]), 'agent' => str(Destinations::CHANNELS[$key]['agent'])->headline()->replace('Seo', 'SEO')->toString()];
        }
        $base = route('agents.content.index', $customer);
        Inertia::encryptHistory();

        return Inertia::render('Agents/ContentStudio', [
            'business' => $customer->only('name', 'uuid', 'website'), 'timezone' => $zone, 'today' => $today->toDateString(),
            'publishing' => fn () => $access->view($request, $customer),
            'publishingError' => $request->session()->get('publishingError'),
            'month' => $month, 'focus' => $query['focus'] ?? null, 'channels' => $channels,
            'indexUrl' => $base, 'workspaceUrl' => route('agents.workspace', $customer),
            'studioUrl' => $hire ? route('agents.studio.index', $customer) : null,
            'showSocialDrafts' => isset($query['draft']),
            'prepareWeekUrl' => route('agents.content.prepare-week', $customer),
            'socialDrafts' => function () use ($request, $customer, $drafts, $query, $zone) {
                $ideas = $drafts->captions($customer, $query['draft'] ?? null);
                if (! $ideas) {
                    return [];
                }
                $existing = ContentPost::forCustomer($customer)->where('user_id', $request->user()->id)
                    ->where('editorial_slot', 'like', $ideas[0]['work'].':%')->get()->keyBy('editorial_slot');
                foreach ($ideas as &$idea) {
                    $post = $existing->get($idea['work'].':'.$idea['channel']);
                    $idea['preparedUrl'] = $post ? route('agents.content.index', [$customer,
                        'month' => ($post->publish_at ?? $post->created_at)->setTimezone($zone)->format('Y-m'), 'focus' => $post->uuid]) : null;
                }

                return $ideas;
            },
            'copy' => fn () => $hire ? array_intersect_key($copy->copy($customer, $hire), ['headlines' => true, 'descriptions' => true]) : [],
            'assets' => fn () => $hire ? StudioAsset::forCustomer($customer)->where('agent_hire_id', $hire->id)
                ->where('status', 'ready')->whereNotNull('approved_at')->orderByDesc('favourite')->latest('id')->get()
                ->map(fn (StudioAsset $asset) => ['uuid' => $asset->uuid, 'title' => $asset->settings['title'] ?? 'Studio image',
                    'thumbnailUrl' => route('agents.studio.image', [$customer, $asset, 'thumbnail' => 1]),
                    'imageUrl' => route('agents.studio.image', [$customer, $asset])]) : [],
            'posts' => fn () => ContentPost::forCustomer($customer)->where('user_id', $request->user()->id)
                ->whereRaw('COALESCE(publish_at, created_at) >= ? AND COALESCE(publish_at, created_at) < ?', [$start->utc(), $end->utc()])
                ->with('execution')->orderByRaw('COALESCE(publish_at, created_at), id')->get()
                ->map(fn (ContentPost $post) => $this->present($post, $customer, $zone,
                    $assigned->contains('social_media_manager') && isset($targets[$post->channel])
                    && $post->execution?->revision === $bound->get($post->channel)?->revision)),
        ]);
    }

    private function present(ContentPost $post, Customer $business, string $zone, bool $canRead): array
    {
        $execution = $post->execution;
        $args = [$business, $post];
        $canRead = $canRead && $execution?->status === 'succeeded' && in_array($post->channel, ['facebook', 'instagram'], true)
            && $execution->finished_at?->gte(now()->subDays(60));

        return [
            'uuid' => $post->uuid, 'revision' => $post->revision, 'channel' => $post->channel,
            'input' => $post->content, 'schedule' => $post->publish_at?->setTimezone($zone)->format('Y-m-d\TH:i'),
            'day' => ($post->publish_at ?? $post->created_at->toImmutable())->setTimezone($zone)->toDateString(),
            'status' => $execution->status ?? 'draft', 'execution' => $execution ? [
                ...$execution->only('uuid', 'preview', 'expires_at', 'receipt', 'finished_at'),
                'recovery' => ActionRecovery::summary($execution),
            ] : null,
            'url' => route('agents.content.update', $args), 'previewUrl' => route('agents.content.preview', $args),
            'decideUrl' => route('agents.content.decide', $args),
            'performanceUrl' => $canRead || $post->engagement ? route('agents.content.performance', $args) : null,
            'canReadPerformance' => $canRead,
            'engagement' => $post->engagement ? array_intersect_key($post->engagement, array_flip(['metric', 'count', 'checked'])) : null,
            'reviewImageUrl' => $post->channel === 'instagram' && $execution?->status === 'review'
                ? route('agents.content.review-image', [$business, $post, $execution->uuid]) : null,
        ];
    }

    public function reviewImage(Request $request, Customer $customer, ContentPost $post, string $executionUuid, PostImages $images): \Illuminate\Http\Response
    {
        $this->owner($request, $customer, $post);
        abort_unless($post->channel === 'instagram' && $this->studio->hire($customer), 404);
        $execution = $post->execution()->where('customer_id', $customer->id)->where('requested_by', $request->user()->id)
            ->where('uuid', $executionUuid)->where('channel', 'instagram')->where('status', 'review')->where('expires_at', '>', now())->firstOrFail();
        $image = $execution->payload['image'] ?? null;
        abort_unless(is_array($image) && isset($image['uuid']) && $image['uuid'] === ($post->content['asset_uuid'] ?? null), 404);
        try {
            $bytes = $images->verifiedBytes($customer, $image);
        } catch (ExecutionBlocked) {
            abort(404);
        }

        return response($bytes, 200, ['Content-Type' => 'image/jpeg', 'Cache-Control' => 'private, no-store']);
    }

    /** Interpret the business's wall time exactly, including gaps and duplicated times at DST boundaries. */
    private function instant(?string $value, Customer $customer): ?CarbonImmutable
    {
        if ($value === null) {
            return null;
        }
        $zone = new DateTimeZone($customer->timezone ?: 'UTC');
        $wall = CarbonImmutable::parse($value, 'UTC');
        $offsets = array_unique(array_column($zone->getTransitions($wall->timestamp - 86400, $wall->timestamp + 86400) ?: [], 'offset'));
        $matches = [];
        foreach ($offsets ?: [$zone->getOffset($wall)] as $offset) {
            $at = $wall->subSeconds($offset);
            if ($at->setTimezone($zone)->format('Y-m-d\TH:i') === $value) {
                $matches[] = $at;
            }
        }
        if (count($matches) !== 1 || ! $matches[0]->isFuture()) {
            throw ValidationException::withMessages(['schedule' => 'Choose a future time in the business timezone. Avoid skipped or repeated hours when the clocks change.']);
        }

        return $matches[0];
    }

    /** Only dated private drafts. Never choose an asset, issue an approval or queue publication. */
    public function prepareWeek(Request $request, Customer $customer, EditorialDrafts $drafts): RedirectResponse
    {
        $this->owner($request, $customer);
        $data = $request->validate([
            'work' => 'required|uuid', 'time' => 'required|date_format:H:i',
            'channels' => 'required|array|list|min:1|max:3',
            'channels.*' => ['required', 'distinct:strict', Rule::in(Destinations::SOCIAL)],
        ]);
        $first = DB::transaction(function () use ($customer, $request, $data, $drafts) {
            $business = Customer::lockForUpdate()->findOrFail($customer->id);
            $this->owner($request, $business);
            $author = $request->user()->id;
            $ideas = collect($drafts->captions($business, $data['work']))->keyBy('channel');
            $rules = MarketingPlan::forCustomer($business)->where('status', 'active')->lockForUpdate()->first()?->settings['automation'] ?? [];
            $first = null;
            foreach ($data['channels'] as $channel) {
                $idea = $ideas->get($channel);
                if (empty($idea['day'])) {
                    throw ValidationException::withMessages(['channels' => 'Check the latest Social Media Manager report for available dates.']);
                }
                $slot = $data['work'].':'.$channel;
                $existing = ContentPost::forCustomer($business)->where('user_id', $author)->where('editorial_slot', $slot)->first();
                if ($existing) {
                    $first ??= $existing;

                    continue;
                }
                if (! BrandRules::allows($idea['message'], $rules)) {
                    throw ValidationException::withMessages(['channels' => 'The suggested wording conflicts with your brand rules. Edit that caption individually.']);
                }
                $at = $this->instant($idea['day'].'T'.$data['time'], $business);
                $day = $at->setTimezone($business->timezone ?: 'UTC')->startOfDay();
                $start = $day->utc();
                $end = $day->addDay()->utc();
                $busy = ContentPost::forCustomer($business)->where('user_id', $author)->where('channel', $channel)
                    ->where('publish_at', '>=', $start)->where('publish_at', '<', $end)->whereDoesntHave('execution')->exists()
                    || MarketingExecution::forCustomer($business)->where('channel', $channel)
                        ->where('publish_at', '>=', $start)->where('publish_at', '<', $end)
                        ->whereIn('status', ['review', 'scheduled', 'queued', 'running', 'succeeded', 'unconfirmed'])->exists();
                if ($busy) {
                    throw ValidationException::withMessages(['channels' => Destinations::CHANNELS[$channel]['name'].' already has a post on '.$idea['day'].'. Unselect this channel or edit its date separately.']);
                }
                $post = ContentPost::create(['customer_id' => $business->id, 'user_id' => $author, 'channel' => $channel,
                    'editorial_slot' => $slot, 'revision' => 1, 'content' => ['message' => $idea['message']], 'publish_at' => $at]);
                $first ??= $post;
            }

            return $first;
        });

        return $this->backToPost($customer, $first);
    }

    public function performance(Request $request, Customer $customer, ContentPost $post, PostPerformance $performance): RedirectResponse
    {
        $this->owner($request, $customer, $post);
        $data = $request->validate(['decision' => 'required|in:share,remove']);
        if ($data['decision'] === 'remove') {
            $post->update(['engagement' => null]);
        } else {
            try {
                $performance->capture($request->user(), $customer, $post);
            } catch (ExecutionBlocked $e) {
                throw ValidationException::withMessages(['performance' => $e->getMessage()]);
            }
        }

        return $this->backToPost($customer, $post);
    }

    public function store(Request $request, Customer $customer): RedirectResponse
    {
        return $this->save($request, $customer, null);
    }

    public function update(Request $request, Customer $customer, ContentPost $post): RedirectResponse
    {
        return $this->save($request, $customer, $post);
    }

    private function save(Request $request, Customer $customer, ?ContentPost $post): RedirectResponse
    {
        $this->owner($request, $customer, $post);
        $data = $request->validate([
            'schedule' => ['nullable', 'date_format:Y-m-d\TH:i', 'regex:/^2[01]\d{2}-/'],
            'revision' => $post ? 'required|integer|min:1' : 'missing',
            'posts' => 'required|array|list|min:1|max:'.($post ? 1 : 3),
            'posts.*' => 'array:channel,message,asset_uuid,cta_url',
            'posts.*.channel' => ['required', 'distinct:strict', Rule::in(Destinations::SOCIAL)],
            'posts.*.message' => 'required|string|max:2200',
            'posts.*.asset_uuid' => 'nullable|uuid',
            'posts.*.cta_url' => 'nullable|string|url:https|max:1024',
        ]);
        $first = DB::transaction(function () use ($data, $customer, $request, $post) {
            $business = Customer::lockForUpdate()->findOrFail($customer->id);
            $this->owner($request, $business, $post);
            $at = $this->instant($data['schedule'] ?? null, $business);
            $draft = $post ? $this->editable($business, $post, $data['revision']) : null;
            $first = null;
            foreach ($data['posts'] as $i => $input) {
                $channel = $input['channel'];
                unset($input['channel']);
                $input = array_filter($input, fn ($v) => $v !== null);
                $limit = match ($channel) {
                    'instagram' => 2200, 'facebook' => 2000, default => 1500,
                };
                if (mb_strlen($input['message']) > $limit) {
                    throw ValidationException::withMessages(["posts.$i.message" => "Keep the caption to $limit characters."]);
                }
                if (isset($input['cta_url']) && ($channel !== 'google_business_profile' ||
                    strcasecmp((string) parse_url($input['cta_url'], PHP_URL_HOST), (string) parse_url($business->website, PHP_URL_HOST)) !== 0)) {
                    throw ValidationException::withMessages(["posts.$i.cta_url" => 'Use a Google Learn more link on the business website.']);
                }
                if (isset($input['asset_uuid'])) {
                    $hire = $this->studio->hire($business);
                    if (! $hire || ! StudioAsset::forCustomer($business)->where('agent_hire_id', $hire->id)
                        ->where('uuid', $input['asset_uuid'])->where('status', 'ready')->whereNotNull('approved_at')->exists()) {
                        throw ValidationException::withMessages(["posts.$i.asset_uuid" => 'Choose an approved image from this business’s Creative Studio.']);
                    }
                }
                $current = $draft ?? new ContentPost(['customer_id' => $business->id, 'user_id' => $request->user()->id]);
                $current->fill(['revision' => ($current->revision ?? 0) + 1, 'channel' => $channel, 'content' => $input, 'publish_at' => $at])->save();
                $first ??= $current;
            }

            return $first;
        });

        return $this->backToPost($customer, $first);
    }

    private function editable(Customer $business, ContentPost $post, int $revision): ContentPost
    {
        $draft = ContentPost::forCustomer($business)->lockForUpdate()->findOrFail($post->id);
        if ($draft->revision !== $revision || $draft->execution()->exists()) {
            throw ValidationException::withMessages(['post' => 'This post has changed or entered review. Refresh before editing.']);
        }

        return $draft;
    }

    public function destroy(Request $request, Customer $customer, ContentPost $post): RedirectResponse
    {
        $this->owner($request, $customer, $post);
        $data = $request->validate(['revision' => 'required|integer|min:1']);
        DB::transaction(fn () => $this->editable($customer, $post, $data['revision'])->delete());

        return $this->backToPost($customer, $post, false);
    }

    public function preview(Request $request, Customer $customer, ContentPost $post): RedirectResponse
    {
        $this->owner($request, $customer, $post);
        $data = $request->validate(['revision' => 'required|integer|min:1']);
        if ((int) $data['revision'] !== $post->revision || $post->execution()->exists()) {
            throw ValidationException::withMessages(['post' => 'Refresh the calendar before reviewing this post.']);
        }
        try {
            $this->actions->prepare($request->user(), $customer, $post->channel, $post->content, null, $post);
        } catch (ExecutionBlocked $e) {
            throw ValidationException::withMessages(['post' => $e->getMessage()]);
        }

        return $this->backToPost($customer, $post);
    }

    public function decide(Request $request, Customer $customer, ContentPost $post): RedirectResponse
    {
        $this->owner($request, $customer, $post);
        $data = $request->validate(['decision' => 'required|in:approve,cancel', 'confirm' => 'accepted_if:decision,approve', 'execution_uuid' => 'required|uuid']);
        $execution = $post->execution()->where('customer_id', $customer->id)->where('uuid', $data['execution_uuid'])->firstOrFail();
        try {
            $this->actions->decide($request->user(), $customer, $execution, $data['decision'] === 'cancel');
        } catch (ExecutionBlocked $e) {
            throw ValidationException::withMessages(['post' => $e->getMessage()]);
        }

        return $this->backToPost($customer, $post);
    }

    private function backToPost(Customer $business, ContentPost $post, bool $focus = true): RedirectResponse
    {
        return redirect()->route('agents.content.index', [$business,
            'month' => ($post->publish_at ?? $post->created_at->toImmutable())->setTimezone($business->timezone ?: 'UTC')->format('Y-m'),
            'focus' => $focus ? $post->uuid : null]);
    }
}
