<?php

namespace App\Console\Commands;

use App\Models\Customer;
use App\Services\AgentWork\Execution\Destinations;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

final class BindMarketingDestination extends Command
{
    protected $signature = 'agents:execution-bind {business} {channel} {--confirm-ownership} {--revoke}';

    protected $description = 'Bind one verified marketing destination from JSON on standard input, or revoke it';

    public function handle(Destinations $destinations): int
    {
        $channel = $this->argument('channel');
        $uuid = $this->argument('business');
        if (! Str::isUuid($uuid) || ! isset(Destinations::CHANNELS[$channel]) || (! $this->option('revoke') && ! $this->option('confirm-ownership'))) {
            $this->error('Use a workspace UUID and google_ads, google_search, hubspot, instagram, facebook, google_business_profile, mailchimp or wordpress. Verify ownership before --confirm-ownership.');

            return self::FAILURE;
        }
        try {
            $business = Customer::where('uuid', $uuid)->firstOrFail();
            $binding = null;
            if (! $this->option('revoke')) {
                if (stream_isatty(STDIN)) {
                    $this->error('Pipe one JSON object from a private source. Do not enter credentials at the terminal.');

                    return self::FAILURE;
                }
                $binding = json_decode(stream_get_contents(STDIN, 8193), true, 10, JSON_THROW_ON_ERROR);
                if (! $binding || ! is_array($binding)) {
                    return self::FAILURE;
                }
            }
            $destinations->bind($business, $channel, $binding);
        } catch (\Throwable) {
            // Do not report a provider secret or an unfiltered database exception.
            $this->error('Check the workspace, active assignment, destination fields, existing ownership or unresolved attempts.');

            return self::FAILURE;
        }
        $this->info($binding ? 'Destination bound. Live changes require a separate owner preview and approval.' : 'Access revoked. Outstanding previews, scheduled posts and queued work cancelled. Check any action already in progress with the provider.');

        return self::SUCCESS;
    }
}
