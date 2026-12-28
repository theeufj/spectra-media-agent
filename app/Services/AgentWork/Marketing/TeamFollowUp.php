<?php

namespace App\Services\AgentWork\Marketing;

use App\Models\AgentHire;
use App\Models\AgentWorkItem;
use App\Models\Customer;
use App\Models\MarketingExecution;
use App\Services\AgentWork\AgentTools;
use App\Services\AgentWork\Connectors\HubSpotPipeline;
use App\Services\AgentWork\Execution\Destinations;
use App\Services\AgentWork\HubSpotAccess;
use App\Services\AgentWork\Outcomes\Proposal;
use App\Services\AgentWork\WorkUnavailable;
use Carbon\CarbonImmutable;

/** Follow-ups have no CRM, CMS or social write capability. */
final class TeamFollowUp
{
    private const TASKS = [
        'crm_lifecycle_manager' => [
            'assign_owners' => 'Recheck unassigned deals against the original HubSpot report. No CRM changes.',
            'plan_follow_up' => 'Recheck open deals without a next activity and prioritise older enquiries. No outreach.',
        ],
        'social_media_manager' => [
            'review_calendar' => 'Recheck proposed dates against the approved Content Studio calendar and flag collisions. No scheduling.',
        ],
        'content_marketing_manager' => [
            'review_article' => 'Check draft title and excerpt lengths, brand phrases and the contact path. No website changes.',
        ],
    ];

    public static function keys(string $role): array
    {
        return array_keys(self::TASKS[$role] ?? []);
    }

    public static function describe(string $role, string $key): ?string
    {
        return self::TASKS[$role][$key] ?? null;
    }

    public function run(AgentHire $hire, AgentWorkItem $item, string $key, array $report, array $automation = []): array
    {
        if ($item->agent_hire_id !== $hire->id || $item->customer_id !== $hire->customer_id || ! self::describe($hire->role, $key)) {
            throw new \LogicException('Mismatched follow-up scope.');
        }
        $metrics = Proposal::metrics($report);
        if ($hire->role === 'crm_lifecycle_manager') {
            $tools = app(AgentTools::class);
            $business = $hire->customer;
            if (! $business instanceof Customer || ! $tools->current($hire, $business) || ! ($grant = $tools->forHire($hire, $business)['hubspot'] ?? null)) {
                throw new WorkUnavailable('access_changed', 'Check HubSpot sharing before repeating this review.');
            }
            $counts = app(HubSpotPipeline::class)->read(app(HubSpotAccess::class)->token($grant), $hire->timezone);
            $owners = $key === 'assign_owners';
            $name = $owners ? 'Unassigned open deals' : 'Deals without a next activity';
            $current = $counts[$owners ? 'unassigned' : 'missing'];
            $evidence = [$name.' · '.($metrics[$name] ?? 'Unknown').' at review, '.$current.' now.', 'Total open now · '.$counts['open']];
            if (! $owners) {
                $evidence[] = 'Created before the last seven days · '.$counts['aged'];
            }

            return ['status' => 'completed', 'summary' => 'Checked the current HubSpot queue. Counts can change as deals open and close.',
                'evidence' => $evidence, 'next_step' => ! $current ? 'Review the next intake of enquiries.'
                    : ($owners ? 'Filter open deals by unknown owner. Check duplicates before assignment.'
                        : 'Filter open deals by unknown next activity. Sort by creation date and check consent and previous contact first.')];
        }

        $evidence = [];
        $review = false;
        foreach ($report['findings'] ?? [] as $finding) {
            $field = $finding['draft_for'] ?? null;
            if (! $field) {
                continue;
            }
            $copy = (string) ($finding['detail'] ?? '');
            $allowed = BrandRules::allows($copy, $automation);
            $review = $review || ! $allowed;
            $brand = $allowed ? '' : ' · Check brand rules';
            if ($key === 'review_article' && in_array($field, ['title', 'excerpt'], true)) {
                $length = mb_strlen($copy);
                $long = $length > ($field === 'title' ? 60 : 160);
                $review = $review || $long;
                $evidence[] = ucfirst($field)." · {$length} characters".($long ? ' · Check for truncation in the preview' : '').$brand;
            }
            if ($key === 'review_calendar' && in_array($field, Destinations::SOCIAL, true)) {
                $day = $finding['suggested_day'] ?? null;
                $start = $day ? CarbonImmutable::parse($day, $hire->timezone)->startOfDay() : null;
                $available = $start && $start->isFuture() && ! MarketingExecution::forCustomer($hire->customer_id)
                    ->whereNotNull('content_post_id')->whereNotNull('approved_at')->where('channel', $field)
                    ->whereIn('status', ['scheduled', 'queued', 'running', 'succeeded'])
                    ->where('publish_at', '>=', $start->utc())->where('publish_at', '<', $start->addDay()->utc())->exists();
                $review = $review || ! $available;
                $evidence[] = str_replace('_', ' ', $field).' · '.($available ? "{$day} is still open" : 'Choose a new date').$brand;
            }
        }
        $article = $key === 'review_article';
        $review = $review || count($evidence) !== ($article ? 2 : count(Destinations::SOCIAL));
        if ($article) {
            $contact = ($metrics['Contact path detected'] ?? null) === 'Yes';
            $review = $review || ! $contact;
            $evidence[] = $contact ? 'Contact path detected in source page.' : 'Verify the contact path manually.';
        }

        return ['status' => $review ? 'needs_input' : 'completed',
            'summary' => $review ? 'Review the draft before proceeding.' : 'Private draft checks complete.',
            'evidence' => $evidence, 'next_step' => $article
                ? 'Review claims and links on the target page before approving any website changes.'
                : 'Check any external calendars and open Content Studio for a separate review.'];
    }
}
