<?php

namespace App\Console\Commands;

use App\Models\Customer;
use App\Models\MarketingDestination;
use App\Models\MarketingExecution;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

final class ReconcileMarketingAction extends Command
{
    protected $signature = 'agents:execution-reconcile {business} {action} {outcome} {--confirm-checked}';

    protected $description = 'Record a manually verified provider outcome (applied or not-applied) without sending anything';

    public function handle(): int
    {
        $business = $this->argument('business');
        $uuid = $this->argument('action');
        $outcome = $this->argument('outcome');
        if (! Str::isUuid($business) || ! Str::isUuid($uuid) || ! in_array($outcome, ['applied', 'not-applied'], true) || ! $this->option('confirm-checked')) {
            $this->error('Verify the final provider status before specifying applied or not-applied and --confirm-checked.');

            return self::FAILURE;
        }

        $changed = DB::transaction(function () use ($business, $uuid, $outcome) {
            $workspace = Customer::where('uuid', $business)->lockForUpdate()->first();
            if (! $workspace) {
                return false;
            }
            $action = MarketingExecution::forCustomer($workspace)->where('uuid', $uuid)
                ->where('status', 'unconfirmed')->lockForUpdate()->first();
            if (! $action) {
                return false;
            }
            $destination = MarketingDestination::forCustomer($workspace)->lockForUpdate()->findOrFail($action->marketing_destination_id);
            $applied = $outcome === 'applied';
            $action->update(['status' => $applied ? 'confirmed_applied' : 'confirmed_absent',
                'finished_at' => now(), 'payload' => null,
                'receipt' => ['reference' => $uuid, 'summary' => $applied ? 'Operator verified the change at the provider.' : 'Operator verified that the change did not take effect.']]);
            if ($destination->binding === null) {
                $destination->update(['target' => null]);
            }

            return true;
        });
        if (! $changed) {
            $this->error('No matching unconfirmed action in this workspace.');

            return self::FAILURE;
        }
        Log::info('Marketing execution manually verified', ['business' => $business, 'action' => $uuid, 'outcome' => $outcome]);
        $this->info('Recorded the verified outcome. No action was replayed.');

        return self::SUCCESS;
    }
}
