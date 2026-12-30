<?php

namespace Tests\Feature;

use App\Jobs\DraftLearnArticle;
use App\Jobs\Scheduled\MaintainKnowledgeHub;
use App\Models\LearnArticle;
use App\Models\Role;
use App\Models\User;
use App\Services\GeminiService;
use App\Services\Learn\HubEditorial;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class ServiceFaqEditorialTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Http::fake();
        config(['agent_work.enabled' => true, 'agent_work.legacy' => false]);
    }

    private function copy(int $count = 8): array
    {
        return [
            'title' => 'Comparing conversion reports',
            'summary' => 'Check the measurement period and the permissions you need before comparing your reports.',
            'sections' => array_map(fn ($i) => [
                "Which dates should I check in report {$i}?",
                "Ask the Conversion Manager to check the date range of report {$i}.",
            ], range(1, $count)),
        ];
    }

    private function duePage(): LearnArticle
    {
        $entry = LearnArticle::create(['section' => 'service-faqs', 'topic' => 'analytics',
            'slug' => 'comparing-conversion-reports', 'draft' => $this->copy()]);
        $entry->refresh();
        app(HubEditorial::class)->update($entry, ['action' => 'publish', 'version' => $entry->version]);
        $this->assertTrue($entry->auto_refresh);
        $entry->forceFill(['review_due_at' => now()->subDay()])->save();

        return $entry;
    }

    private function runRefresh(LearnArticle $entry, array $revision): void
    {
        $queue = Queue::fake();
        $sweep = new MaintainKnowledgeHub;
        $sweep->handle(app(HubEditorial::class));
        $writer = $this->createMock(GeminiService::class);
        $writer->method('isVertexConfigured')->willReturn(true);
        $writer->expects($this->once())->method('generateContent')->willReturnCallback(
            function ($model, $prompt, $config, $instruction) use ($entry, $revision) {
                $input = json_decode($prompt, true, flags: JSON_THROW_ON_ERROR);
                $this->assertEquals($entry->published, $input['published']);
                $this->assertArrayHasKey('Conversion Manager', $input['currentRoles']);
                $this->assertArrayHasKey('suggestions', $input);
                $fields = $config['responseJsonSchema']['properties']['sections'];
                $this->assertSame(8, $fields['minItems']);
                $this->assertSame(8, $fields['maxItems']);
                $this->assertStringContainsString('regional availability', $instruction);
                $revision['sections'] = array_map(fn ($row) => ['heading' => $row[0], 'body' => $row[1]], $revision['sections']);

                return ['text' => json_encode($revision, JSON_THROW_ON_ERROR)];
            }
        );
        $this->app->instance(GeminiService::class, $writer);
        $job = $queue->pushed(DraftLearnArticle::class)->sole();
        $this->assertSame($entry->id, $job->articleId);
        app()->call([$job, 'handle']);
        $sweep->handle(app(HubEditorial::class));
        Queue::assertPushed(DraftLearnArticle::class, 1);
        Http::assertNothingSent();
    }

    public function test_due_service_answers_refresh_privately_until_approved(): void
    {
        $entry = $this->duePage();
        $revision = $this->copy();
        $revision['sections'][7][1] = 'Compare both date ranges in the same time zone before matching totals.';
        $this->runRefresh($entry, $revision);
        $this->assertEquals($revision, $entry->refresh()->draft);
        $this->assertEquals($this->copy(), $entry->published);
        $this->get($entry->path())->assertOk()->assertSee($this->copy()['sections'][7][1])->assertDontSee($revision['sections'][7][1]);

        app(HubEditorial::class)->update($entry, ['action' => 'publish', 'version' => $entry->version]);
        $this->assertEquals($revision, $entry->refresh()->published);
        $this->assertNull($entry->draft);
        $this->assertTrue($entry->review_due_at->isAfter(now()->addDays(89)));
        $this->assertTrue($entry->auto_refresh);
    }

    public function test_the_seven_release_pages_follow_the_shared_daily_review_limit_without_changing_live_copy(): void
    {
        $editor = app(HubEditorial::class);
        $sweep = new MaintainKnowledgeHub;
        $entries = LearnArticle::where('section', 'service-faqs')->orderBy('id')->get();
        $this->assertCount(7, $entries);
        foreach ($entries as $entry) {
            $editor->update($entry, ['action' => 'publish', 'version' => $entry->version]);
        }
        $originals = $entries->pluck('published', 'id')->all();
        $sweep->handle($editor);
        Queue::assertNothingPushed();
        foreach ($entries as $category) {
            $this->assertEquals($editor->references($category->published), $category->refresh()->reviewed_roles);
        }

        $writer = $this->createMock(GeminiService::class);
        $writer->method('isVertexConfigured')->willReturn(true);
        $writer->expects($this->exactly(7))->method('generateContent')->willReturnCallback(function ($model, $prompt, $config) {
            $revision = json_decode($prompt, true, flags: JSON_THROW_ON_ERROR)['published'];
            $limits = $config['responseJsonSchema']['properties']['sections'];
            $this->assertSame(count($revision['sections']), $limits['minItems']);
            $this->assertSame(count($revision['sections']), $limits['maxItems']);
            $revision['sections'][0][1] .= ' Ask your team to confirm the details.';
            $revision['sections'] = array_map(fn ($row) => ['heading' => $row[0], 'body' => $row[1]], $revision['sections']);

            return ['text' => json_encode($revision, JSON_THROW_ON_ERROR)];
        });
        $this->app->instance(GeminiService::class, $writer);
        $this->travel(91)->days();
        $drafted = [];
        foreach ([3, 3, 1, 0] as $expected) {
            $queue = Queue::fake();
            $sweep->handle($editor);
            Queue::assertPushed(DraftLearnArticle::class, $expected);
            foreach ($queue->pushed(DraftLearnArticle::class) as $job) {
                app()->call([$job, 'handle']);
                $drafted[] = $job->articleId;
                $saved = LearnArticle::findOrFail($job->articleId);
                $this->assertSame(array_column($saved->published['sections'], 0), array_column($saved->draft['sections'], 0));
            }
            $this->travel(1)->day();
        }
        $this->assertEqualsCanonicalizing($entries->modelKeys(), $drafted);
        $this->assertEquals($originals, LearnArticle::live()->whereKey($entries->modelKeys())->pluck('published', 'id')->all());
        Http::assertNothingSent();
    }

    public function test_release_drafts_are_private_until_reviewed_and_only_published_categories_are_discoverable(): void
    {
        $categories = LearnArticle::where('section', 'service-faqs')->orderBy('id')->get();
        $this->assertCount(7, $categories);
        $first = $categories->first();
        $next = $categories->get(1);
        $this->assertFalse($first->auto_refresh);
        $this->get('/learn/service-faqs')->assertNotFound();
        $this->get($first->path())->assertNotFound();
        foreach (['/learn', '/learn/faqs'] as $path) {
            $page = $this->get($path)->assertOk()->assertDontSee($first->draft['title']);
            $this->assertNotContains('service-faqs', array_column($page->inertiaProps('sections'), 'key'));
            $this->assertSame([], $page->inertiaProps('serviceFaqs'));
        }
        $this->get('/sitemap.xml')->assertOk()->assertDontSee('service-faqs');
        $admin = User::factory()->create();
        $admin->roles()->attach(Role::unguarded(fn () => Role::firstOrCreate(['name' => 'admin'])));
        $editorUrl = '/admin/agents/learn/'.$first->id;
        $this->actingAs($admin)->get($editorUrl)->assertOk()->assertSee($first->draft['title']);
        $this->post($editorUrl, ['action' => 'publish', 'version' => $first->version])->assertSessionHasNoErrors();
        $this->assertTrue($first->refresh()->auto_refresh);
        $this->get('/learn/service-faqs')->assertOk()->assertSee($first->published['title'])->assertDontSee($next->draft['title']);
        $this->get('/sitemap.xml')->assertOk()->assertSee($first->path())->assertDontSee($next->path());
        $this->get($next->path())->assertNotFound();
        $this->post($editorUrl, ['action' => 'withdraw', 'version' => $first->version])->assertSessionHasNoErrors();
        $this->get('/learn/service-faqs')->assertNotFound();
        $this->get('/sitemap.xml')->assertDontSee('service-faqs');
        Queue::assertNothingPushed();
    }

    #[TestWith(['missing'])]
    #[TestWith(['order'])]
    #[TestWith(['changed'])]
    #[TestWith(['invalid answer'])]
    public function test_invalid_refresh_preserves_the_last_approved_category_and_waits_for_an_editor(string $problem): void
    {
        $entry = $this->duePage();
        $revision = $this->copy();
        match ($problem) {
            'missing' => array_pop($revision['sections']),
            'order' => $revision['sections'] = array_reverse($revision['sections']),
            'changed' => $revision['sections'][1][0] = 'Which campaigns should I automate?',
            'invalid answer' => $revision['sections'][6][1] = '<p>Unsafe markup inside an answer</p>',
            default => $this->fail('Unknown revision scenario.'),
        };
        $this->runRefresh($entry, $revision);
        $this->assertEquals($this->copy(), $entry->refresh()->published);
        $this->assertTrue($entry->generation_failed);
        $this->assertNull($entry->queued_at);
        $this->assertNull($entry->draft);
    }

    #[TestWith([5, 'How does this work?'])]
    #[TestWith([9, 'How does this work?'])]
    #[TestWith([6, 'Heading without a question mark'])]
    #[TestWith([7, 'WHICH DATES SHOULD I CHECK IN REPORT 2?'])]
    public function test_manual_edits_require_six_to_eight_distinct_questions(int $count, string $first): void
    {
        $copy = $this->copy($count);
        $copy['sections'][0][0] = $first;
        $this->expectException(ValidationException::class);
        app(HubEditorial::class)->validateCopy('service-faqs', $copy);
    }
}
