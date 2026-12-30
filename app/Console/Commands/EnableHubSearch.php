<?php

namespace App\Console\Commands;

use App\Jobs\Scheduled\MonitorHubSearch;
use App\Models\AgentHire;
use App\Models\User;
use App\Services\AgentWork\WorkUnavailable;
use App\Services\Learn\HubSearchAccess;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

final class EnableHubSearch extends Command
{
    protected $signature = 'learn:monitor {hire : SiteToSpend SEO Auditor UUID} {owner : Granting admin owner email}
        {property : Exact GA4 resource, properties/…} {--confirm : Confirm the owner approved daily article reporting}';

    protected $description = 'Enable daily read-only performance checks for the public SiteToSpend Knowledge Hub';

    public function handle(HubSearchAccess $access): int
    {
        $hire = Str::isUuid($this->argument('hire')) ? AgentHire::where('uuid', $this->argument('hire'))->first() : null;
        $owner = User::where('email', $this->argument('owner'))->first();
        $property = $this->argument('property');
        if (! $hire || ! $owner || ! preg_match('~^properties/[0-9]+$~D', $property) || ! $this->option('confirm')) {
            $this->error('Confirm the approved SEO Auditor, owner and Analytics property.');

            return self::FAILURE;
        }
        try {
            $access->enable($hire, $owner, $property);
        } catch (WorkUnavailable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        MonitorHubSearch::dispatch();
        $this->info('Daily Knowledge Hub checks enabled. The first check is queued.');

        return self::SUCCESS;
    }
}
