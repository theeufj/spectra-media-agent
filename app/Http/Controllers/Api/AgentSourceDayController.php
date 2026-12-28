<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AgentSource;
use App\Services\AgentWork\SourceLedger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/** A server-to-server token can only submit days for its one source. */
final class AgentSourceDayController extends Controller
{
    public function __invoke(Request $request, string $uuid, SourceLedger $ledger): JsonResponse
    {
        $token = $request->bearerToken();
        abort_unless(config('agent_work.enabled') && filled($token), 404);
        $source = AgentSource::where('uuid', $uuid)->whereNull('revoked_at')->first();
        abort_unless($source?->token_hash && hash_equals($source->token_hash, hash('sha256', $token)), 404);
        abort_unless($request->isJson(), 415, 'Send application/json.');
        abort_if(strlen($request->getContent()) > 2097152, 413);

        // Laravel decodes {} and [] identically. Only an explicit empty list
        // can assert zero sales, events or spend for this business day.
        $body = json_decode($request->getContent(), false, 8);
        if (! is_object($body) || array_diff(array_keys((array) $body), ['day', 'revision', 'rows'])
            || ! is_string($body->day ?? null) || ! is_int($body->revision ?? null)
            || ! is_array($body->rows ?? null)) {
            throw ValidationException::withMessages(['snapshot' => 'Send a business day, integer revision and complete list of rows.']);
        }

        $rows = array_map(static function ($row) {
            if (! is_object($row)) {
                return null;
            }
            if (is_array($row->campaigns ?? null)) {
                $row->campaigns = array_map(static fn ($part) => is_object($part) ? (array) $part : null, $row->campaigns);
            }

            return (array) $row;
        }, $body->rows);
        $snapshot = $ledger->ingest($source, $body->day, $body->revision, $rows);

        return response()->json($snapshot->only(['day', 'revision']), $snapshot->wasRecentlyCreated ? 201 : 200);
    }
}
