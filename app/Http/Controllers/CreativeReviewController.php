<?php

namespace App\Http\Controllers;

use App\Models\AgentHire;
use App\Models\CreativeReview;
use App\Models\Customer;
use App\Models\StudioAsset;
use App\Models\User;
use App\Services\Creative\CreativeReviews;
use App\Services\Creative\StudioContext;
use App\Services\Creative\StudioFiles;
use App\Services\Creative\StudioWorkspace;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

final class CreativeReviewController extends Controller
{
    public function __construct(private readonly StudioWorkspace $studio, private readonly CreativeReviews $reviews) {}

    private function access(Request $request, Customer $customer): AgentHire
    {
        $user = $request->user();
        abort_if($request->session()->has('impersonate_user_id') || $user->banned_at, 403);
        abort_unless($user->hasVerifiedEmail() && $user->can('view', $customer) && $user->customers()->whereKey($customer->id)->exists(), 404);

        return $this->studio->hire($customer) ?? abort(404);
    }

    public function index(Request $request, Customer $customer, StudioContext $context): Response
    {
        $user = $request->user();
        $hire = $this->access($request, $customer);
        $owner = $user->isOwnerOf($customer);
        if ($owner) {
            $this->studio->expireStalled($hire);
        }
        $selected = $request->validate(['asset' => 'sometimes|required|uuid'])['asset'] ?? null;
        $composer = null;
        if ($selected) {
            abort_unless($owner, 404);
            $asset = StudioAsset::forCustomer($customer)->where('agent_hire_id', $hire->id)
                ->where('status', 'ready')->where('uuid', $selected)->firstOrFail();
            $this->authorize('view', $asset);
            $copy = $context->copy($customer, $hire);
            $composer = [
                'uuid' => $asset->uuid, 'caption' => $asset->settings['caption'] ?? '',
                'preview' => route('agents.studio.image', [$customer, $asset, 'thumbnail' => 1]),
                'reviewers' => $this->reviews->reviewers($customer, $user)->orderBy('users.name')
                    ->get()->map(fn (User $member) => $member->only('uuid', 'name', 'email')),
                'copy' => [...$copy['headlines'], ...$copy['descriptions']],
                'url' => route('agents.creative-reviews.store', $customer),
            ];
        }
        Inertia::encryptHistory();
        $response = Inertia::render('Agents/CreativeReviews', [
            'business' => $customer->only('uuid', 'name'),
            'workspaceUrl' => route('agents.workspace', $customer),
            'studioUrl' => $owner ? route('agents.studio.index', $customer) : null,
            'indexUrl' => route('agents.creative-reviews.index', $customer),
            'composer' => $composer,
            'reviews' => fn () => $this->inbox($user, $customer, $hire),
        ])->toResponse($request);
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }

    /** A revision made in chat or the portal counts only after it is shared with this same reviewer. */
    private function inbox(User $user, Customer $customer, AgentHire $hire): array
    {
        $reviews = $this->reviews->inbox($customer, $hire, $user)
            ->with(['owner:id,name', 'reviewer:id,name', 'asset:id,uuid,parent_uuid', 'revision:id,uuid,status,customer_id,agent_hire_id'])
            ->latest('id')->get();
        $sent = [];
        foreach ($reviews as $review) {
            if ($review->owner_id === $user->id && $review->asset?->parent_uuid) {
                $sent[$review->reviewer_id][$review->asset->parent_uuid] = true;
            }
        }

        return $reviews->map(fn (CreativeReview $review) => $this->present($user, $customer, $review,
            isset($sent[$review->reviewer_id][$review->asset?->uuid])))->all();
    }

