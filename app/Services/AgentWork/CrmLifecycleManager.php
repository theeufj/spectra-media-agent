<?php

namespace App\Services\AgentWork;

use App\Models\AgentHire;
use App\Models\AgentWorkItem;
use App\Services\AgentWork\Knowledge\ReportKnowledge;
use App\Services\AgentWork\Pages\PublicPage;
use Illuminate\Support\Facades\Validator;

final class CrmLifecycleManager implements RunnableAgent
{
    public function actions(): array
    {
        return ['review_pipeline'];
    }

    public function settings(array $input): array
    {
        return Validator::make($input, ['url' => PublicPage::rules()])->validate();
    }

    public function target(array $settings): string
    {
        return $settings['url'];
    }

    public function run(AgentHire $hire, AgentWorkItem $item): array
    {
        // ToolReport injects ephemeral, permission-checked aggregates into a copy of the hire.
        $counts = $hire->settings['pipeline_snapshot'] ?? null;
        $ledger = $hire->settings['ledger_snapshot'] ?? null;
        if (! $counts && ! $ledger) {
            throw new WorkUnavailable('missing_pipeline', 'Share HubSpot or a business feed for sales or website enquiries and refresh.');
        }
        $metrics = $findings = [];
        $summary = 'Use the approved business feeds to trace enquiries and completed sales.';
        if ($counts) {
            foreach (['open' => 'Open deals', 'unassigned' => 'Unassigned open deals', 'missing' => 'Deals without a next activity',
                'aged' => 'Open over seven days without a next activity'] as $key => $label) {
                $metrics[] = ['label' => $label, 'value' => (string) $counts[$key]];
            }
            $summary = "Of {$counts['open']} open HubSpot deals, {$counts['missing']} have no next activity recorded. Groups can overlap. A missing entry does not prove nobody followed up.";
            if ($counts['unassigned']) {
                $findings[] = ['title' => 'Assign an owner first', 'severity' => 'warning',
                    'detail' => "{$counts['unassigned']} open deals have no assigned owner.",
                    'recommendation' => 'Check for duplicate deals first. If HubSpot changes are enabled, open Live actions and review the proposed owner for each unassigned deal. Otherwise assign the owner in HubSpot.'];
            }
            if ($counts['missing']) {
                $findings[] = ['title' => 'Prioritise deals without a next activity', 'severity' => 'warning',
                    'detail' => "{$counts['aged']} of the {$counts['missing']} open deals with no next activity were created before the start of the past seven days.",
                    'recommendation' => 'Check the oldest deals first. Review the last conversation and consent. If enabled, approve an internal follow-up task in Live actions. Otherwise record the next step in HubSpot.'];
                $findings[] = ['title' => 'Private follow-up draft', 'severity' => 'info',
                    'detail' => 'For a verified enquiry only. Check the offer, channel permission and opt-out status before use.',
                    'recommendation' => 'Thanks for your enquiry. Is there a question we can answer before you decide? If the timing has changed, let us know and we’ll close the enquiry.'];
            } else {
                $findings[] = ['title' => 'Next activity coverage', 'severity' => 'info',
                    'detail' => $counts['open'] ? 'All open deals have a recorded next activity.' : 'HubSpot reported no open deals.',
                    'recommendation' => 'Compare new enquiries with deals created before assuming every enquiry reached the pipeline.'];
            }
        }
        if ($ledger) {
            $summary .= ' '.$ledger['summary'];
            array_push($metrics, ...$ledger['metrics']);
            array_push($findings, ...$ledger['findings']);
        }

        return app(ReportKnowledge::class)->apply($hire, ['title' => 'Sales pipeline and follow-up review'] + compact('summary', 'metrics', 'findings'));
    }
}
