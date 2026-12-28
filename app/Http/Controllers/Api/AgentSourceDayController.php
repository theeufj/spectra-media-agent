<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AgentSource;
use App\Services\AgentWork\SourceLedger;
use App\Services\AgentWork\SourceRows;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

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
        abort_if(strlen($request->getContent()) > SourceRows::MAX_BYTES, 413);

        [$day, $revision, $rows] = SourceRows::decodeDay($request->getContent());
        $snapshot = $ledger->ingest($source, $day, $revision, $rows);

        return response()->json($snapshot->only(['day', 'revision']), $snapshot->wasRecentlyCreated ? 201 : 200);
    }
}
