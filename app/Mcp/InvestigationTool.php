<?php

namespace App\Mcp;

use App\Models\AgentConnection;
use App\Models\AgentWorkItem;
use App\Services\AgentWork\Marketing\MarketingManager;
use App\Services\AgentWork\Mcp\Connections;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Psr\Http\Message\ServerRequestInterface;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

#[IsDestructive(false)]
final class InvestigationTool extends ConnectorTool
{
    protected const SCOPES = Connections::SCOPES;

    public function __construct(private readonly bool $ask)
    {
        $this->name = $ask ? 'ask_marketing_manager' : 'get_marketing_investigation';
        $this->description = $ask
            ? 'Ask a marketing question to start an investigation with relevant approved agents. May use credits for reports and creative drafts. No publishing or account changes. Use get_marketing_investigation to follow progress.'
            : 'Check this connection’s investigation and retrieve dated evidence, findings and ranked recommendations. Waits briefly for pending work. Never starts or approves work.';
    }

    public function toArray(): array
    {
        $descriptor = parent::toArray();
        $descriptor['annotations']['readOnlyHint'] = ! $this->ask;
        $descriptor['annotations']['idempotentHint'] = ! $this->ask;
        $descriptor['annotations']['openWorldHint'] = $this->ask;
        $descriptor['inputSchema']['additionalProperties'] = false;

        return $descriptor;
    }

    public function schema(JsonSchema $schema): array
    {
        return $this->ask ? [
            'question' => $schema->string()->max(500)->description('Ask about conversions, channels, visibility, creative or marketing priorities. Business owners can see this question. Omit secrets.')->required(),
            'request_id' => $schema->string()->format('uuid')->description('Optional unique UUID. Reuse only when retrying this question.'),
        ] : [
            'investigation_uuid' => $schema->string()->format('uuid')->description('Investigation UUID returned by ask_marketing_manager.')->required(),
        ];
    }

    public function handle(Request $request, MarketingManager $manager, Connections $connections): Response|ResponseFactory
    {
        $grant = request()->attributes->get(AgentConnection::class);
        if (! $grant instanceof AgentConnection || ! $grant->can_investigate) {
            return Response::error('Connect with permission to ask the Marketing Manager first.');
        }

        $rules = $this->ask
            ? ['question' => 'required|string|max:500', 'request_id' => 'sometimes|uuid']
            : ['investigation_uuid' => 'required|uuid'];
        if (array_diff_key($request->all(), $rules)) {
            return Response::error('Unexpected input. Use the listed tool parameters only.');
        }

        $args = $request->validate($rules);
        $brief = null;
        try {
            $uuid = $this->ask
                ? $manager->ask($grant, trim($args['question']), $args['request_id'] ?? null)->uuid
                : $args['investigation_uuid'];
            $brief = $manager->answer($grant, $uuid);
            if (! $this->ask && ($brief['status'] ?? null) === 'running') {
                // Let short checks finish without asking the client to spend another turn per second.
                // At most one request per connection may hold a worker open. Other reads return immediately.
                $waited = Cache::lock('mcp:poll:'.$grant->uuid, 5)->get(function () use ($grant, $brief) {
                    $this->waitForWork($grant, $brief['tasks']);

                    return true;
                });
                if ($waited) {
                    $fresh = $connections->authenticate(app(ServerRequestInterface::class));
                    $brief = $fresh && $fresh->id === $grant->id ? $manager->answer($fresh, $uuid) : null;
                }
            }

            return $brief ? Response::structured($this->result($brief)) : Response::error('Investigation unavailable for this connection.');
        } catch (AuthorizationException|HttpExceptionInterface|ModelNotFoundException) {
            return Response::error('Investigation unavailable for this connection.');
        } finally {
            Log::info('Marketing Manager connector request', [
                'connection' => $grant->uuid, 'tool' => $this->name,
                'investigation' => $brief['uuid'] ?? null, 'status' => $brief['status'] ?? null,
            ]);
        }
    }

    private function waitForWork(AgentConnection $grant, array $tasks): void
    {
        $pending = collect($tasks)->whereIn('status', ['queued', 'running'])->pluck('work_uuid');
        for ($attempt = 0; $attempt < 3; $attempt++) {
            Sleep::for(1)->second();
            if (! AgentWorkItem::forCustomer($grant->customer_id)->whereIn('uuid', $pending)
                ->whereIn('status', ['queued', 'running'])->where('deadline_at', '>', now())->exists()) {
                break;
            }
        }
    }

    private function result(array $brief): array
    {
        $result = [
            'investigation_uuid' => $brief['uuid'], 'goal' => $brief['goal'], 'focus' => $brief['label'],
            'created_at' => $brief['created_at'], 'status' => $brief['status'], 'summary' => $brief['summary'],
            'tasks' => $brief['tasks'], 'findings' => $brief['findings'], 'recommendations' => $brief['priorities'],
        ];
        if ($brief['status'] === 'running') {
            $result['next_call'] = [
                'name' => 'get_marketing_investigation', 'arguments' => ['investigation_uuid' => $brief['uuid']],
                'after_seconds' => 2,
            ];
        }
        $result['guidance'] = match ($brief['status']) {
            'running' => 'Results are provisional. Follow next_call while running. If still pending after six checks, give the user this investigation UUID to resume later.',
            'waiting' => 'Stop polling. Ask the owner to review pending work or provide missing data in SiteToSpend, then check this investigation again.',
            'unavailable' => 'No current evidence. Review failed or outdated checks and agent access in SiteToSpend before starting a new investigation.',
            'partial' => 'Explain the coverage gaps and qualify recommendations. Missing data does not establish zero activity.',
            default => 'Answer using the dated reports. Cite the agents and distinguish observations from possible causes.',
        };

        return $result;
    }
}
