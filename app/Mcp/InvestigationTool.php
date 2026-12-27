<?php

namespace App\Mcp;

use App\Models\AgentConnection;
use App\Models\AgentFollowUp;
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
    protected const SCOPES = [Connections::SCOPE, Connections::INVESTIGATE_SCOPE];

    public function __construct(private readonly bool $ask)
    {
        $this->name = $ask ? 'ask_marketing_manager' : 'get_marketing_investigation';
        $this->description = $ask
            ? 'Ask a marketing question to start an investigation with relevant approved agents. May use credits for reports and creative drafts. No publishing or account changes. Use get_marketing_investigation to follow progress.'
            : 'Check this connection’s investigation, recommendations and delegated work. For follow-up requests, show the owner_review_url to the owner and read this investigation again after approval. Never starts or approves work.';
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
            $followUps = collect($brief['priorities'] ?? [])->pluck('follow_up')->filter()
                ->whereIn('status', ['queued', 'running'])->pluck('task_uuid')->all();
            if (! $this->ask && (($brief['status'] ?? null) === 'running' || $followUps)) {
                // Let short checks finish without asking the client to spend another turn per second.
                // At most one request per connection may hold a worker open. Other reads return immediately.
                $waited = Cache::lock('mcp:poll:'.$grant->uuid, 5)->get(function () use ($grant, $brief, $followUps) {
                    $this->waitForWork($grant, $brief['tasks'], $followUps);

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

    private function waitForWork(AgentConnection $grant, array $tasks, array $followUps): void
    {
        $pending = collect($tasks)->whereIn('status', ['queued', 'running'])->pluck('work_uuid');
        for ($attempt = 0; $attempt < 3; $attempt++) {
            Sleep::for(1)->second();
            if ($followUps && AgentFollowUp::forCustomer($grant->customer_id)->whereIn('uuid', $followUps)
                ->whereIn('status', ['queued', 'running'])->exists()) {
                continue;
            }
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
        $pending = false;
        if (isset($brief['owner_review_url'])) {
            $result['owner_review_url'] = $brief['owner_review_url'];
            foreach ($result['recommendations'] as $i => $recommendation) {
                unset($result['recommendations'][$i]['follow_up']['selection']);
                if (in_array($recommendation['follow_up']['status'] ?? null, ['queued', 'running'], true)) {
                    $pending = true;
                }
            }
            $result['follow_up_counts'] = array_count_values(array_column(array_column($brief['priorities'], 'follow_up'), 'status'));
            $result['follow_up_guidance'] = 'Only the signed-in owner can select and approve tasks at owner_review_url. Share the link when asked to act. After approval, recheck this investigation. Follow-ups are checks or drafts. Only live_actions shows separate owner-approved operations. An unconfirmed operation requires manual verification. Explain any needs_input results.';
        }
        if ($brief['status'] === 'running' || $pending) {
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
