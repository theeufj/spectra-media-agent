<?php

namespace App\Console\Commands;

use App\Models\Customer;
use App\Models\MarketingDestination;
use App\Models\MarketingExecution;
use App\Services\AgentWork\Execution\ActionRecovery;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

final class ReconcileMarketingAction extends Command
{
    protected $signature = 'agents:execution-reconcile {business} {action} {outcome} {--confirm-checked} {--case= : Internal case reference for escalations and verified rollbacks}';

    protected $description = 'Record a verified outcome (applied, not-applied, escalated or rolled-back) without sending anything';

    public function handle(): int
    {
        $business = $this->argument('business');
        $uuid = $this->argument('action');
        $outcome = $this->argument('outcome');
        if (! Str::isUuid($business) || ! Str::isUuid($uuid) || ! in_array($outcome, ['applied', 'not-applied', 'escalated', 'rolled-back'], true) || ! $this->option('confirm-checked')) {
            $this->error('Check the provider or support case and specify the outcome and --confirm-checked.');

            return self::FAILURE;
        }

        $changed = DB::transaction(function () use ($business, $uuid, $outcome) {
            $workspace = Customer::where('uuid', $business)->lockForUpdate()->first();
            if (! $workspace) {
                return false;
            }
            $action = MarketingExecution::forCustomer($workspace)->where('uuid', $uuid)
                ->lockForUpdate()->first();
            if (! $action) {
                return false;
            }
            if (in_array($outcome, ['escalated', 'rolled-back'], true)) {
                return ActionRecovery::record($action, $outcome, $this->option('case'));
            }
            if ($action->status !== 'unconfirmed') {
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
            $this->error('Check the workspace, action and outcome. Escalation and rollback each require a unique entry and --case=OPS-123.');

            return self::FAILURE;
        }
        Log::info('Marketing execution manually verified', ['business' => $business, 'action' => $uuid, 'outcome' => $outcome]);
        $this->info('Recorded the verified outcome. No action was replayed.');

        return self::SUCCESS;
    }
}
