<?php

namespace Tests\Feature;

use App\Jobs\ExtractBrandGuidelines;
use App\Jobs\IndexAgentDocument;
use App\Models\AgentKnowledgeSource;
use App\Models\Customer;
use App\Models\User;
use App\Services\AgentWork\WorkspaceInvitations;
use App\Services\GeminiService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

class AgentDocumentTest extends TestCase
{
    use DatabaseTransactions;

    private User $owner;

    private Customer $business;

    protected function setUp(): void
    {
        parent::setUp();
        config(['agent_work.enabled' => true, 'filesystems.private_disk' => 'documents']);
        Storage::fake('documents');
        Mail::fake();
        $this->owner = User::factory()->create();
        $this->business = app(WorkspaceInvitations::class)->create($this->owner->email, ['ad_creative_producer']);
        $this->business->users()->attach($this->owner, ['role' => 'owner']);
    }

    private function document(string $text, string $filename = 'products.txt', bool $semantic = false): AgentKnowledgeSource
    {
        $source = AgentKnowledgeSource::forceCreate([
            'customer_id' => $this->business->id, 'user_id' => $this->owner->id,
            'title' => 'Products', 'category' => 'products', 'kind' => 'document',
            'roles' => ['ad_creative_producer'], 'hire_ids' => [$this->business->agentHires()->sole()->id],
            'enabled' => true, 'semantic' => $semantic, 'status' => 'processing', 'version' => 1,
            'filename' => $filename, 'file_ref' => (string) Str::uuid(), 'details' => [],
        ]);
        Storage::disk('documents')->put($source->path(), $text);

        return $source;
    }

    private function index(AgentKnowledgeSource $source): IndexAgentDocument
    {
        $job = (new IndexAgentDocument($this->business->id, $source->id, $source->version))->withFakeQueueInteractions();
        app()->call([$job, 'handle']);

        return $job;
    }

    public function test_private_documents_work_without_advertising_or_provider_calls(): void
    {
        $this->mock(GeminiService::class)->shouldNotReceive('embedContent');
        $source = $this->document("\xEF\xBB\xBF# Bike range\r\n\r\n".str_repeat('Ocean blue. ', 200), 'catalogue.MD');
        $this->index($source);
        $this->index($source);
        $this->assertSame('ready', $source->refresh()->status);
        $chunks = $source->chunks()->orderBy('position')->get();
        $this->assertSame([0, 1], $chunks->pluck('position')->all());
        $this->assertStringStartsWith('# Bike range', $chunks->first()->content);
        $this->assertSame([$this->business->id], $chunks->pluck('customer_id')->unique()->all());
        $this->assertSame([1], $chunks->pluck('version')->unique()->all());
        $this->assertSame([null], $chunks->pluck('embedding')->unique()->all());
        Queue::assertNotPushed(ExtractBrandGuidelines::class);
        Http::assertNothingSent();
    }

    public function test_csv_passages_keep_their_header_and_quoted_records(): void
    {
        $header = 'Service,Price AUD';
        $service = "\"Tune-up,\nincluding parts\",89";
        $source = $this->document($header."\r\n".str_repeat($service."\r\n", 100), 'rates.csv');
        $this->index($source);
        $passages = $source->chunks()->pluck('content');
        $this->assertCount(3, $passages);
        foreach ($passages as $passage) {
            $this->assertLessThanOrEqual(1200, mb_strlen($passage));
            $this->assertStringStartsWith($header."\n".$service, $passage);
            $this->assertStringEndsWith($service, $passage);
        }
        $this->assertSame(100, substr_count($passages->implode("\n"), $service));
    }

    public function test_selectable_pdf_text_is_indexed(): void
    {
        $content = 'BT /F1 12 Tf 50 50 Td (Cobalt bicycle) Tj ET';
        $pdf = "%PDF-1.4\n";
        $xref = "xref\n0 6\n0000000000 65535 f \n";
        foreach ([
            1 => '/Type /Catalog /Pages 2 0 R',
            2 => '/Type /Pages /Count 1 /Kids [3 0 R]',
            3 => '/Type /Page /Parent 2 0 R /MediaBox [0 0 200 200] /Resources << /Font << /F1 4 0 R >> >> /Contents 5 0 R',
            4 => '/Type /Font /Subtype /Type1 /BaseFont /Helvetica',
            5 => '/Length '.strlen($content),
        ] as $number => $object) {
            $xref .= sprintf("%010d 00000 n \n", strlen($pdf));
            $pdf .= "$number 0 obj\n<< $object >>\n".($number === 5 ? "stream\n$content\nendstream\n" : '')."endobj\n";
        }
        $pdf .= $xref."trailer\n<< /Size 6 /Root 1 0 R >>\nstartxref\n".strlen($pdf)."\n%%EOF";
        $source = $this->document($pdf, 'brand.pdf');
        $this->index($source);
        $this->assertSame('Cobalt bicycle', $source->chunks()->sole()->content);
    }

    public function test_unreadable_and_oversized_files_fail_with_safe_errors_without_partial_content(): void
    {
        foreach ([
            ['unreadable.pdf', '%PDF-1.4 confidential material', 'PDF'],
            ['bad.txt', "confidential\0material", 'UTF-8'],
            ['big.txt', str_repeat('x', 500_001), '500,000'],
            ['huge.txt', str_repeat('a', 5 * 1024 * 1024 + 1), '5 MB'],
            ['wide.csv', "service,amount\n".str_repeat('x', 1200).',1', '1,200'],
            ['long.csv', "service,amount\n".str_repeat(str_repeat('x', 600).",1\n", 501), '500 passages'],
            ['empty.md', '   ', 'No readable text'],
        ] as [$filename, $data, $error]) {
            $source = $this->document($data, $filename);
            $this->index($source);
            $this->assertSame('failed', $source->refresh()->status);
            $this->assertStringContainsString($error, $source->error);
            $this->assertStringNotContainsString('confidential', $source->error);
            $this->assertFalse($source->chunks()->exists());
        }
    }

