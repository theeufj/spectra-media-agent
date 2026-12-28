<?php

namespace App\Services\AgentWork\Pages;

use App\Models\AgentHire;
use App\Models\AgentWorkItem;
use App\Models\Customer;
use App\Models\User;
use Illuminate\Validation\ValidationException;

/** A business owner's manual GA4 check is separate from a blocked browser send. */
final class TagReceipt
{
    public const EVENT_CODES = ['tag_event_count', 'tag_send_count', 'tag_repeat', 'tag_destination', 'tag_fields', 'tag_value'];

    /** The caller holds the owner, business and hire checks and the assignment lock. */
    public static function record(AgentHire $hire, AgentWorkItem $item, User $owner, string $suffix): void
    {
        $current = $hire->workItems()->latest('id')->lockForUpdate()->first();
        if (! $current || ! $current->is($item) || ! self::eligible($hire, $current)) {
            throw ValidationException::withMessages(['receipt_suffix' => 'Open the latest completed inspection for this assignment.']);
        }
        $delivery = $current->events()->where('event', 'completed')->first()?->evidence['delivery'] ?? [];
        if (! self::matches($hire, $delivery) || empty($delivery['issues'])) {
            throw ValidationException::withMessages(['receipt_suffix' => 'There is no open event issue for this destination.']);
        }
        // A retried submission must not replace the first tester or receipt.
        if ($current->events()->where('event', 'destination_receipt')->exists()) {
            return;
        }
        $current->record('destination_receipt', $owner, [
            'reference' => '••••'.strtoupper($suffix),
            'tester' => 'Owner '.substr($owner->uuid, -8),
            'recorded_at' => now()->toIso8601String(),
            'inspection' => $current->uuid,
            'issues' => $delivery['issues'],
            'destination' => $delivery['destination'],
            'event' => $delivery['event'],
            'url' => $delivery['url'],
        ]);
    }

    private static function eligible(AgentHire $hire, AgentWorkItem $item): bool
    {
        return $hire->monitored() && $hire->role === 'tag_manager' && $hire->status === 'active'
            && $item->action === 'inspect' && $item->status === 'completed' && ! $item->needs_refresh
            && $item->scope_version === $hire->scope_version && ($item->scan_state['complete'] ?? false)
            && $hire->customer instanceof Customer && MonitorSettings::matches($hire->customer, $item->target);
    }

    private static function matches(AgentHire $hire, array $proof): bool
    {
        return filled($proof['destination'] ?? null) && $proof['destination'] === $hire->settings['destination']
            && filled($proof['event'] ?? null) && $proof['event'] === $hire->settings['event_name']
            && ($proof['url'] ?? null) === $hire->settings['url'];
    }

    /** Only the immediately following inspection may use a receipt, even on failure. */
    public static function retest(AgentHire $hire, AgentWorkItem $item, array $page): ?array
    {
        if ($hire->role !== 'tag_manager' || empty($hire->settings['event_name'])) {
            return null;
        }
        $tested = ($page['runtime_tested'] ?? false) && $page['url'] === $hire->settings['url']
            && ! array_diff(['tag_event_count', 'tag_send_count', 'tag_repeat', 'tag_destination', 'tag_consent', 'tag_abandon'], $page['checks']);
        $failed = array_intersect([...self::EVENT_CODES, 'tag_abandon', 'tag_consent', 'tag_duplicates', 'tag_installation', 'gtm_duplicate'], array_column($page['issues'], 'code'));
        $delivery = [
            'destination' => $hire->settings['destination'],
            'event' => $hire->settings['event_name'],
            'url' => $hire->settings['url'],
            'browser' => ($page['runtime_tested'] ?? false) && $failed ? 'failed' : ($tested ? 'passed' : 'unavailable'),
            'retest' => $item->uuid,
            'receipt' => null,
        ];
        $previous = $hire->workItems()->where('id', '<', $item->id)->latest('id')->first();
        if ($previous && self::eligible($hire, $previous) && $hire->customer instanceof Customer) {
            $entry = $previous->events()->where('event', 'destination_receipt')->first();
            if ($entry && self::matches($hire, $entry->evidence ?? [])) {
                $owner = User::find($entry->actor_user_id);
                if ($owner && ! $owner->banned_at && $owner->hasVerifiedEmail() && $owner->isOwnerOf($hire->customer)) {
                    $delivery['receipt'] = $entry->evidence;
                }
            }
        }

        return $delivery;
    }
}
