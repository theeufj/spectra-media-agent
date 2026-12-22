<?php

namespace App\Services\AgentWork\Pages;

use App\Models\AgentHire;
use App\Models\AgentWorkItem;
use App\Services\AgentWork\AgentWork;
use App\Services\AgentWork\WorkUnavailable;
use Illuminate\Support\Facades\Cache;

final class TagChange
{
    public function execute(AgentHire $hire, AgentWorkItem $item, AgentWork $work): void
    {
        $plan = $item->change_plan;
        if (! $plan || ! $item->approved_by || $plan['container_id'] !== $hire->settings['container_id']) {
            throw new WorkUnavailable('gtm_approval', 'Request a fresh review of the assigned container.');
        }
        $lock = Cache::lock('agent-gtm:'.$plan['container_id'], 120);
        if (! $lock->get()) {
            throw new WorkUnavailable('gtm_busy', 'This container is already being updated. Check its live version before requesting another change.');
        }
        try {
            $authorize = static fn () => $work->checkChange($item);
            $authorize();
            $result = app(ManagedTags::class)->apply($hire, $plan, $authorize);
            $saved = $work->complete($item, static function (AgentWorkItem $locked) use ($result, $plan) {
                $locked->record('gtm_verified', null, ['digest' => $plan['digest'], 'version' => $result['version']]);
                $locked->change_plan = $result['proposal'] ?? null;

                return [
                    'title' => $plan['title'], 'summary' => $result['summary'],
                    'metrics' => [
                        ['label' => 'Previous version', 'value' => (string) $plan['version']],
                        ['label' => 'Verified live version', 'value' => (string) $result['version']],
                    ],
                    'findings' => [[
                        'severity' => 'info', 'title' => 'Container change verified',
                        'detail' => $plan['after'],
                        'recommendation' => 'Review the next inspection for event behaviour. Publishing a version does not prove event delivery.',
                    ]],
                ];
            });
            if (! $saved) {
                $item->record('gtm_review_required', null, ['version' => $result['version']]);
                report(new \RuntimeException('Agent permissions changed after GTM publication. Verify work '.$item->uuid.'.'));
            }
        } finally {
            $lock->release();
        }
    }
}
