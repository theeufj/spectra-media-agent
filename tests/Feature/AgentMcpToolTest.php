<?php

namespace Tests\Feature;

use App\Mcp\AgentTool;
use App\Models\AgentConnection;
use App\Services\AgentWork\Mcp\AgentReader;
use App\Services\AgentWork\Mcp\Connections;
use App\Services\AgentWork\WorkspaceInvitations;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Laravel\Mcp\Request;
use Tests\TestCase;

final class AgentMcpToolTest extends TestCase
{
    use DatabaseTransactions;

    public function test_all_tool_descriptors_advertise_only_read_access(): void
    {
        $expected = [['type' => 'oauth2', 'scopes' => ['agents:read']]];
        foreach (AgentTool::DESCRIPTIONS as $name => $description) {
            $descriptor = (new AgentTool($name, $description))->toArray();
            $this->assertSame($expected, $descriptor['securitySchemes']);
            $this->assertSame($expected, $descriptor['_meta']['securitySchemes']);
            $this->assertTrue($descriptor['annotations']['readOnlyHint']);
        }
    }

    public function test_read_log_identifies_only_the_connection_tool_outcome_and_authorised_role(): void
    {
        config(['agent_work.enabled' => true]);
        Mail::fake();
        $business = app(WorkspaceInvitations::class)->create('owner@example.com', ['seo_auditor']);
        $hire = $business->agentHires()->sole();
        $grant = new AgentConnection;
        $grant->uuid = (string) Str::uuid();
        $grant->assignments = [$hire->uuid => $hire->role];
        $grant->setRelation('customer', $business);
        request()->attributes->set(AgentConnection::class, $grant);

        $entries = [];
        Log::listen(function (MessageLogged $event) use (&$entries) {
            if ($event->message === 'Agent connector read completed') {
                $entries[] = $event->context;
            }
        });

        $connections = app(Connections::class);
        $reader = app(AgentReader::class);
        $list = new AgentTool('list_agents', AgentTool::DESCRIPTIONS['list_agents']);
        $list->handle(new Request, $connections, $reader);
        $tool = new AgentTool('get_agent_capabilities', AgentTool::DESCRIPTIONS['get_agent_capabilities']);
        $tool->handle(new Request(['agent_uuid' => $hire->uuid]), $connections, $reader);
        $tool->handle(new Request(['agent_uuid' => $hire->uuid, 'role' => 'private-input']), $connections, $reader);

        $this->assertSame([
            ['connection' => $grant->uuid, 'tool' => 'list_agents', 'role' => null, 'success' => true],
            ['connection' => $grant->uuid, 'tool' => 'get_agent_capabilities', 'role' => 'seo_auditor', 'success' => true],
            ['connection' => $grant->uuid, 'tool' => 'get_agent_capabilities', 'role' => null, 'success' => false],
        ], $entries);
    }
}