    public function test_wrong_customer_disabled_replaced_and_deleted_uploads_are_ignored(): void
    {
        $this->mock(GeminiService::class)->shouldNotReceive('embedContent');
        $source = $this->document('Private copy', semantic: true);
        $job = new IndexAgentDocument($this->business->id, $source->id, $source->version);
        app()->call([new IndexAgentDocument($this->business->id + 1, $source->id, $source->version), 'handle']);
        $source->forceFill(['enabled' => false])->save();
        app()->call([$job, 'handle']);
        $source->forceFill(['enabled' => true, 'version' => 2])->save();
        app()->call([$job, 'handle']);
        $job->failed(new RuntimeException('confidential'));
        $this->assertSame('processing', $source->refresh()->status);
        $this->assertFalse($source->chunks()->exists());
        $source->delete();
        app()->call([$job, 'handle']);
        $this->assertDatabaseMissing('agent_knowledge_sources', ['id' => $source->id]);
    }

    public function test_revoked_ownership_and_paused_agents_end_processing_without_reading(): void
    {
        $this->mock(GeminiService::class)->shouldNotReceive('embedContent');
        $paused = $this->document('Private rates', semantic: true);
        $this->business->agentHires()->update(['status' => 'paused']);
        $this->index($paused);
        $this->assertSame('failed', $paused->refresh()->status);
        $this->assertStringContainsString('Access changed', $paused->error);
        $this->assertFalse($paused->chunks()->exists());

        $this->business->agentHires()->update(['status' => 'pending']);
        $revoked = $this->document('Private specs', semantic: true);
        $this->business->users()->detach($this->owner);
        $this->index($revoked);
        $this->assertSame('failed', $revoked->refresh()->status);
        $this->assertFalse($revoked->chunks()->exists());
    }

    public function test_rate_limit_resumes_only_missing_embeddings_and_preserves_fallback_provenance(): void
    {
        $source = $this->document(str_repeat('a', 1500)."\n\n".str_repeat('b', 1500), semantic: true);
        $seen = [];
        $this->mock(GeminiService::class, function ($mock) use (&$seen) {
            $mock->shouldReceive('embedContent')->times(3)
                ->andReturnUsing(function ($model, $text, $context, &$usedModel) use (&$seen) {
                    $seen[] = $text[0];
                    $usedModel = count($seen) === 1 ? config('ai.models.embedding_fallback') : $model;

                    return count($seen) === 2 ? null : [1.0, 0.0];
                });
        });
        $this->index($source)->assertReleased(60);
        $this->assertSame('ready', $source->refresh()->status);
        $this->assertSame(2, $source->chunks()->count());
        $this->assertSame(1, $source->chunks()->whereNull('embedding')->count());

        $this->index($source)->assertNotReleased();
        $this->index($source)->assertNotReleased();
        $this->assertSame(['a', 'b', 'b'], $seen);
        $this->assertSame([config('ai.models.embedding_fallback'), config('ai.models.embedding')],
            $source->chunks()->orderBy('position')->pluck('embedding_model')->all());
    }

    public function test_opt_out_during_a_provider_call_discards_the_result_and_stops_further_calls(): void
    {
        $source = $this->document(str_repeat('x', 5000), semantic: true);
        $this->mock(GeminiService::class, function ($mock) use ($source) {
            $mock->shouldReceive('embedContent')->once()
                ->andReturnUsing(function ($model, $text, $context, &$usedModel) use ($source) {
                    AgentKnowledgeSource::whereKey($source->id)->update(['semantic' => false]);
                    $usedModel = $model;

                    return [1.0, 0.0];
                });
        });
        $this->index($source)->assertNotReleased();
        $this->assertSame('ready', $source->refresh()->status);
        $this->assertFalse($source->chunks()->whereNotNull('embedding')->exists());
    }

    public function test_vector_batch_yields_to_other_queue_work_after_four_calls(): void
    {
        $source = $this->document(str_repeat('x', 10_000), semantic: true);
        $this->mock(GeminiService::class, function ($mock) {
            $mock->shouldReceive('embedContent')->times(5)
                ->andReturnUsing(function ($model, $text, $context, &$usedModel) {
                    $usedModel = $model;

                    return [1.0, 0.0];
                });
        });

        $this->index($source)->assertReleased(60);
        $this->assertSame(4, $source->chunks()->whereNotNull('embedding')->count());
        $this->index($source)->assertNotReleased();
        $this->assertSame(5, $source->chunks()->whereNotNull('embedding')->count());
    }

    public function test_provider_error_echoing_the_document_is_redacted_and_text_remains_searchable(): void
    {
        $source = $this->document('Confidential campaign text', semantic: true);
        Cache::put('gcp_vertex_access_token', 'test-token', 3000);
        Http::fake(['*' => Http::response(['error' => 'Confidential campaign text'], 500)]);
        $messages = [];
        Log::listen(function (MessageLogged $message) use (&$messages) {
            $messages[] = [$message->message, $message->context];
        });
        $job = $this->index($source);
        $job->assertReleased(60);
        $job->failed(new RuntimeException('Confidential campaign text'));
        $this->assertNotEmpty($messages);
        $this->assertStringNotContainsString('Confidential campaign text', json_encode($messages, JSON_THROW_ON_ERROR));
        $this->assertSame('ready', $source->refresh()->status);
        $this->assertNull($source->error);
        $this->assertSame('Confidential campaign text', $source->chunks()->sole()->content);
    }
}
