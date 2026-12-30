<?php

namespace App\Services\AgentWork\Execution;

use App\Models\MarketingExecution;

/** Record verified operator interventions. A recovery record must never dispatch a provider write. */
final class ActionRecovery
{
    private const APPLIED = ['succeeded', 'confirmed_applied'];

    public static function record(MarketingExecution $action, string $outcome, ?string $reference): bool
    {
        // Reference an access-controlled case, never copy its contents into an execution or a queue log.
        if (! is_string($reference) || ! preg_match('/^[A-Za-z][A-Za-z0-9_-]{1,31}-[0-9]{1,12}$/D', $reference)) {
            return false;
        }
        $history = $action->recovery ?? [];
        if (isset($history[$outcome]) || isset($history['rolled-back'])) {
            return false;
        }

        $applied = in_array($action->status, self::APPLIED, true);
        $allowed = match ($outcome) {
            'rolled-back' => $applied && self::reversible($action),
            'escalated' => $applied || $action->status === 'unconfirmed',
            default => false,
        };
        if (! $allowed) {
            return false;
        }

        $history[$outcome] = ['reference' => $reference, 'recorded_at' => now()->toIso8601String()];
        $action->update(['recovery' => $history]);

        return true;
    }

    private static function reversible(MarketingExecution $action): bool
    {
        return in_array($action->channel, ['google_ads', 'wordpress'], true);
    }

    /** Owner-safe description only. Preserve original provider receipt and never expose the internal case. */
    public static function summary(MarketingExecution $action): ?array
    {
        $history = $action->recovery;
        if (isset($history['rolled-back'])) {
            return ['title' => 'Rollback verified', 'detail' => 'The previous provider settings were restored. The original receipt is retained.',
                'at' => $history['rolled-back']['recorded_at']];
        }
        if ($action->status === 'unconfirmed') {
            return ['title' => isset($history['escalated']) ? 'Escalated for verification' : 'Verification needed',
                'detail' => 'Contact SiteToSpend with this reference. New actions on the destination are blocked until the provider outcome is verified.'];
        }
        if (isset($history['escalated'])) {
            return ['title' => 'Escalation recorded', 'detail' => 'SiteToSpend recorded a support case for this action.',
                'at' => $history['escalated']['recorded_at']];
        }
        if (! in_array($action->status, ['review', ...self::APPLIED], true)) {
            return null;
        }

        return ['title' => self::reversible($action) ? 'Restoring the previous settings' : 'If something goes wrong',
            'detail' => match ($action->channel) {
                'hubspot' => 'Check the owner and tasks in HubSpot before making any corrections.',
                'google_search' => 'The new campaign starts paused. Verify the campaign in Google Ads before considering activation.',
                'google_ads' => 'Verify the current campaign before approving a separate change. Re-enabling can spend money. A reversal cannot recover spend.',
                'wordpress' => 'Check the latest page revision first. Authorise a separate edit to restore the previous values in the preview.',
                'mailchimp' => 'Email cannot be recalled. Contact SiteToSpend immediately if delivery or audience details are incorrect.',
                default => 'Contact SiteToSpend to investigate a problem. Removing a post cannot undo views or shares.',
            }];
    }
}
