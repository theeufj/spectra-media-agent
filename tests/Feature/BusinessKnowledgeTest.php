<?php

namespace Tests\Feature;

use App\Models\AgentHire;
use App\Models\AgentKnowledgeSource;
use App\Models\Customer;
use App\Models\User;
use App\Services\AgentWork\Knowledge\BusinessKnowledge;
use App\Services\AgentWork\WorkspaceInvitations;
use App\Services\GeminiService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Mail;
use Pgvector\Laravel\Vector;
use Tests\TestCase;

class BusinessKnowledgeTest extends TestCase
{
    use DatabaseTransactions;

    private User $owner;

    private Customer $business;

    private AgentHire $creative;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        config(['agent_work.enabled' => true]);
        $this->owner = User::factory()->create();
        $this->business = app(WorkspaceInvitations::class)
            ->create($this->owner->email, array_keys(config('agent_work.roles')));
        $this->business->users()->attach($this->owner, ['role' => 'owner']);
        $this->creative = $this->business->agentHires->firstWhere('role', 'ad_creative_producer');
    }

    private function source(array $attributes = []): AgentKnowledgeSource
    {
        return AgentKnowledgeSource::forceCreate($attributes + [
            'customer_id' => $this->business->id, 'user_id' => $this->owner->id,
            'title' => 'Workspace resource', 'category' => 'profile', 'kind' => 'note',
            'roles' => [$this->creative->role], 'hire_ids' => [$this->creative->id],
            'enabled' => true, 'status' => 'ready', 'version' => 1, 'details' => ['body' => 'Trusted note'],
        ]);
    }

    private function passage(AgentKnowledgeSource $source, string $content, int $position = 0, array $attributes = []): void
    {
        $source->chunks()->create($attributes + [
            'customer_id' => $source->customer_id, 'version' => $source->version,
            'position' => $position, 'content' => $content,
        ]);
    }

    public function test_all_seven_hires_can_receive_the_same_note_but_prioritise_their_own_work(): void
    {
        $hires = $this->business->agentHires;
        $this->assertCount(7, $hires);
        $grants = ['roles' => $hires->pluck('role')->all(), 'hire_ids' => $hires->modelKeys()];
        foreach (['brand', 'measurement', 'policy', 'targets', 'products'] as $category) {
            $this->source($grants + ['category' => $category, 'details' => ['body' => str_pad($category, 1000, '-')]]);
        }

        foreach ($hires as $hire) {
            $response = app(BusinessKnowledge::class)->resolve($hire, '');
            $notes = $response['results'];
            $this->assertSame('policy', $notes[0]['category']);
            $this->assertSame('direct', $notes[0]['method']);
            $this->assertNull($notes[0]['position']);
            $this->assertNotNull($response['warning']);
            $this->assertLessThanOrEqual(3600, mb_strlen(implode('', array_column($notes, 'excerpt'))));
            foreach ($notes as $note) {
                $this->assertSame(str_pad($note['category'], 1000, '-'), $note['excerpt']);
            }
            if ($hire->role === 'ad_creative_producer') {
                $this->assertSame('brand', $notes[1]['category']);
            } elseif ($hire->role === 'tag_manager') {
                $this->assertSame('measurement', $notes[1]['category']);
            }
        }
    }

    public function test_queue_reads_require_current_hire_role_owner_and_business_even_without_a_logged_in_user(): void
    {
        $knowledge = app(BusinessKnowledge::class);
        $this->source();
        $this->source(['roles' => ['tag_manager']]);
        $this->source(['hire_ids' => [$this->creative->id + 999]]);
        $this->source(['enabled' => false]);
        $other = app(WorkspaceInvitations::class)->create($this->owner->email, ['ad_creative_producer']);
        $other->users()->attach($this->owner, ['role' => 'owner']);
        $this->source(['customer_id' => $other->id]);
        $this->assertCount(1, $knowledge->eligibleSources($this->creative));
        $live = $this->creative->fresh();
        $live->forceFill(['status' => 'active'])->save();
        $this->assertEmpty($knowledge->eligibleSources($this->creative));
        $live->forceFill(['settings' => ['invited' => true]])->save();
        $this->assertCount(1, $knowledge->eligibleSources($this->creative));
        $live->forceFill(['operator_managed' => false])->save();
        $this->assertEmpty($knowledge->eligibleSources($this->creative));
        $live->forceFill(['operator_managed' => true, 'status' => 'cancelled'])->save();
        $this->assertEmpty($knowledge->eligibleSources($this->creative));
        $live->forceFill(['status' => 'active'])->save();
        $this->business->users()->detach($this->owner->id);
        $this->assertEmpty($knowledge->eligibleSources($this->creative));
    }

    public function test_text_search_prioritises_the_offer_and_cites_bounded_current_excerpts(): void
    {
        $this->mock(GeminiService::class)->shouldNotReceive('embedContent');
        $guide = $this->source(['kind' => 'document', 'version' => 2]);
        $this->passage($guide, 'Green bicycles (superseded)', 0, ['version' => 1]);
        $this->passage($this->source(['kind' => 'document']), 'Unrelated current version.');
        foreach (range(0, 5) as $index) {
            $this->passage($guide, "Green or red folding bicycles number $index.", $index);
        }
        $this->passage($guide, str_repeat('ü', 1600).' Green bicycles in stock.', 6);
        $this->passage($guide, str_repeat('ü', 1600).' Green bicycles in stock.', 7);
        $response = app(BusinessKnowledge::class)->resolve($this->creative, "Green bicycles\nFor commuting & racing: !('test') | %");
        $this->assertNull($response['warning']);
        $hits = $response['results'];
        $this->assertCount(3, $hits);
        $this->assertSame($guide->uuid, $hits[0]['uuid']);
        $this->assertSame(2, $hits[0]['version']);
        $this->assertSame('text', $hits[0]['method']);
        $this->assertSame(7, $hits[0]['position']);
        $this->assertLessThanOrEqual(1200, mb_strlen($hits[0]['excerpt']));
        $this->assertStringContainsString('Green bicycles in stock.', $hits[0]['excerpt']);
        $this->assertCount(3, array_unique(array_column($hits, 'excerpt')));
        $this->assertStringNotContainsString('superseded', implode(' ', array_column($hits, 'excerpt')));
    }

    public function test_no_embedding_or_passage_can_come_from_out_of_scope_sources_or_wrong_versions(): void
    {
        $this->mock(GeminiService::class)->shouldNotReceive('embedContent');
        $embedding = ['embedding_model' => config('ai.models.embedding'), 'embedding' => new Vector([1, 0])];
        $document = ['kind' => 'document', 'semantic' => true];
        foreach ([['enabled' => false], ['status' => 'processing'], ['status' => 'failed'], ['roles' => ['seo_auditor']],
            ['category' => 'measurement'], ['hire_ids' => []], ['user_id' => null]] as $attributes) {
            $this->passage($this->source($attributes + $document), 'Hidden', 0, $embedding);
        }
        $guide = $this->source($document);
        $this->passage($guide, 'Hidden', 0, ['version' => 0] + $embedding);
        $other = Customer::factory()->create();
        $this->passage($guide, 'Hidden', 1, ['customer_id' => $other->id] + $embedding);
        $this->passage($guide, 'Unrelated', 2, ['embedding_model' => 'retired'] + $embedding);
        $this->passage($this->source(['kind' => 'document']), 'Unrelated', 0, $embedding);
        $response = app(BusinessKnowledge::class)->resolve($this->creative, 'Hidden', categories: ['profile']);
        $this->assertSame([], $response['results']);
    }

    public function test_hybrid_search_uses_the_actual_model_dimensions_and_opt_in_and_keeps_text_matches(): void
    {
        $model = config('ai.models.embedding');
        $fallback = config('ai.models.embedding_fallback');
        $embedding = ['embedding_model' => $fallback, 'embedding' => new Vector([1, 0])];
        $guide = $this->source(['kind' => 'document', 'semantic' => true]);
        $this->passage($guide, 'Different model', 0, ['embedding_model' => $model] + $embedding);
        $this->passage($guide, 'Different dimension', 1, ['embedding' => new Vector([1, 0, 0])] + $embedding);
        $this->passage($guide, 'Weak match', 2, ['embedding' => new Vector([0, 1])] + $embedding);
        $this->passage($guide, 'Electric bicycle', 3, $embedding);
        $this->passage($this->source(['kind' => 'document']), 'No opt in', 0, $embedding);
        $this->passage($guide, 'Road bike', 4);
        $this->passage($guide, 'Zero vector', 5, ['embedding' => new Vector([0, 0])] + $embedding);
        $gemini = $this->createMock(GeminiService::class);
        $this->instance(GeminiService::class, $gemini);
        $gemini->expects($this->once())->method('embedContent')
            ->willReturnCallback(function ($requested, $query, $context, &$used) use ($model, $fallback) {
                $this->assertSame($model, $requested);
                $this->assertSame('Road bike', $query);
                $this->assertSame(0, $context['embedding_wait_ms']);
                $this->assertSame(3, $context['embedding_timeout_seconds']);
                $this->assertTrue($context['embedding_query']);
                $used = $fallback;

                return [1, 0];
            });
        $hits = app(BusinessKnowledge::class)->resolve($this->creative, 'Road bike')['results'];
        $this->assertSame(['Road bike', 'Electric bicycle'], array_column($hits, 'excerpt'));
        $this->assertSame(['text', 'semantic'], array_column($hits, 'method'));
        $this->assertDatabaseMissing('knowledge_retrievals', ['customer_id' => $this->business->id]);
    }

    public function test_provider_failure_falls_back_to_scoped_text_and_rechecks_revocation_during_io(): void
    {
        $guide = $this->source(['kind' => 'document', 'semantic' => true]);
        $this->passage($guide, 'Folding bike', 0, ['embedding_model' => config('ai.models.embedding'), 'embedding' => new Vector([1, 0])]);
        $gemini = $this->createMock(GeminiService::class);
        $this->instance(GeminiService::class, $gemini);
        $attempts = 0;
        $gemini->expects($this->exactly(2))->method('embedContent')->willReturnCallback(function () use ($guide, &$attempts) {
            if (++$attempts === 1) {
                throw new \RuntimeException('Unavailable');
            }
            $guide->forceFill(['enabled' => false])->save();

            return null;
        });

        $knowledge = app(BusinessKnowledge::class);
        $this->assertSame('text', $knowledge->resolve($this->creative, 'Folding bike')['results'][0]['method']);
        $this->assertEmpty($knowledge->resolve($this->creative, 'Folding bike')['results']);
    }

    public function test_rate_needs_a_unique_exact_offer_and_current_business_dates_and_all_terms(): void
    {
        $this->business->forceFill(['timezone' => 'Australia/Sydney'])->save();
        $this->travelTo(CarbonImmutable::parse('2026-12-23 14:00:00 UTC'));
        $rate = ['offer' => 'Bicycle service', 'currency' => 'AUD', 'amount' => '15.90', 'terms' => 'Parts excluded.',
            'valid_from' => '2026-12-24', 'valid_until' => '2026-12-24'];
        $attributes = ['kind' => 'rate', 'category' => 'pricing', 'details' => ['rate' => $rate]];
        $knowledge = app(BusinessKnowledge::class);
        $this->assertNull($knowledge->currentRate($knowledge->eligibleSources($this->creative), 'Bicycle service'));
        $source = $this->source($attributes);
        $query = "\n\t \nBICYCLE   service\nDiscount?";
        $this->assertSame($source->id, $knowledge->currentRate($knowledge->eligibleSources($this->creative), $query)?->id);
        $response = $knowledge->resolve($this->creative, $query);
        $this->assertNull($response['warning']);
        $this->assertSame('exact', $response['results'][0]['method']);
        $this->assertStringContainsString('AUD 15.90. Parts excluded.', $response['results'][0]['excerpt']);
        $this->assertSame(['results' => [], 'warning' => null], $knowledge->resolve($this->creative, $query, false));
        $this->assertEmpty($knowledge->resolve($this->creative, "Bicycle\nBicycle service")['results']);
        $this->assertEmpty($knowledge->resolve($this->creative, 'Bicycle service plus extras')['results']);
        $this->source($attributes);
        $ambiguous = $knowledge->resolve($this->creative, $query);
        $this->assertEmpty($ambiguous['results']);
        $this->assertNotNull($ambiguous['warning']);
    }

    public function test_stale_and_future_rates_are_withheld(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-23 14:00:00 UTC'));
        $knowledge = app(BusinessKnowledge::class);
        foreach (['2026-12-22', '2026-12-24'] as $date) {
            $this->source(['kind' => 'rate', 'category' => 'pricing', 'details' => ['rate' => [
                'offer' => 'Rentals', 'currency' => 'AUD', 'amount' => '22.00', 'terms' => null,
                'valid_from' => $date, 'valid_until' => $date,
            ]]]);
        }
        $response = $knowledge->resolve($this->creative, 'Rentals');
        $this->assertNotNull($response['warning']);
        $this->assertEmpty($response['results']);
    }
}
