<?php

namespace App\Services\AgentWork;

use App\Models\AgentToolGrant;
use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;

/**
 * Jobs for the approved team often arrive together. Reuse only normalised,
 * encrypted totals for this exact grant, reporting window and operation.
 * Never cache tokens, contact records or raw API responses.
 */
final class SharedToolRead
{
    public function read(AgentToolGrant $grant, string $period, Closure $read): mixed
    {
        if (($grant->credentials['insights'] ?? false) !== true) {
            return $read();
        }

        $key = "agent-totals:{$grant->customer_id}:{$grant->id}:{$grant->tool}:{$period}";
        $cached = Cache::get($key);
        if (is_string($cached)) {
            return Crypt::decrypt($cached);
        }
        try {
            return Crypt::decrypt(Cache::lock($key.':read', 45)->block(8, fn () => Cache::remember(
                $key, 300, fn () => Crypt::encrypt($read()),
            )));
        } catch (LockTimeoutException) {
            throw new WorkUnavailable('import_busy', 'Another agent is still importing this source. Refresh in a few minutes.', temporaryRead: true);
        }
    }
}
