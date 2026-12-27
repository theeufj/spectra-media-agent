<?php

namespace Tests\Feature;

use App\Jobs\ExecuteMarketingAction;
use App\Jobs\RunAgentWork;
use App\Models\AgentHire;
use App\Models\AgentInvestigation;
use App\Models\AgentWorkItem;
use App\Models\ContentPost;
use App\Models\Customer;
use App\Models\MarketingExecution;
use App\Models\MarketingPlan;
use App\Models\User;
use App\Services\AgentWork\AgentCatalogue;
use App\Services\AgentWork\AgentTools;
use App\Services\AgentWork\AgentWork;
use App\Services\AgentWork\Marketing\PlanContent;
use App\Services\AgentWork\WorkspaceInvitations;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

final class MarketingPlanContentTest extends TestCase
{
    use DatabaseTransactions;

    private Customer $business;

    private User $owner;

    private AgentHire $producer;

    private AgentWorkItem $draft;

    private MarketingPlan $plan;

    private AgentInvestigation $run;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config(['agent_work.enabled' => true, 'services.google.credentials_path' => null,
            'services.openrouter.api_key' => null, 'services.xai.api_key' => null]);
        Mail::fake();
        $this->owner = User::factory()->create();
        $this->business = app(WorkspaceInvitations::class)->create($this->owner->email, ['ad_creative_producer', 'seo_auditor']);
        $this->business->users()->attach($this->owner, ['role' => 'owner']);
        $this->actingAs($this->owner)->post(route('agents.setup', $this->business), [
            'website' => '1.1.1.1/shop', 'timezone' => 'Australia/Sydney',
        ])->assertSessionHasNoErrors()->assertRedirect();
        $this->business->refresh();
        app(AgentTools::class)->grant($this->owner, $this->business, 'brief', 'brief', 'Brief', [
            'brief' => "Bicycle repairs\nInternal business notes.",
        ]);
        $hires = $this->business->agentHires()->get();
        $this->producer = $hires->sole('role', 'ad_creative_producer');
        $this->draft = $this->producer->workItems()->where('status', 'queued')->sole();
        (new RunAgentWork($this->business->id, $this->producer->id, $this->draft->id))
            ->handle(app(AgentWork::class), app(AgentCatalogue::class));
        $this->assertSame('completed', $this->draft->refresh()->status);
        $this->plan = MarketingPlan::create([
            'customer_id' => $this->business->id, 'user_id' => $this->owner->id, 'revision' => 1,
            'status' => 'active', 'timezone' => 'Australia/Sydney',
            'team' => $hires->map(fn ($hire) => $hire->uuid.':'.$hire->scope_version)->all(),
            'settings' => ['objective' => 'Private objective', 'period' => 'monthly', 'goal' => 'creative',
                'weekday' => 1, 'hour' => 9, 'promotions' => [], 'channels' => ['facebook', 'google_business_profile', 'instagram']],
        ]);
        $this->run = AgentInvestigation::create([
            'customer_id' => $this->business->id, 'requested_by' => $this->owner->id,
            'marketing_plan_id' => $this->plan->id, 'plan_revision' => 1,
            'request_id' => (string) Str::uuid(), 'goal' => 'creative',
            'delegations' => ['ad_creative_producer' => ['agent_uuid' => $this->producer->uuid,
                'work_uuid' => $this->draft->uuid, 'version' => $this->producer->scope_version]],
        ]);
    }

    private function prepare(): array
    {
        return app(PlanContent::class)->prepare($this->business, $this->plan, $this->run);
    }

    public function test_private_content_studio_drafts_only_once_without_images_schedules_or_publication(): void
    {
        $statuses = $this->prepare();
        $this->assertEquals(['facebook' => 'drafted', 'instagram' => 'drafted', 'google_business_profile' => 'drafted'], $statuses);
        $this->run->content_results = $statuses;
        $this->run->save();
        $this->run->refresh();
        $this->assertSame($statuses, $this->prepare());
        $posts = ContentPost::forCustomer($this->business)->get();
        $this->assertCount(3, $posts);
        foreach ($posts as $post) {
            $this->assertSame($this->owner->id, $post->user_id);
            $this->assertSame(1, $post->revision);
            $this->assertNull($post->publish_at);
            $this->assertSame(['message'], array_keys($post->content));
            $this->assertStringContainsString('Bicycle repairs', $post->content['message']);
            $this->assertStringNotContainsString('Internal business notes', $post->content['message']);
            $this->assertStringNotContainsString('Private objective', $post->content['message']);
        }
        $list = $this->get(route('agents.content.index', $this->business))->assertOk()->viewData('page')['props']['posts'];
        $this->assertCount(3, $list);
        $this->assertSame(['draft', 'draft', 'draft'], array_column($list, 'status'));
        $this->assertFalse(MarketingExecution::forCustomer($this->business)->exists());
        Queue::assertNotPushed(ExecuteMarketingAction::class);
        Http::assertNothingSent();
    }

    public function test_only_selected_channels_and_assignments_are_used(): void
    {
        $this->plan->settings = ['channels' => ['google_business_profile', 'facebook', 'facebook', 'mailchimp']];
        $this->plan->team = [$this->producer->uuid.':'.$this->producer->scope_version];
        $this->assertEquals(['google_business_profile' => 'needs_agent', 'facebook' => 'drafted'], $this->prepare());
        $this->assertSame('facebook', ContentPost::forCustomer($this->business)->sole()->channel);
    }

    public function test_brand_rules_only_allow_the_exact_caption_for_each_channel(): void
    {
        $this->plan->settings = ['automation' => [
            'blocked_terms' => ['guaranteed'], 'required_terms' => ['city bikes'],
        ]] + $this->plan->settings;
        $event = $this->draft->events()->where('event', 'completed')->sole();
        $event->update(['evidence' => ['findings' => [
            ['title' => 'Headline 1', 'detail' => 'City Bikes'],
            ['title' => 'Description 1', 'detail' => 'Book bicycle repairs.'],
            ['title' => 'Headline 2', 'detail' => 'City Bikes'],
            ['title' => 'Description 2', 'detail' => 'Guaranteed bicycle repairs.'],
        ]] + $event->evidence]);

        // Instagram uses the second pair. Business Profile only uses the first description.
        $statuses = $this->prepare();
        $this->assertEquals(['facebook' => 'drafted', 'instagram' => 'brand_review', 'google_business_profile' => 'brand_review'], $statuses);
        $this->run->update(['content_results' => $statuses]);
        $this->assertSame($statuses, $this->prepare());
        $post = ContentPost::forCustomer($this->business)->sole();
        $this->assertSame('facebook', $post->channel);
        $this->assertSame("City Bikes\n\nBook bicycle repairs.", $post->content['message']);
        $this->assertNull($post->publish_at);
        Queue::assertNotPushed(ExecuteMarketingAction::class);
        Http::assertNothingSent();
    }

    public function test_no_draft_when_unselected_paused_superseded_or_from_another_business(): void
    {
        $this->plan->settings = ['channels' => []];
        $this->assertSame([], $this->prepare());
        $this->plan->refresh();
        $this->run->delegations = ['conversion_manager' => ['status' => 'queued']];
        $this->assertSame([], $this->prepare());
        $this->run->refresh();
        $this->plan->status = 'paused';
        $this->assertSame([], $this->prepare());
        $this->plan->refresh();
        $this->run->plan_revision++;
        $this->assertSame([], $this->prepare());
        $this->run->refresh();
        $this->run->customer_id = $this->business->id + 1;
        $this->assertSame([], $this->prepare());
        $this->assertFalse(ContentPost::forCustomer($this->business)->exists());
    }

    #[TestWith(['week_old'])]
    #[TestWith(['revoked_source'])]
    #[TestWith(['other_work'])]
    #[TestWith(['scope_changed'])]
    #[TestWith(['missing_grant'])]
    #[TestWith(['unapproved_figure'])]
    public function test_cannot_draft_from_outdated_or_unsafe_work(string $reason): void
    {
        $this->plan->settings = ['channels' => ['facebook']];
        $event = $this->draft->events()->where('event', 'completed')->sole();
        $report = $event->evidence;
        switch ($reason) {
            case 'week_old':
                $this->travel(8)->days();
                break;
            case 'revoked_source':
                $report['knowledge_sources'] = [['uuid' => (string) Str::uuid(), 'version' => 1]];
                $event->update(['evidence' => $report]);
                break;
            case 'other_work':
                $this->run->delegations = ['ad_creative_producer' => array_replace($this->run->delegations['ad_creative_producer'],
                    ['work_uuid' => (string) Str::uuid()])];
                break;
            case 'scope_changed':
                $this->producer->increment('scope_version');
                break;
            case 'missing_grant':
                app(AgentTools::class)->disconnect($this->owner, $this->business, 'brief');
                break;
            case 'unapproved_figure':
                $report['findings'][] = ['title' => 'Description 3', 'detail' => 'Only $300'];
                $event->update(['evidence' => $report]);
                break;
        }

        $this->assertSame(['facebook' => 'needs_copy'], $this->prepare());
        $this->assertFalse(ContentPost::forCustomer($this->business)->exists());
        Http::assertNothingSent();
    }
}
