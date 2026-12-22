<?php

namespace App\Jobs;

use App\Models\AgentActivity;
use App\Models\Customer;
use App\Notifications\CriticalAgentAlert;
use App\Services\GTM\GTMContainerService;
use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/** Presence of the assigned container is a separate check from conversion delivery. */
class VerifyGtmInstallation implements ShouldQueue
{
    use \App\Jobs\Concerns\RecordsAgentRun, Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public $tries = 1;

    public $timeout = 600;

    /**
     * Re-check an already-verified customer no more often than this. A site can
     * lose its snippet in a redeploy, so verification is not permanent — but it
     * does not need checking hourly either.
     */
    private const RECHECK_AFTER_DAYS = 7;

    /**
     * How long a customer may sit with a container they have not installed
     * before someone is told. Long enough not to nag during setup, short enough
     * that they are not left silently untracked.
     */
    private const CHASE_AFTER_DAYS = 3;

    public function handle(GTMContainerService $gtm): void
    {
        $runStart = $this->startRun();

        $customers = Customer::advertising()->whereNotNull('gtm_container_id')
            ->whereNotNull('website')
            ->where('is_sandbox', false)
            ->where(function ($q) {
                $q->whereNull('gtm_last_verified')
                    ->orWhere('gtm_last_verified', '<', now()->subDays(self::RECHECK_AFTER_DAYS))
                    ->orWhere(fn ($missing) => $missing->where('gtm_installed', false)
                        ->where('gtm_last_verified', '<=', now()->subDays(self::CHASE_AFTER_DAYS)));
            })
            ->get();

        $verified = 0;
        $missing = 0;
        $newlyVerified = 0;
        $mismatched = 0;
        $errors = 0;

        foreach ($customers as $customer) {
            try {
                $wasInstalled = $customer->gtm_installed;
                $result = $gtm->verifySnippetInstalled($customer);

                // A failed check is not evidence the snippet is missing — the
                // site may be down, slow, or blocking us. Recording that as
                // "not installed" would chase customers who did nothing wrong
                // and, worse, flip a previously-verified customer to false.
                if (! ($result['success'] ?? false)) {
                    $errors++;
                    AgentActivity::record('conversion_tracking', 'gtm_check_unavailable',
                        'The website could not be checked. Previous tracking status retained.',
                        $customer->id, null, ['reason' => 'verification_unavailable'], 'failed');
                    Log::warning('VerifyGtmInstallation: could not check site, leaving state unchanged', [
                        'customer_id' => $customer->id,
                        'error' => $result['error'] ?? 'unknown',
                    ]);

                    continue;
                }

                $installed = (bool) $result['installed'];

                $customer->update([
                    'gtm_installed' => $installed,
                    'gtm_last_verified' => now(),
                ]);

                if ($installed) {
                    $verified++;
                    if (! $wasInstalled) {
                        $newlyVerified++;
                        AgentActivity::record('conversion_tracking', 'gtm_snippet_verified',
                            'The assigned Tag Manager container is present. Conversion delivery is a separate check.',
                            $customer->id, null, ['reason' => 'assigned_container_detected']);
                    }

                    continue;
                }

                $missing++;
                $mismatched += (int) ! empty($result['detected']);
                $this->chaseIfOverdue($customer, $result);
            } catch (\Throwable $e) {
                // Surface in the admin dashboard; keep the batch running.
                report($e);
                $errors++;
                Log::error("VerifyGtmInstallation: failed for customer {$customer->id}: ".$e->getMessage());
            }
        }

        Log::info('VerifyGtmInstallation: complete', [
            'checked' => $customers->count(),
            'installed' => $verified,
            'missing' => $missing,
        ]);

        $this->finishRun($runStart, actions: $newlyVerified, errors: $errors, warnings: $missing,
            scope: $customers->count().' customers',
            note: $errors ? 'gtm_check_incomplete' : ($missing ? 'assigned_container_missing' : 'gtm_checks_complete'),
            details: ['count' => $customers->count(), 'verified' => $verified, 'result' => [
                ['operation' => 'container_mismatch', 'count' => $mismatched],
                ['operation' => 'container_absent', 'count' => $missing - $mismatched],
            ]]);
    }

    /**
     * Tell someone when a container has sat uninstalled long enough to matter.
     *
     * Recorded either way, so "provisioned but never installed" is visible as a
     * state rather than inferred from an absence of conversions.
     */
    private function chaseIfOverdue(Customer $customer, array $result): void
    {
        $provisionedAt = $customer->gtm_config['provisioned_at'] ?? null;
        $otherContainers = count($result['detected'] ?? []);
        $signals = $result['signals'] ?? [];
        $reason = $otherContainers ? 'container_mismatch' : 'container_absent';
        $issue = $otherContainers
            ? 'The website contains a different Tag Manager container from the one assigned to this account.'
            : 'The assigned Tag Manager container was not detected on the website.';
        $guidance = in_array('signup_import_configured', $signals, true)
            ? 'A separate signup import is configured. Verify Google delivery before changing any tags.'
            : 'Check the container owner and conversion destination before adding tags to avoid duplicate events.';
        $details = ['reason' => $reason, 'count' => $otherContainers, 'source' => $signals];

        AgentActivity::record('conversion_tracking', 'gtm_snippet_missing', $issue.' '.$guidance,
            $customer->id, null, $details, 'attention');

        if (! $provisionedAt || CarbonImmutable::parse($provisionedAt)->addDays(self::CHASE_AFTER_DAYS)->isFuture()) {
            return;
        }

        $cacheKey = "gtm_install_chased:{$customer->id}:{$customer->gtm_container_id}";
        if (! cache()->add($cacheKey, true, now()->addDays(self::CHASE_AFTER_DAYS))) {
            return;
        }

        try {
            CriticalAgentAlert::deliver(
                'gtm_not_installed',
                'Check Tag Manager for '.$customer->name,
                $issue.' '.$guidance,
                ['customer_id' => $customer->id, 'container_id' => $customer->gtm_container_id, ...$details],
                CriticalAgentAlert::RECIPIENTS_ADMINS,
                $customer
            );
        } catch (\Throwable $e) {
            cache()->forget($cacheKey);
            throw $e;
        }
    }

    public function failed(\Throwable $exception): void
    {
        Log::error('VerifyGtmInstallation failed: '.$exception->getMessage());
        $this->recordRunFailure($exception);
    }
}
