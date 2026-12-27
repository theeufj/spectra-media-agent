<?php

namespace App\Mcp;

use App\Models\AgentConnection;
use App\Services\AgentWork\Mcp\Connections;
use App\Services\AgentWork\Mcp\StudioDrafts;
use App\Services\Creative\StudioImages;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\RendersApp;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

#[RendersApp(CreativeStudioApp::class)]
final class CreativeStudioTool extends ConnectorTool
{
    protected const SCOPES = [Connections::SCOPE, Connections::CREATIVE_SCOPE];

    public function __construct(private readonly bool $create)
    {
        $this->name = $create ? 'create_creative_drafts' : 'open_creative_studio';
        $this->title = $create ? 'Create private drafts' : 'Open Creative Studio';
        $this->description = $create
            ? 'Queue 1–3 private images in the interactive Studio only on explicit request. Each attempt uses credits and sends the brief and selected references to the image provider. Supply parent_uuid to revise. Never shares or publishes.'
            : 'Open the interactive Creative Studio panel inline in supported chats. Read up to three recent private assets or check specific asset UUIDs, captions and feedback. Use review_url to let the signed-in owner choose reviewers. Does not generate or share.';
    }

    public function toArray(): array
    {
        $descriptor = parent::toArray();
        $descriptor['inputSchema']['additionalProperties'] = false;
        $descriptor['annotations'] = [
            'readOnlyHint' => ! $this->create, 'destructiveHint' => false,
            'idempotentHint' => true, 'openWorldHint' => $this->create,
        ];

        return $descriptor;
    }

    public function schema(JsonSchema $schema): array
    {
        return $this->create ? [
            'request_id' => $schema->string()->format('uuid')->description('New UUID for this request. Reuse it on retries only.')->required(),
            'prompt' => $schema->string()->min(5)->max(2500)->description('Image brief or requested revision. Do not include secrets.')->required(),
            'format' => $schema->string()->enum(array_keys(StudioImages::formats()))->required(),
            'count' => $schema->integer()->min(1)->max(3)->description('Number of attempts to reserve.')->required(),
            'use_logo' => $schema->boolean()->description('Include the saved brand logo.'),
            'title' => $schema->string()->max(100),
            'caption' => $schema->string()->max(2200)->description('Optional proposed copy, separate from the image prompt.'),
            'parent_uuid' => $schema->string()->format('uuid')->description('Ready asset to revise without changing the original.'),
        ] : [
            'asset_uuids' => $schema->array()->items($schema->string()->format('uuid'))->min(1)->max(3)->unique()
                ->description('Read these assets only. Omit for latest drafts.'),
            'before_uuid' => $schema->string()->format('uuid')->description('Use next_before_uuid for older drafts. Omit when selecting assets.'),
        ];
    }

    public function handle(Request $request, Connections $connections, StudioDrafts $drafts): Response|ResponseFactory
    {
        $grant = request()->attributes->get(AgentConnection::class);
        if (! $grant instanceof AgentConnection || ! ($hire = $connections->creativeHire($grant))) {
            return Response::error('Connect Creative Studio with the assigned Ad Creative Producer first.');
        }

        $rules = $this->create ? [
            'request_id' => 'required|uuid', 'prompt' => 'required|string|min:5|max:2500',
            'count' => 'required|integer:strict|min:1|max:3',
            'use_logo' => 'sometimes|boolean:strict', 'title' => 'nullable|string|max:100',
            'caption' => 'nullable|string|max:2200', 'parent_uuid' => 'nullable|uuid',
            'format' => ['required', 'string', Rule::in(array_keys(StudioImages::formats()))],
        ] : [
            'asset_uuids' => 'sometimes|array|list|min:1|max:3|prohibits:before_uuid',
            'asset_uuids.*' => 'required|uuid|distinct:ignore_case', 'before_uuid' => 'sometimes|uuid',
        ];
        if (array_diff_key($request->all(), $rules) || array_key_exists('asset_uuids.*', $request->all())) {
            return Response::error('Use only the listed Creative Studio parameters.');
        }

        try {
            $args = $request->validate($rules);
            [$data, $previews] = $drafts->result($grant, $hire, $args, $this->create);

            Log::info('Creative Studio connector request', [
                'connection' => $grant->uuid, 'tool' => $this->name,
                'statuses' => array_count_values(array_column($data['assets'], 'status')),
            ]);

            // Only the app needs image bytes. Plain MCP clients receive the same useful text and links.
            return Response::structured($data)->withMeta(['previews' => (object) $previews]);
        } catch (ValidationException $error) {
            return Response::error($error->validator->errors()->first());
        } catch (AuthorizationException|HttpExceptionInterface|ModelNotFoundException) {
            return Response::error('Creative Studio or draft unavailable for this connection.');
        }
    }
}
