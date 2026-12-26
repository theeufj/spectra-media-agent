<?php

namespace App\Mcp;

use App\Models\AgentConnection;
use App\Services\AgentWork\Marketing\MarketingManager;
use App\Services\AgentWork\Mcp\AgentReader;
use App\Services\AgentWork\Mcp\Connections;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Log;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly, IsIdempotent, IsDestructive(false), IsOpenWorld(false)]
final class AgentTool extends Tool
{
    public const DESCRIPTIONS = [
        'list_agents' => 'List shared agents, their current status and the latest Marketing Manager brief when explicitly shared with this connection.',
        'get_agent_capabilities' => 'Describe one agent and the types of reports it produces. This connector only reads existing work.',
        'get_work_history' => 'List recent work for one agent, newest first, including status, dates, revisions and work UUIDs. Pass next_before as before for older work.',
        'get_latest_report' => 'Read the latest completed report or creative draft, including prioritised next steps and outcomes where available. Check work.outdated and next_steps_current. Observed changes do not prove causation.',
        'get_report' => 'Read a report or creative draft and its next steps by work UUID from get_work_history. Check work.outdated and next_steps_current before using it.',
    ];

    public function __construct(string $name, string $description)
    {
        $this->name = $name;
        $this->description = $description;
    }

    /**
     * @return array{
     *     name: string, title?: string|null, description?: string|null, inputSchema?: array<string, mixed>,
     *     outputSchema?: array<string, mixed>, annotations?: array<string, mixed>, _meta: array<string, mixed>,
     *     securitySchemes: list<array{type: string, scopes: list<string>}>
     * }
     */
    public function toArray(): array
    {
        $descriptor = parent::toArray();
        $descriptor['securitySchemes'] = [['type' => 'oauth2', 'scopes' => [Connections::SCOPE]]];
        // Some MCP clients read the OAuth declaration only from _meta.
        $descriptor['_meta']['securitySchemes'] = $descriptor['securitySchemes'];

        return $descriptor;
    }

    public function schema(JsonSchema $schema): array
    {
        if ($this->name === 'list_agents') {
            return [];
        }

        return ['agent_uuid' => $schema->string()->description('Agent UUID from list_agents.')->required()] + match ($this->name) {
            'get_report' => ['work_uuid' => $schema->string()->description('Completed work UUID for this agent.')->required()],
            'get_work_history' => [
                'before' => $schema->string()->description('Optional next_before cursor from the previous page.'),
                'limit' => $schema->integer()->min(1)->max(50)->description('Number of items, default 10.'),
            ],
            default => [],
        };
    }

    public function handle(Request $request, Connections $connections, AgentReader $reader): Response|ResponseFactory
    {
        $grant = request()->attributes->get(AgentConnection::class);
        if (! $grant instanceof AgentConnection || ! $grant->customer) {
            return Response::error('Connect a business first.');
        }

        $response = null;
        try {
            $response = $this->read($grant, $request, $connections, $reader);

            return $response;
        } finally {
            // Only successful reads have a structured result. Never log caller input or report contents.
            $result = $response instanceof ResponseFactory ? $response->getStructuredContent() : null;
            Log::info('Agent connector read completed', [
                'connection' => $grant->uuid, 'tool' => $this->name,
                'role' => $result['agent']['role'] ?? null, 'success' => $result !== null,
            ]);
        }
    }

    private function read(AgentConnection $grant, Request $request, Connections $connections, AgentReader $reader): Response|ResponseFactory
    {
        // Never accept a workspace, user, server method or arbitrary query from the caller.
        $rules = $this->name === 'list_agents' ? [] : ['agent_uuid' => 'required|uuid'];
        $rules += match ($this->name) {
            'get_report' => ['work_uuid' => 'required|uuid'],
            'get_work_history' => ['before' => 'sometimes|uuid', 'limit' => 'sometimes|integer|min:1|max:50'],
            default => [],
        };

        if (array_diff_key($request->all(), $rules)) {
            return Response::error('Unexpected input. Use the listed tool parameters only.');
        }
        $args = $request->validate($rules);
        $hires = $connections->hires($grant->customer, $grant);
        if ($this->name === 'list_agents') {
            $brief = $hires->isNotEmpty() && $grant->exists
                ? app(MarketingManager::class)->shared($grant->customer, $hires) : null;
            $result = Response::structured([
                'business' => $grant->customer->name,
                ...($brief ? ['marketing_manager' => $brief] : []),
            ] + $reader->agents($hires));
            // Discovery, failures and empty results never satisfy a connection test.
            if ($hires->isNotEmpty() && $grant->exists) {
                $grant->increment('list_revision');
            }

            return $result;
        }
        $hire = $hires->get($args['agent_uuid']);
        if (! $hire) {
            return Response::error('Agent or work unavailable.');
        }

        try {
            return Response::structured(match ($this->name) {
                'get_agent_capabilities' => $reader->capabilities($hire),
                'get_work_history' => $reader->history($hire, $args['before'] ?? null, (int) ($args['limit'] ?? 10)),
                'get_latest_report' => $reader->report($hire),
                'get_report' => $reader->report($hire, $args['work_uuid']),
                default => throw new \LogicException('Unregistered agent tool.'),
            });
        } catch (ModelNotFoundException) {
            return Response::error('Agent or work unavailable.');
        }
    }
}
