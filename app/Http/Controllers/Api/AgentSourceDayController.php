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
        $source = $this->authenticate($uuid, $request->bearerToken());
        [$day, $revision, $rows] = SourceRows::decodeDay($this->body($request));
        $snapshot = $ledger->ingest($source, $day, $revision, $rows);

        return response()->json($snapshot->only(['day', 'revision']), $snapshot->wasRecentlyCreated ? 201 : 200);
    }

    public function bookings(Request $request, string $uuid, string $website, SourceLedger $ledger): JsonResponse
    {
        // Send both credentials in the standard redacted header. Neither token gains a second scope.
        [$salesToken, $eventsToken] = array_pad(explode('.', $request->bearerToken() ?? '', 2), 2, null);
        $sales = $this->authenticate($uuid, $salesToken);
        $events = $this->authenticate($website, $eventsToken);
        abort_unless($sales->customer_id === $events->customer_id && $sales->kind === 'provider' && $events->kind === 'website', 404);

        [$day, $revision, $currency, $providerRows, $websiteRows] = SourceRows::decodeBookingDay($this->body($request));
        $created = $ledger->ingestBookingDay($sales, $events, $day, $revision, $currency, $providerRows, $websiteRows);

        return response()->json(compact('day', 'revision'), $created ? 201 : 200);
    }

    private function authenticate(string $uuid, #[\SensitiveParameter] ?string $token): AgentSource
    {
        abort_unless(config('agent_work.enabled') && filled($token), 404);
        $source = AgentSource::where('uuid', $uuid)->whereNull('revoked_at')->first();
        abort_unless($source?->token_hash && hash_equals($source->token_hash, hash('sha256', $token)), 404);

        return $source;
    }

    private function body(Request $request): string
    {
        abort_unless($request->isJson(), 415, 'Send application/json.');
        abort_if(strlen($request->getContent()) > SourceRows::MAX_BYTES, 413);

        return $request->getContent();
    }
}
