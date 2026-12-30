<?php

namespace Tests\Feature;

use App\Jobs\DraftLearnArticle;
use App\Jobs\Scheduled\MaintainKnowledgeHub;
use App\Models\ActivityLog;
use App\Models\LearnArticle;
use App\Models\Role;
use App\Models\User;
use App\Services\GeminiService;
use App\Services\Learn\HubEditorial;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class KnowledgeEditorTest extends TestCase
{
    use DatabaseTransactions;

    private const URL = '/admin/agents/learn';

    private const BRIEF = 'Use the approved public description of reports. A business owner chooses the reports to share.';

    private const COPY = [
        'title' => 'How do I choose reports to share?',
        'summary' => 'The business owner decides which agent reports a connected AI tool can read.',
        'sections' => [['Review access', 'Check the selected business and agents before approving the connection.']],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Http::fake();
        config(['agent_work.enabled' => true]);
    }

    private function admin(): User
    {
        $admin = User::factory()->create();
        $admin->roles()->attach(Role::unguarded(fn () => Role::firstOrCreate(['name' => 'admin'])));
        $this->actingAs($admin);

        return $admin;
    }

    private function requestDraft(): LearnArticle
    {
        $this->post(self::URL, [
            'section' => 'faqs', 'topic' => 'agents', 'slug' => 'choose-my-reports', 'brief' => self::BRIEF,
            'published' => self::COPY, 'auto_refresh' => true,
        ])->assertSessionHasNoErrors()->assertRedirect();
        $entry = LearnArticle::where('slug', 'choose-my-reports')->firstOrFail();
        Queue::assertPushed(DraftLearnArticle::class, fn ($job) => $job->articleId === $entry->id && $job->version === $entry->version);
        $this->assertNull($entry->published);
        $this->assertFalse($entry->auto_refresh);

        return $entry;
    }

    private function runDraft(DraftLearnArticle $job): void
    {
        app()->call([$job, 'handle']);
    }

    private function writer(callable $response): void
    {
        $provider = $this->createMock(GeminiService::class);
        $provider->method('isVertexConfigured')->willReturn(true);
        $provider->expects($this->once())->method('generateContent')->willReturnCallback($response);
        $this->app->instance(GeminiService::class, $provider);
    }

    private function generated(): array
    {
        $output = self::COPY;
        $output['sections'] = [['heading' => self::COPY['sections'][0][0], 'body' => self::COPY['sections'][0][1]]];

        return ['text' => json_encode($output, JSON_THROW_ON_ERROR)];
    }

    public function test_only_verified_full_admins_outside_impersonation_can_edit_or_generate(): void
    {
        $this->get(self::URL)->assertRedirect(route('login'));
        $this->actingAs(User::factory()->create())->post(self::URL)->assertForbidden();
        $this->get(self::URL.'/1')->assertForbidden();
        $admin = $this->admin();
        $admin->forceFill(['email_verified_at' => null])->save();
        $this->get(self::URL)->assertRedirect(route('verification.notice'));
        $admin->forceFill(['email_verified_at' => now()])->save();
        $this->get(self::URL)->assertOk()->assertHeader('Referrer-Policy', 'no-referrer')
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertInertia(fn (Assert $page) => $page->component('Agents/KnowledgeEditor')
                ->where('selected', null)->missing('entries.0.brief')->missing('entries.0.draft'));
        $this->withSession(['impersonate_user_id' => 12])->post(self::URL)->assertForbidden();
        $this->get(self::URL)->assertForbidden();
        Queue::assertNothingPushed();
    }

    public function test_public_facts_generate_only_a_private_draft_and_publish_requires_exact_saved_version(): void
    {
        $this->admin();
        $entry = $this->requestDraft();
        $url = self::URL.'/'.$entry->id;
        $this->get($entry->path())->assertNotFound();
        $this->writer(function ($model, $prompt, $config, $instruction, $thinking, $search, $retries, $image, $mime, $context) {
            $this->assertSame(config('ai.models.default'), $model);
            $fields = $config['responseJsonSchema']['properties'];
            $this->assertSame(44, $fields['title']['maxLength']);
            $this->assertSame(150, $fields['summary']['maxLength']);
            $this->assertEquals(['section' => 'faqs', 'topic' => 'AI agents', 'brief' => self::BRIEF,
                'published' => null, 'suggestions' => [], 'currentRoles' => []], json_decode($prompt, true));
            $this->assertTrue($context['private_input']);
            $this->assertArrayNotHasKey('customer_id', $context);
            $this->assertFalse($search);

            return $this->generated();
        });
        $job = new DraftLearnArticle($entry->id, $entry->version);
        $this->runDraft($job);
        $this->runDraft($job);
        $entry->refresh();
        $this->assertEquals(self::COPY, $entry->draft);
        $this->get($entry->path())->assertNotFound();
        $this->get($url)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('selected.status', 'draft')->has('selected.seo.score')->has('selected.seo.issues'));
        $version = $entry->version;
        $this->postJson($url, ['version' => $version, 'action' => 'publish', 'draft' => self::COPY])->assertUnprocessable();
        $copy = self::COPY;
        $copy['title'] = 'Who can choose the reports I share?';
        $this->post($url, ['version' => $version, 'action' => 'save', 'brief' => self::BRIEF, 'draft' => $copy])
            ->assertSessionHasNoErrors();
        $this->postJson($url, ['version' => $version, 'action' => 'publish'])->assertUnprocessable();
        $this->assertNull($entry->refresh()->published);
        $this->post($url, ['version' => $entry->version, 'action' => 'publish'])->assertSessionHasNoErrors();
        $this->get($entry->path())->assertOk()->assertSee($copy['title'])->assertDontSee(self::BRIEF);
        $this->assertNull($entry->refresh()->draft);
        $this->assertTrue($entry->auto_refresh);
        $this->assertNull($entry->brief);
        $this->assertTrue($entry->review_due_at->isAfter(now()->addDays(89)));
        $log = ActivityLog::where('subject_type', LearnArticle::class)->where('subject_id', $entry->id)->get()->toJson();
        $this->assertStringContainsString('publish', $log);
        $this->assertStringNotContainsString(self::BRIEF, $log);
        $this->assertStringNotContainsString($copy['title'], $log);
        $this->post($url, ['version' => $entry->version, 'action' => 'withdraw'])->assertSessionHasNoErrors();
        $this->get($entry->path())->assertNotFound();
        $this->assertEquals($copy, $entry->refresh()->draft);
        $this->assertFalse($entry->auto_refresh);
        Http::assertNothingSent();
    }

    public function test_cancellation_during_generation_prevents_late_writes_and_a_retry_cannot_replace_an_edit(): void
    {
        $this->admin();
        $entry = $this->requestDraft();
        $url = self::URL.'/'.$entry->id;
        $job = new DraftLearnArticle($entry->id, $entry->version);
        $this->writer(function () use ($url, $entry) {
            $this->post($url, ['version' => $entry->version, 'action' => 'cancel'])->assertSessionHasNoErrors();

            return $this->generated();
        });
        $this->runDraft($job);
        $job->failed();
        $this->assertNull($entry->refresh()->draft);
        $this->assertFalse($entry->generation_failed);
        $this->post($url, ['version' => $entry->version, 'action' => 'save', 'draft' => self::COPY, 'brief' => self::BRIEF])
            ->assertSessionHasNoErrors();
        $this->postJson($url, ['version' => $entry->refresh()->version, 'action' => 'generate', 'brief' => self::BRIEF])
            ->assertUnprocessable();
        $this->assertEquals(self::COPY, $entry->refresh()->draft);
    }

    public function test_invalid_ai_response_leaves_the_live_article_alone_and_requires_explicit_retry(): void
    {
        $this->admin();
        $entry = LearnArticle::live()->firstOrFail();
        $original = $entry->published;
        $url = self::URL.'/'.$entry->id;
        $this->post($url, ['version' => $entry->version, 'action' => 'generate'])->assertSessionHasNoErrors();
        $this->writer(function ($model, $prompt) use ($original) {
            $data = json_decode($prompt, true);
            $this->assertEquals($original, $data['published']);
            $this->assertNotEmpty($data['suggestions']);

            return ['text' => '{"title":"Bad","sections":[null]}'];
        });
        $this->runDraft(new DraftLearnArticle($entry->id, $entry->refresh()->version));
        $this->assertTrue($entry->refresh()->generation_failed);
        $this->assertNull($entry->draft);
        $this->assertEquals($original, $entry->published);
        $this->post($url, ['version' => $entry->version, 'action' => 'generate'])->assertSessionHasNoErrors();
        Queue::assertPushed(DraftLearnArticle::class, 2);
    }

    public function test_unchanged_and_truncated_revisions_never_reach_the_review_queue(): void
    {
        $this->admin();
        foreach ([self::COPY['summary'], str_repeat('a', 150)] as $summary) {
            $entry = LearnArticle::live()->firstOrFail();
            $entry->forceFill(['published' => self::COPY])->save();
            $this->post(self::URL.'/'.$entry->id, ['version' => $entry->version, 'action' => 'generate'])
                ->assertSessionHasNoErrors();
            $this->writer(function () use ($summary) {
                $copy = json_decode($this->generated()['text'], true);
                $copy['summary'] = $summary;

                return ['text' => json_encode($copy, JSON_THROW_ON_ERROR)];
            });
            $this->runDraft(new DraftLearnArticle($entry->id, $entry->refresh()->version));
            $this->assertTrue($entry->refresh()->generation_failed);
            $this->assertNull($entry->draft);
            $this->assertEquals(self::COPY, $entry->published);
        }
    }

    public function test_publishing_a_revision_preserves_the_editors_refresh_preference(): void
    {
        $this->admin();
        foreach ([false, true] as $enabled) {
            $entry = LearnArticle::live()->firstOrFail();
            $entry->forceFill(['draft' => self::COPY, 'auto_refresh' => $enabled])->save();
            $this->post(self::URL.'/'.$entry->id, ['version' => $entry->version, 'action' => 'publish'])
                ->assertSessionHasNoErrors();
            $this->assertSame($enabled, $entry->refresh()->auto_refresh);
            $this->assertEquals(self::COPY, $entry->published);
        }
        Queue::assertNothingPushed();
    }

    public function test_daily_maintenance_is_bounded_and_skips_opted_out_private_edited_and_failed_pages(): void
    {
        $this->admin();
        $editor = app(HubEditorial::class);
        $live = LearnArticle::live()->orderBy('id')->take(10)->get();
        foreach ($live as $entry) {
            $entry->forceFill(['review_due_at' => now()->subDay()])->save();
        }
        $job = new MaintainKnowledgeHub;
        $job->handle($editor);
        Queue::assertNothingPushed();
        foreach ($live as $entry) {
            $this->post(self::URL.'/'.$entry->id, ['version' => $entry->version, 'action' => 'toggle'])->assertSessionHasNoErrors();
        }
        $live[0]->forceFill(['draft' => self::COPY])->save();
        $live[1]->forceFill(['generation_failed' => true])->save();
        $live[2]->forceFill(['queued_at' => now()->subHours(2)])->save();
        $live[3]->forceFill(['published' => null, 'published_at' => null])->save();
        $live[4]->forceFill(['review_due_at' => now()->addDay()])->save();
        $job->handle($editor);
        Queue::assertPushed(DraftLearnArticle::class, 3);
        $this->assertTrue($live[2]->refresh()->generation_failed);
        foreach (array_slice($live->all(), 0, 5) as $entry) {
            $this->assertNull($entry->refresh()->queued_at);
        }
        $editor->refreshIfDue($live[5]->id);
        Queue::assertPushed(DraftLearnArticle::class, 3);
        $this->assertNotNull($live[5]->refresh()->queued_at);
    }

    public function test_changed_role_descriptions_flag_only_relevant_articles_and_never_publish_a_revision(): void
    {
        $this->admin();
        $editor = app(HubEditorial::class);
        $job = new MaintainKnowledgeHub;
        $entry = LearnArticle::where('slug', 'what-does-a-marketing-agent-do')->firstOrFail();
        $original = $entry->published;
        $job->handle($editor);
        $this->assertArrayHasKey('Conversion Manager', $entry->refresh()->reviewed_roles);
        $this->assertEquals([], $editor->references(null, 'Connecting Google Tag Manager'));
        $entry->forceFill(['reviewed_roles' => ['Conversion Manager' => 'Old description.']])->save();
        $job->handle($editor);
        $this->assertTrue($entry->refresh()->review_due_at->isPast());
        $this->assertEquals($original, $entry->published);
        $this->assertSame(1, LearnArticle::where('review_due_at', '<=', now())->count());
        $this->get(self::URL.'/'.$entry->id)->assertInertia(fn (Assert $page) => $page
            ->where('selected.roles_changed', true)->has('selected.references.Conversion Manager'));
        $this->post(self::URL.'/'.$entry->id, ['version' => $entry->version, 'action' => 'reviewed'])->assertSessionHasNoErrors();
        $job->handle($editor);
        $this->assertTrue($entry->refresh()->review_due_at->isFuture());
        Queue::assertNothingPushed();
    }

    public function test_auto_refresh_uses_current_product_facts_and_leaves_the_article_live_until_review(): void
    {
        $this->admin();
        $editor = app(HubEditorial::class);
        $queue = Queue::fake();
        $sweep = new MaintainKnowledgeHub;
        $entry = LearnArticle::where('slug', 'what-does-a-marketing-agent-do')->firstOrFail();
        $original = $entry->published;
        $entry->forceFill(['reviewed_roles' => ['Conversion Manager' => 'Old description.'], 'auto_refresh' => true])->save();
        $sweep->handle($editor);
        $this->writer(function ($model, $prompt) use ($original) {
            $input = json_decode($prompt, true, flags: JSON_THROW_ON_ERROR);
            $this->assertEquals($original, $input['published']);
            $this->assertStringContainsString('GA4', $input['currentRoles']['Conversion Manager']);
            $this->assertArrayNotHasKey('Reporting Analyst', $input['currentRoles']);
            $this->assertNotEmpty($input['suggestions']);
            $this->assertNull($input['brief']);

            return $this->generated();
        });
        $this->runDraft($queue->pushed(DraftLearnArticle::class)->sole());
        $this->assertEquals(self::COPY, $entry->refresh()->draft);
        $this->assertEquals($original, $entry->published);
        $this->get($entry->path())->assertOk()->assertSee($original['title'])->assertDontSee(self::COPY['title']);
        $this->post(self::URL.'/'.$entry->id, ['version' => $entry->version, 'action' => 'discard'])->assertSessionHasNoErrors();
        $sweep->handle($editor);
        Queue::assertPushed(DraftLearnArticle::class, 1);
        $this->assertNull($entry->refresh()->draft);
        $this->assertTrue($entry->review_due_at->isFuture());
        Http::assertNothingSent();
    }

    public function test_stored_and_manual_copy_share_plain_text_constraints_and_no_invalid_text_is_flashed(): void
    {
        $this->admin();
        $editor = app(HubEditorial::class);
        foreach (LearnArticle::live()->get() as $entry) {
            $this->assertEquals($entry->published, $editor->validateCopy($entry->section, $entry->published));
        }
        $entry = LearnArticle::where('section', 'how-to')->firstOrFail();
        $url = self::URL.'/'.$entry->id;
        $copy = self::COPY;
        $copy['title'] = '<script>invalid()</script>';
        $this->post($url, ['version' => $entry->version, 'action' => 'save', 'draft' => $copy])
            ->assertRedirect($url)->assertSessionHasErrors(['draft.title', 'draft.sections'])->assertSessionMissing('_old_input.draft');
        $this->assertNull($entry->refresh()->draft);
        $this->postJson(self::URL, ['section' => 'faqs', 'slug' => 'private-info', 'topic' => 'privacy',
            'brief' => 'Contact private@example.test for a password.'])->assertUnprocessable();
        Queue::assertNothingPushed();
    }
}
