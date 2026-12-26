<?php

namespace Tests\Feature;

use App\Models\AgentConnection;
use App\Models\AgentHire;
use App\Models\AgentWorkItem;
use App\Models\Customer;
use App\Services\AgentWork\AgentCatalogue;
use App\Services\AgentWork\Mcp\AgentReader;
use App\Services\AgentWork\Mcp\Connections;
use App\Services\AgentWork\WorkspaceInvitations;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class AgentMcpReaderTest extends TestCase
{
    use DatabaseTransactions;

    private Customer $business;

    private AgentReader $reader;

    protected function setUp(): void
    {
        parent::setUp();
        config(['agent_work.enabled' => true]);
        Mail::fake();
        $this->business = app(WorkspaceInvitations::class)->create('owner@example.com', array_keys(config('agent_work.roles')));
        $this->reader = app(AgentReader::class);
    }

    public function test_all_seven_hires_have_read_only_capabilities_and_their_own_completed_report(): void
    {
        $hires = app(Connections::class)->hires($this->business);
        $agents = $this->reader->agents($hires)['agents'];
        $this->assertCount(7, $agents);
        $this->assertSame(array_keys(config('agent_work.roles')), array_column($agents, 'role'));

        foreach ($hires->values() as $index => $hire) {
            $types = app(AgentCatalogue::class)->role($hire->role)->actions();
            $info = $this->reader->capabilities($hire);
            $this->assertSame($agents[$index], $info['agent']);
            $this->assertSame($types, $info['report_types']);
            $this->assertTrue($info['read_only']);
            $this->assertNotEmpty($info['description']);
            $this->assertNull($this->reader->report($hire)['report']);
            $item = $this->work($hire, $types[0]);
            $item->record('completed', null, ['title' => $info['agent']['name'], 'summary' => 'Result '.$index]);
            $this->assertSame($item->uuid, $this->reader->history($hire)['items'][0]['work_uuid']);
            $this->assertSame('Result '.$index, $this->reader->report($hire)['report']['summary']);
        }
        Http::assertNothingSent();
        Queue::assertNothingPushed();
    }

    public function test_assignments_are_filtered_by_customer_and_granted_hire_even_without_a_browser_session(): void
    {
        $hire = $this->hire('seo_auditor');
        $hire->forceFill(['status' => 'paused'])->save();
        $old = $this->hire('reporting_analyst');
        $old->forceFill(['status' => 'cancelled'])->save();
        $foreign = $this->otherBusinessHire();
        $connections = app(Connections::class);
        $grant = new AgentConnection;
        $grant->assignments = [];
        $this->assertSame(['agents' => []], $this->reader->agents($connections->hires($this->business, $grant)));
        $grant->assignments = [
            $hire->uuid => $hire->role, $foreign->uuid => $foreign->role, $old->uuid => $old->role,
            $this->hire('conversion_manager')->uuid => 'reporting_analyst',
        ];
        $this->assertSame(['agents' => [[
            'agent_uuid' => $hire->uuid, 'role' => 'seo_auditor', 'name' => 'SEO Auditor', 'status' => 'paused',
        ]]], $this->reader->agents($connections->hires($this->business, $grant)));
    }

    public function test_report_excludes_diagnostics_private_knowledge_and_nested_extra_fields(): void
    {
        $hire = $this->hire('tag_manager');
        $hire->forceFill(['settings' => ['token' => 'private-settings']])->save();
        $item = $this->work($hire, 'inspect');
        $item->forceFill([
            'scan_state' => ['pages' => ['private-page']],
            'change_plan' => ['after' => 'private-change'],
            'source_versions' => ['private-import'], 'finished_at' => now(),
        ])->save();
        $item->record('requested', null, ['debug' => 'private-request']);
        $item->record('completed', null, [
            'title' => 'Tag inspection', 'summary' => 'Check https://test.example/?key=private-key',
            'metrics' => [
                ['label' => 'Tags', 'value' => '3', 'debug' => 'private-metric'],
                ['label' => 'Bad metric', 'value' => ['token' => 'private-nested']],
            ],
            'findings' => [
                ['title' => 'Tag missing', 'severity' => 'warning', 'detail' => 'Expected GTM-KB73TEST at /audit?code=private-link',
                    'recommendation' => 'Test consent', 'raw' => 'private-data'],
                ['title' => 'Could not read private-name', 'detail' => 'private-error'],
                ['title' => 'Test', 'recommendation' => ['url' => 'private-url']],
            ],
            'knowledge_guidance' => 'private-guidance', 'knowledge_warning' => 'private-warning',
            'knowledge_sources' => ['private-citation'], 'pages' => ['private-pages'], 'totals' => ['private-totals'],
            'sources' => ['private-sources'], 'knowledge' => ['private-notes'], 'future_field' => 'private-future',
        ], 35);
        $item->record('published', null, ['channel' => 'private-channel']);
        $this->work($hire, 'inspect', 'failed')->forceFill(['failure' => ['message' => 'private-failure']])->save();
        $this->work($hire, 'publish_tag')->record('completed', null, ['title' => 'private-change-plan']);

        $latest = $this->reader->report($hire);
        $this->assertSame($item->uuid, $latest['work']['work_uuid']);
        $this->assertNotNull($latest['work']['finished_at']);
        $this->assertSame('Tag inspection', $latest['report']['title']);
        $this->assertSame([['label' => 'Tags', 'value' => '3']], $latest['report']['metrics']);
        $this->assertSame('Test consent', $latest['report']['findings'][0]['recommendation']);
        $this->assertSame('warning', $latest['report']['findings'][1]['severity']);
        $output = json_encode([$latest, $this->reader->capabilities($hire), $this->reader->history($hire)], JSON_THROW_ON_ERROR);
        foreach (['private-', 'knowledge_', 'staff_minutes', 'request_key', 'customer_id', 'target', 'GTM-KB73TEST'] as $excluded) {
            $this->assertStringNotContainsString($excluded, $output);
        }
    }

    public function test_work_history_uses_stable_exclusive_cursors_and_flags_superseded_or_stale_versions(): void
    {
        $hire = $this->hire('reporting_analyst');
        $period = ['period_start' => '2026-12-01', 'period_end' => '2026-12-07'];
        $v1 = $this->work($hire, 'report');
        $v1->forceFill($period + ['revision' => 1])->save();
        $v1->record('completed', null, ['title' => 'Original']);
        $v2 = $this->work($hire, 'report');
        $v2->forceFill($period + ['revision' => 2, 'is_current' => true, 'needs_refresh' => true])->save();
        $v2->record('completed', null, ['title' => 'Updated']);
        $this->assertSame([true, true], array_column($this->reader->history($hire)['items'], 'outdated'));
        $this->assertArrayNotHasKey('failed_work_uuid', $this->reader->report($hire)['work']);
        $pending = $this->work($hire, 'report', 'awaiting_approval');
        $pending->forceFill(['request_key' => 'replace:'.$v2->id])->save();
        $this->work($hire, 'report', 'failed');

        $first = $this->reader->history($hire, null, 2);
        $this->assertSame($pending->uuid, $first['next_before']);
        $this->assertSame(['failed', 'awaiting_approval'], array_column($first['items'], 'status'));
        $this->assertTrue($first['items'][1]['replaced']);
        $this->work($hire, 'report', 'running');
        $last = $this->reader->history($hire, $first['next_before'], 2);
        $this->assertNull($last['next_before']);
        $this->assertSame([$v2->uuid, $v1->uuid], array_column($last['items'], 'work_uuid'));
        $this->assertSame([true, true], array_column($last['items'], 'outdated'));
        $this->assertSame('Updated', $this->reader->report($hire)['report']['title']);
        $original = $this->reader->report($hire, $v1->uuid);
        $this->assertTrue($original['work']['outdated']);
        $this->assertSame($v1->periodLabel(), $original['work']['period']);
        $this->assertSame('Original', $original['report']['title']);
    }

    public function test_only_failed_reporting_runs_for_the_same_assignment_mark_earlier_reports_outdated(): void
    {
        $hire = $this->hire('seo_auditor');
        $report = $this->work($hire, 'audit');
        $report->record('completed', null, ['title' => 'Audit']);
        $this->work($this->otherBusinessHire(), 'audit', 'failed');
        $this->work($this->hire('tag_manager'), 'inspect', 'failed');
        $this->work($hire, 'audit', 'cancelled');
        $this->assertFalse($this->reader->report($hire)['work']['outdated']);

        $this->work($hire, 'audit', 'failed');
        $latest = $this->work($hire, 'recheck', 'failed');
        $this->work($hire, 'recheck', 'running');
        $work = $this->reader->report($hire)['work'];
        $this->assertTrue($work['outdated']);
        $this->assertSame($latest->uuid, $work['failed_work_uuid']);
        $history = array_column($this->reader->history($hire)['items'], null, 'work_uuid');
        $this->assertSame($work, $history[$report->uuid]);

        $tags = $this->hire('tag_manager');
        $this->assertNull($this->reader->report($tags)['work']);
    }

    public function test_failed_tag_publication_does_not_mark_an_inspection_outdated(): void
    {
        $tags = $this->hire('tag_manager');
        $this->work($tags, 'inspect')->record('completed', null, ['title' => 'Inspection']);
        $this->work($tags, 'publish_tag', 'failed');
        $this->assertFalse($this->reader->report($tags)['work']['outdated']);
    }

    #[TestWith(['report', 'foreign'])]
    #[TestWith(['history', 'foreign'])]
    #[TestWith(['report', 'other hire'])]
    #[TestWith(['history', 'other hire'])]
    #[TestWith(['report', 'failed'])]
    #[TestWith(['report', 'numeric'])]
    #[TestWith(['history', 'numeric'])]
    public function test_report_or_cursor_must_match_the_authorised_hire(string $operation, string $case): void
    {
        $hire = $this->hire('seo_auditor');
        $source = match ($case) {
            'foreign' => $this->otherBusinessHire(),
            'other hire' => $this->hire('tag_manager'),
            default => $hire,
        };
        $item = $this->work($source, 'audit', $case === 'failed' ? 'failed' : 'completed');
        $item->record('completed', null, ['title' => 'Withheld']);
        $this->expectException(ModelNotFoundException::class);
        $this->reader->{$operation}($hire, $case === 'numeric' ? (string) $item->id : $item->uuid);
    }

    private function hire(string $role): AgentHire
    {
        return $this->business->agentHires()->where('role', $role)->sole();
    }

    private function otherBusinessHire(): AgentHire
    {
        return app(WorkspaceInvitations::class)->create('other@example.com', ['seo_auditor'])->agentHires()->sole();
    }

    private function work(AgentHire $hire, string $action, string $status = 'completed'): AgentWorkItem
    {
        return $hire->workItems()->create([
            'customer_id' => $hire->customer_id, 'action' => $action, 'status' => $status,
            'trigger' => 'manual', 'request_key' => (string) Str::uuid(), 'scope_version' => 1,
            'target' => 'https://example.com/?token=private-credential', 'deadline_at' => now()->addDay(),
        ]);
    }
}
