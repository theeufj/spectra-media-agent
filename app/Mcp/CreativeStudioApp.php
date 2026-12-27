<?php

namespace App\Mcp;

use Laravel\Mcp\Response;
use Laravel\Mcp\Server\AppResource;
use Laravel\Mcp\Server\Attributes\AppMeta;

// A cacheable shell only. The host supplies authorised previews alongside the tool response.
#[AppMeta(connectDomains: [], resourceDomains: [], frameDomains: [], domain: false)]
final class CreativeStudioApp extends AppResource
{
    protected string $uri = 'ui://sitetospend/creative-studio-v1.html';

    protected string $title = 'Creative Studio';

    protected string $description = 'Compare private drafts, request revisions and open owner review.';

    public function handle(): Response
    {
        return Response::view('mcp.creative-studio')->withMeta([
            'openai/widgetDescription' => 'The inline Creative Studio panel shows private previews, draft status and reviewer feedback. Users can request revisions and open SiteToSpend to choose reviewers.',
        ]);
    }
}