    /** Do not include the original asset identifier, prompt, source material or private revision for a recipient. */
    private function present(User $user, Customer $customer, CreativeReview $review, bool $revisionShared): array
    {
        $sent = $review->owner_id === $user->id;
        $args = [$customer, $review];
        $image = $sent ? $review->revision : null;

        return [
            ...$review->only('uuid', 'status', 'version', 'caption', 'comment'),
            'sent' => $sent,
            'person' => $sent ? $review->reviewer->name : $review->owner->name,
            'sharedAt' => $review->created_at->toISOString(),
            'preview' => route('agents.creative-reviews.preview', $args),
            ...($sent ? [
                'revisionShared' => $revisionShared,
                'revokeUrl' => route('agents.creative-reviews.destroy', $args),
                'reviseUrl' => route('agents.creative-reviews.revision', $args),
                'revision' => $image && $image->customer_id === $customer->id ? [
                    'status' => $image->status,
                    'url' => $image->status === 'ready' ? route('agents.creative-reviews.index', [$customer, 'asset' => $image->uuid]) : null,
                ] : null,
            ] : ['feedbackUrl' => route('agents.creative-reviews.feedback', $args)]),
        ];
    }

    public function preview(Request $request, Customer $customer, CreativeReview $review, StudioFiles $files): Response
    {
        $hire = $this->access($request, $customer);
        abort_unless($review->customer_id === $customer->id && $request->user()->can('view', $review), 404);
        $asset = $review->asset;
        abort_unless($asset && $asset->customer_id === $customer->id && $asset->agent_hire_id === $hire->id && $asset->status === 'ready', 404);

        return response($files->read($asset->path(true)), 200, ['Content-Type' => 'image/jpeg', 'Cache-Control' => 'private, no-store']);
    }

    public function store(Request $request, Customer $customer): RedirectResponse
    {
        $this->studio->access($request->user(), $customer);
        $this->reviews->share($request->user(), $customer, $request->validate([
            'asset' => 'required|uuid', 'reviewers' => 'required|array|list|min:1|max:20',
            'reviewers.*' => 'required|uuid|distinct', 'caption' => 'nullable|string|max:2200',
        ]));

        return $this->backToReviews($customer, 'Shared in Creative Review. Only the selected reviewers can see this request.');
    }

    public function feedback(Request $request, Customer $customer, CreativeReview $review): RedirectResponse
    {
        $hire = $this->access($request, $customer);
        abort_unless($review->customer_id === $customer->id && $request->user()->can('respond', $review), 404);
        $data = $request->validate([
            'status' => 'required|in:recommended,changes_requested',
            'comment' => 'required_if:status,changes_requested|nullable|string|max:1500',
        ]);
        DB::transaction(function () use ($customer, $hire, $review, $request, $data) {
            $locked = $this->reviews->current($customer, $hire)->lockForUpdate()->findOrFail($review->id);
            abort_unless($request->user()->can('respond', $locked), 404);
            if ($locked->status !== 'pending') {
                throw ValidationException::withMessages(['status' => 'This version has already been reviewed. Refresh to see the feedback.']);
            }
            $locked->status = $data['status'];
            $locked->comment = $data['comment'] ?? null;
            $locked->save();
        });

        return $this->backToReviews($customer, 'Feedback saved. Nothing was published.');
    }

    public function revision(Request $request, Customer $customer, CreativeReview $review): RedirectResponse
    {
        abort_unless($review->customer_id === $customer->id && $request->user()->can('update', $review), 404);
        $prompt = $request->validate(['prompt' => 'required|string|min:5|max:2500'])['prompt'];
        $this->reviews->revise($request->user(), $customer, $review, $prompt);

        return $this->backToReviews($customer, 'Private revision requested. Review it before sharing again.');
    }

    public function destroy(Request $request, Customer $customer, CreativeReview $review): RedirectResponse
    {
        abort_unless($review->customer_id === $customer->id && $request->user()->can('delete', $review), 404);
        $review->forceFill(['revoked_at' => now()])->save();

        return $this->backToReviews($customer, 'Review access removed for this version.');
    }

    private function backToReviews(Customer $customer, string $message): RedirectResponse
    {
        return redirect()->route('agents.creative-reviews.index', $customer)->with('success', $message);
    }
}
