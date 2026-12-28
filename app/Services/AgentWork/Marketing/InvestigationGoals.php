<?php

namespace App\Services\AgentWork\Marketing;

use App\Services\AgentWork\AgentCatalogue;

/** Each question has a bounded team. No client-supplied actions, URLs or tools. */
final readonly class InvestigationGoals
{
    private const TASKS = [
        'conversion_manager' => 'Trace funnel losses and reconcile confirmed conversions with website events.',
        'tag_manager' => 'Check whether the expected tags load and flag duplicate installations.',
        'reporting_analyst' => 'Check traffic against recorded outcomes and identify gaps in coverage.',
        'paid_media_manager' => 'Review delivery and spend before attributing results to ads.',
        'seo_auditor' => 'Check whether search visibility or landing page issues limit discovery.',
        'competitor_analyst' => 'Compare the offer and call to action with the selected competitor.',
        'ad_creative_producer' => 'Draft alternatives from the approved brief for a controlled test.',
        'crm_lifecycle_manager' => 'Check the sales pipeline, missed follow-ups and confirmed revenue.',
        'social_media_manager' => 'Identify calendar gaps and prepare private social drafts.',
        'content_marketing_manager' => 'Plan editorial work and draft website improvements.',
    ];

    private const QUESTIONS = [
        'overview' => [
            'What should we work on first?',
            'Review the whole team and prioritise the issues that affect more than one agent.',
            null,
        ],
        'conversion' => [
            'Why aren’t visitors converting?',
            'Check measurement, funnel drop-offs and traffic before treating missing events as lost sales.',
            ['conversion_manager', 'tag_manager', 'reporting_analyst', 'paid_media_manager', 'crm_lifecycle_manager'],
        ],
        'acquisition' => [
            'Which channels are bringing results?',
            'Compare paid and organic visibility with traffic and confirmed outcomes.',
            ['reporting_analyst', 'paid_media_manager', 'conversion_manager', 'seo_auditor', 'crm_lifecycle_manager'],
        ],
        'visibility' => [
            'How can customers find us?',
            'Review search visibility, positioning and traffic together.',
            ['seo_auditor', 'competitor_analyst', 'reporting_analyst', 'content_marketing_manager'],
        ],
        'creative' => [
            'Which message should we test?',
            'Check the offer against competitor messaging and campaign evidence, then review draft variants.',
            ['ad_creative_producer', 'competitor_analyst', 'paid_media_manager', 'conversion_manager', 'social_media_manager', 'content_marketing_manager'],
        ],
    ];

    public function __construct(private AgentCatalogue $catalogue) {}

    public static function keys(): array
    {
        return array_keys(self::QUESTIONS);
    }

    public static function label(string $goal): string
    {
        return self::QUESTIONS[$goal][0];
    }

    public static function roles(string $goal): array
    {
        return self::QUESTIONS[$goal][2] ?? array_keys(self::TASKS);
    }

    /** Preserve the original questions for existing workspaces and scoped AI connections. */
    public static function teamRoles(string $goal, array $roster): array
    {
        $optional = ['crm_lifecycle_manager', 'social_media_manager', 'content_marketing_manager'];

        return array_values(array_filter(self::roles($goal),
            fn (string $role) => ! in_array($role, $optional, true) || isset($roster[$role])));
    }

    public static function task(string $role): string
    {
        return self::TASKS[$role];
    }

    public function specialist(string $role): array
    {
        return ['role' => $role, 'name' => $this->catalogue->name($role), 'task' => self::task($role)];
    }

    public function preview(string $goal, array $roster): array
    {
        $specialists = $team = [];
        foreach (self::teamRoles($goal, $roster) as $role) {
            $available = isset($roster[$role]['work']);
            $specialists[] = $this->specialist($role) + ['available' => $available];
            if ($available) {
                $hire = $roster[$role]['hire'];
                $team[] = $hire->uuid.':'.$hire->scope_version;
            }
        }

        return ['key' => $goal, 'label' => self::label($goal), 'description' => self::QUESTIONS[$goal][1],
            'specialists' => $specialists, 'team' => $team];
    }

    /** Suggest a team from active work, without scheduling a job or sharing a report. */
    public function suggest(array $agents, array $roster, int $minimumTeam = 2): ?array
    {
        $signals = [];
        foreach ($agents as $agent) {
            $role = $agent['role'];
            if (! isset($roster[$role]['work']) || $roster[$role]['hire']->uuid !== $agent['uuid']
                || ! $agent['plan'] || $agent['plan']['stale']) {
                continue;
            }
            foreach ($agent['plan']['actions'] as $action) {
                if (in_array($action['status'], ['closed', 'dismissed'], true)) {
                    continue;
                }
                $goal = match (true) {
                    $action['key'] === 'traffic_without_lift' => 'conversion',
                    $role === 'paid_media_manager', $role === 'reporting_analyst' => 'acquisition',
                    $role === 'conversion_manager', $role === 'tag_manager', $role === 'crm_lifecycle_manager' => 'conversion',
                    $role === 'seo_auditor', $role === 'competitor_analyst', $role === 'content_marketing_manager' => 'visibility',
                    default => 'creative',
                };
                if (count($this->preview($goal, $roster)['team']) < $minimumTeam) {
                    continue;
                }
                $signals[] = [
                    'order' => [! $action['focused'], $action['outcome'] !== 'worsened', $action['priority'], $action['due_at']],
                    'goal' => $goal, 'reason' => $this->catalogue->name($role).' · '.$action['title'],
                ];
            }
        }
        if (! $signals) {
            return null;
        }
        usort($signals, static fn ($a, $b) => $a['order'] <=> $b['order']);

        return ['goal' => $signals[0]['goal'], 'reason' => $signals[0]['reason']];
    }
}
