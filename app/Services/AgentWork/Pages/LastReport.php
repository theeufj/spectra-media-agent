<?php

namespace App\Services\AgentWork\Pages;

use App\Models\AgentHire;
use App\Models\AgentWorkItem;

/** Only compare evidence for the same business, hire, settings and approved target. */
final class LastReport
{
    public static function before(AgentHire $hire, AgentWorkItem $item): array
    {
        $last = $hire->workItems()->forCustomer($hire->customer_id)
            ->where('scope_version', $item->scope_version)
            ->where('target', $item->target)->where('status', 'completed')
            ->where('id', '!=', $item->id)
            ->orderByDesc('finished_at')->orderByDesc('id')->first();

        return $last?->events()->where('event', 'completed')->latest('id')->first()->evidence ?? [];
    }
}
