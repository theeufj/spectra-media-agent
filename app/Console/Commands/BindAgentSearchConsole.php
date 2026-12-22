<?php

namespace App\Console\Commands;

use App\Models\Customer;
use App\Services\AgentWork\AgentCatalogue;
use App\Services\SEO\SearchConsoleService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Operator-only. Platform access by itself never authorises a business to use a property. */
final class BindAgentSearchConsole extends Command
{
    protected $signature = 'agents:bind-search-console
        {business : Business UUID}
        {property : Existing HTTPS root property or sc-domain property}
        {--confirm-ownership : I have independently verified this business controls the host and authorised this property}';

    protected $description = 'Bind an existing Search Console property without creating tags or changing anything at Google';

    public function handle(AgentCatalogue $catalogue, SearchConsoleService $search): int
    {
        $uuid = $this->argument('business');
        $site = $this->argument('property');
        $customer = Str::isUuid($uuid) ? Customer::where('uuid', $uuid)->where('is_sandbox', false)->first() : null;
        if (! $customer || ! $catalogue->enabledFor($customer->id) || ! $this->option('confirm-ownership')) {
            $this->error('Choose an enabled business. Verify its ownership and authorisation independently before using --confirm-ownership.');

            return self::FAILURE;
        }
        $host = strtolower((string) parse_url((string) $customer->website, PHP_URL_HOST));
        if (! str_contains($host, '.') || ! filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)
            || ! in_array($site, ['https://'.$host.'/', 'sc-domain:'.$host, 'sc-domain:'.preg_replace('/^www\./', '', $host)], true)) {
            $this->error('The property must match the website host. Use its HTTPS root with a trailing slash, or its domain property.');

            return self::FAILURE;
        }

        try {
            if (! $search->canReadProperty($site)) {
                $this->error('The platform account cannot read this exact Search Console property.');

                return self::FAILURE;
            }
        } catch (\Throwable $e) {
            report($e);
            $this->error('Could not verify current Search Console access. Retry after checking the connection.');

            return self::FAILURE;
        }

        $bound = DB::transaction(function () use ($customer, $catalogue, $host, $site) {
            // Different businesses can try to bind the same host or domain property concurrently.
            DB::select('SELECT pg_advisory_xact_lock(hashtext(?))', ['agent-search:'.preg_replace('/^www\./', '', $host)]);
            $current = Customer::where('is_sandbox', false)->lockForUpdate()->find($customer->id);
            if (! $current || ! $catalogue->enabledFor($current->id) || $current->website !== $customer->website
                || ($current->search_console_property && $current->search_console_property !== $site)
                || ($current->search_console_verified_host && $current->search_console_verified_host !== $host)) {
                return false;
            }
            if (Customer::withTrashed()->whereKeyNot($current->id)->where(fn ($query) => $query
                ->where('search_console_property', $site)->orWhere('search_console_verified_host', $host))->exists()) {
                return false;
            }
            $current->forceFill([
                'search_console_property' => $site,
                'search_console_verified_host' => $host,
                'search_console_verified_at' => now(),
            ])->save();

            return true;
        });
        if (! $bound) {
            $this->error('The website or access changed, or a binding conflicts. Resolve the existing binding before trying again.');

            return self::FAILURE;
        }
        Cache::forget('search_console_sites');
        $this->info("Bound the existing property to {$host}. Enable Search Console checks on the SEO assignment.");

        return self::SUCCESS;
    }
}
