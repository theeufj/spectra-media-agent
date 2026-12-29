<?php

namespace App\Services\AgentWork\Outcomes;

use App\Models\AgentHire;
use App\Models\AgentWorkItem;
use App\Services\AgentWork\ClarityExport;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;

/** Project the latest authorised observations and the owner's decisions into the next review. */
final readonly class ActionPlan
{
    private const DECISIONS = [
        'proposed' => ['approve' => 'approved', 'dismiss' => 'dismissed'],
        'approved' => ['implement' => 'implemented', 'dismiss' => 'dismissed'],
        'implemented' => ['confirm' => 'closed', 'no_improvement' => 'closed'],
        'closed' => ['reopen' => 'proposed'],
        'dismissed' => ['reopen' => 'proposed'],
    ];

    public function __construct(
        private PerformanceInvestigations $performance,
        private MonitoringInvestigations $monitoring,
    ) {}

    public static function hasMissingImports(array $report): bool
    {
        return array_any(array_column($report['findings'] ?? [], 'title'), static fn ($title) => is_string($title)
            && (str_starts_with($title, 'Could not read ') || str_starts_with($title, 'Import deferred') || $title === 'Missing source days'));
    }

    public function build(AgentHire $hire, AgentWorkItem $item, array $report, ?array $previous, array $memory): array
    {
        $time = $item->getAttribute('finished_at') ?? throw new \LogicException('A plan needs a completed check.');
        $metrics = Proposal::metrics($report);
        $proposals = match ($hire->role) {
            'conversion_manager', 'reporting_analyst', 'ad_creative_producer' => $this->performance->investigate($hire->role, $report, $previous),
            'seo_auditor', 'tag_manager', 'competitor_analyst', 'paid_media_manager' => $this->monitoring->investigate($hire->role, $report, $previous),
            'crm_lifecycle_manager', 'social_media_manager', 'content_marketing_manager' => TeamInvestigations::investigate($hire->role, $metrics),
            default => [],
        };
        if ($revenue = TeamInvestigations::attribution($hire->role, $metrics, array_column($report['findings'] ?? [], 'title'))) {
            $proposals[] = $revenue;
        }
        $partial = self::hasMissingImports($report);
        if ($partial) {
            $limited = in_array(ClarityExport::DEFERRED, array_column($report['findings'], 'title'), true);
            array_unshift($proposals, new Proposal(
                'check_access', 'Restore missing evidence', 'At least one connected source did not return data.',
                $limited ? 'Wait for the Clarity retry time in the report. Review any other missing sources and repeat the check before making a decision.'
                    : 'Review the source warning, check access and repeat the report before making a decision.',
                'Avoid interpreting missing data as a fall in performance.', 'high', 1, effort: 'low'
            ));
        }

        $actions = [];
        $prior = array_column($memory, null, 'key');
        $creativeResult = $prior['test_headlines']['outcome'] ?? null;
        foreach ($proposals as $proposal) {
            $key = $proposal->key;
            // Every draft needs its own claim check, regardless of the previous review.
            $old = $key === 'review_draft' ? null : ($prior[$key] ?? null);
            if ($old && $old['status'] === 'closed' && ($old['cleared'] ?? false)) {
                $old = null; // A recurrence after a clean check is a new issue.
            }
            unset($prior[$key]);
            $action = (array) $proposal + [
                'focused' => false, 'status' => 'proposed', 'baseline' => null, 'current' => null, 'outcome' => null,
                'due_at' => $time->addDays($proposal->priority === 1 ? 1 : 7)->toIso8601ZuluString(),
            ];
            if ($key === 'review_draft') {
                $action['action'] = match ($creativeResult) {
                    'no_improvement' => 'The owner reported no improvement in the previous headline test. Check the audience and landing page match before repeating that test. ',
                    'confirmed' => 'The owner reported an improvement. Compare this draft with the tested variant and preserve a control. ',
                    default => '',
                }.$action['action'];
            }
            if ($old) {
                // Never silently change what an owner agreed to. Refresh observations only.
                if (in_array($old['status'], ['dismissed', 'closed'], true)) {
                    $actions[] = $old;

                    continue;
                }
                if ($old['status'] !== 'proposed') {
                    $action = $old;
                    $action['evidence'] = $proposal->evidence;
                } else {
                    $action['focused'] = $old['focused'];
                    $action['due_at'] = min($old['due_at'], $action['due_at']);
                }
            }
            $action['observations'] = ($old['observations'] ?? 0) + 1;
            $action['last_seen'] = $time->toIso8601ZuluString();
            $actions[] = $action;
        }

        // Fresh GA4 data supersedes the previous onboarding suggestion even if
        // another source failed. Missing or empty sequences cannot replace it.
        $measuredOnboarding = $partial && $hire->role === 'conversion_manager'
            && ($metrics['GA4 funnel'] ?? null) === 'onboarding'
            && (PerformanceInvestigations::funnelCounts($metrics)['invitation_accepted'] ?? 0) > 0;

        // Disappearing from a report is never proof of a fix. Keep commitments
        // even when the issue no longer fires, including on a partial read.
        foreach ($prior as $action) {
            if ($action['status'] === 'closed' && ! $partial && (! $action['metric']
                || Proposal::number($metrics[$action['metric']] ?? null) !== null)) {
                $action['cleared'] = true;
            }
            $superseded = $measuredOnboarding && (($action['metric'] ?? null) === 'GA4 funnel completion'
                || in_array($action['key'], ['verify_onboarding', 'monitor_onboarding'], true));
            if ($action['status'] !== 'proposed' || $action['focused'] || ($partial && ! $superseded)) {
                $actions[] = $action;
            }
        }
        $measurements = new OutcomeMeasurement($hire, $item, $metrics, $report, $partial);
        foreach ($actions as &$row) {
            $measurements->update($row);
            if ($row['outcome'] === 'worsened') {
                $row['due_at'] = min($row['due_at'], $time->addDay()->toIso8601ZuluString());
            }
        }
        unset($row);

        return self::rank($actions);
    }

    public static function decide(array $actions, string $key, string $decision): array
    {
        foreach ($actions as $i => $row) {
            if ($row['key'] !== $key) {
                continue;
            }
            if (in_array($decision, ['focus', 'unfocus'], true) && in_array($decision, self::choices($row), true)) {
                foreach ($actions as $position => $step) {
                    $actions[$position]['focused'] = $position === $i && $decision === 'focus';
                }

                return self::rank($actions);
            }
            $status = self::DECISIONS[$row['status']][$decision] ?? null;
            if (! $status) {
                break;
            }
            $now = CarbonImmutable::now();
            $row['status'] = $status;
            if (in_array($status, ['dismissed', 'closed'], true)) {
                $row['focused'] = false;
            }
            $row['due_at'] = in_array($status, ['closed', 'dismissed'], true) ? null : $now->addWeek()->toIso8601ZuluString();
            if ($decision === 'implement') {
                $row['implemented_at'] = $now->toIso8601ZuluString();
                $row['baseline'] = $row['current'];
                $row['manual'] = $row['manual'] || $row['baseline'] === null;
                $row['current'] = null;
                $row['outcome'] = 'awaiting_data';
            } elseif ($decision === 'reopen') {
                unset($row['implemented_at'], $row['cleared']);
                $row['baseline'] = $row['outcome'] = null;
                $row['current'] = $row['latest_reading'];
            } elseif ($status === 'closed') {
                $row['outcome'] = $decision === 'confirm' ? 'confirmed' : 'no_improvement';
            }
            $actions[$i] = $row;

            return self::rank($actions);
        }
        throw ValidationException::withMessages(['decision' => 'This step has changed. Review the latest plan.']);
    }

    public static function choices(array $row): array
    {
        $choices = array_keys(self::DECISIONS[$row['status']]);
        if (! in_array($row['status'], ['dismissed', 'closed'], true)) {
            $choices[] = $row['focused'] ? 'unfocus' : 'focus';
        }

        return $choices;
    }

    private static function rank(array $rows): array
    {
        $order = static fn (array $row) => [
            in_array($row['status'], ['closed', 'dismissed'], true),
            ! $row['focused'], $row['outcome'] !== 'worsened', $row['priority'], $row['due_at'], -$row['observations'],
        ];
        usort($rows, static fn ($a, $b) => $order($a) <=> $order($b));

        return $rows;
    }
}
