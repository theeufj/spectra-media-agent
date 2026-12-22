<?php

namespace App\Console\Commands;

use App\Models\Customer;
use App\Services\AgentWork\WorkUnavailable;
use App\Services\GTM\ManagedGtmBinding;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

final class BindAgentGtm extends Command
{
    protected $signature = 'agents:bind-gtm
        {business : Business UUID}
        {container : Numeric container ID under the platform account}
        {publicId : GTM-... identifier for the same container}
        {--confirm-ownership : Confirm you independently verified this business controls the container}';

    protected $description = 'Confirm an existing managed GTM web container for the business without provisioning or publishing';

    public function handle(ManagedGtmBinding $bindings): int
    {
        $uuid = $this->argument('business');
        $business = Str::isUuid($uuid) ? Customer::where('uuid', $uuid)->first() : null;
        if (! $business) {
            $this->error('Choose a valid business UUID.');

            return self::FAILURE;
        }
        if (! $this->option('confirm-ownership')) {
            $this->error('Verify container ownership for '.$business->name.' and '.$business->website.' before using --confirm-ownership.');

            return self::FAILURE;
        }
        try {
            $bindings->bind($business, $this->argument('container'), strtoupper($this->argument('publicId')));
        } catch (WorkUnavailable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info('Verified the managed container for '.$business->name.'. No workspace or version was changed.');

        return self::SUCCESS;
    }
}
