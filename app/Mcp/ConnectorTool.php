<?php

namespace App\Mcp;

use App\Services\AgentWork\Mcp\Connections;
use Laravel\Mcp\Server\Tool;

abstract class ConnectorTool extends Tool
{
    protected const SCOPES = [Connections::SCOPE];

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
        $descriptor['securitySchemes'] = [['type' => 'oauth2', 'scopes' => static::SCOPES]];
        // Some MCP clients read the OAuth declaration only from _meta.
        $descriptor['_meta']['securitySchemes'] = $descriptor['securitySchemes'];

        return $descriptor;
    }
}
