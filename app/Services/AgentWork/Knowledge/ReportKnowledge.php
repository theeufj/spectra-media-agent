<?php

namespace App\Services\AgentWork\Knowledge;

use App\Models\AgentHire;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Crypt;

/**
 * Reporting roles use the same library as Creative Studio. Only fixed
 * search terms may go to an embedding provider. Analyse observed data locally.
 */
final readonly class ReportKnowledge
{
    private const TASKS = [
        'social_media_manager' => 'Social post captions audience tone brand products positioning exclusions Facebook Instagram Google Business Profile',
        'content_marketing_manager' => 'Editorial article page headline excerpt newsletter audience positioning products brand terms exclusions',
        'crm_lifecycle_manager' => 'HubSpot pipeline customer stages lead follow up consent audience exclusions offers products terms brand bookings sales deals',
        'seo_auditor' => 'SEO page title heading search description primary services products audience brand positioning keywords locations',
        'competitor_analyst' => 'Competitor positioning differentiators customers audience products services offer headline benefits messaging',
        'tag_manager' => 'GTM GA4 GT AW Google Analytics Ads container tag manager consent tracking measurement dataLayer events trigger confirmation purchase booking lead',
        'conversion_manager' => 'Conversion tracking events provider website booking bookings offline phone confirmation duplicates missing purchase cancellation refunds leads consent GA4 HubSpot',
        'reporting_analyst' => 'Weekly performance goals targets conversions revenue clicks spend attribution measurement GA4 key events HubSpot deals bookings leads',
        'paid_media_manager' => 'Paid media weekly budget spend pacing conversions cost advertising audiences audience exclusions exclude locations regions products targeting campaigns leads sales',
    ];

    // Only search material that a check for this role can actually use.
    private const TOPICS = [
        'social_media_manager' => ['profile', 'brand', 'products', 'audience', 'positioning', 'policy'],
        'content_marketing_manager' => ['profile', 'brand', 'products', 'audience', 'positioning', 'policy'],
        'crm_lifecycle_manager' => ['profile', 'brand', 'products', 'audience', 'policy', 'measurement'],
        'seo_auditor' => ['profile', 'brand', 'products', 'audience', 'positioning', 'policy'],
        'competitor_analyst' => ['profile', 'brand', 'products', 'audience', 'positioning', 'policy'],
        'tag_manager' => ['profile', 'measurement', 'policy'],
        'conversion_manager' => ['profile', 'measurement', 'policy', 'targets', 'products'],
        'reporting_analyst' => ['profile', 'measurement', 'policy', 'targets'],
        'paid_media_manager' => ['profile', 'audience', 'policy', 'products', 'targets', 'measurement'],
    ];

    private const PRIVATE_FIELDS = ['knowledge_guidance', 'knowledge_sources', 'knowledge_warning'];

    public function __construct(
        private BusinessKnowledge $knowledge,
        private PerformanceTargets $targets,
        private ReportAdvice $advice,
    ) {}

    /**
     * Run after the normal checks so a shared source can never change measured
     * facts, authorise a write, expand a crawl or replace a missing tool grant.
     */
    public function apply(AgentHire $hire, array $report, array $observations = []): array
    {
        $role = $hire->role;
        if (empty($hire->settings['invited']) || ! isset(self::TASKS[$role])) {
            return $report;
        }

        $local = array_merge(array_values($observations['own'] ?? []), array_values($observations['rival'] ?? []),
            $observations['scripts'] ?? []);
        $context = $this->knowledge->forReport($hire, self::TASKS[$role], self::TOPICS[$role], implode(' ', $local));
        $results = $context['results'];
        if ($context['warning']) {
            $report['knowledge_warning'] = $context['warning'];
        }
        if (! $results) {
            return $report;
        }

        // Never choose a numerical target if we might have omitted a competing note.
        $guidance = $context['notesOmitted'] ? [] : $this->targets->compare($role, $report, $results);
        $used = array_merge(...array_column($guidance, 'indexes'));
        $other = array_diff_key($results, array_flip($used));
        array_push($guidance, ...$this->advice->forReport($role, $report, $observations, $other));

        // Store no original excerpts or titles. Even derived guidance (e.g. a
        // numerical target) is private and must be authorised again on display.
        if ($guidance) {
            $positions = [];
            foreach ($guidance as $i => $row) {
                foreach ($row['indexes'] as $j => $index) {
                    $positions[$index] ??= count($positions);
                    $guidance[$i]['indexes'][$j] = $positions[$index];
                }
            }
            $report['knowledge_sources'] = array_map(
                static fn ($index) => BusinessKnowledge::citation($results[$index]), array_keys($positions)
            );
            $report['knowledge_guidance'] = Crypt::encryptString(json_encode($guidance, JSON_THROW_ON_ERROR));
        }

        return $report;
    }

    public static function publicReport(array $report): array
    {
        return Arr::except($report, self::PRIVATE_FIELDS);
    }

    /** Hide an entire recommendation if even one of its sources is no longer shared. */
    public static function present(array $report, ?Collection $titles): array
    {
        $public = self::publicReport($report);
        if ($titles === null || (! isset($report['knowledge_guidance']) && ! isset($report['knowledge_warning']))) {
            return $public;
        }
        $warning = $report['knowledge_warning'] ?? null;
        $guidance = [];
        if (isset($report['knowledge_guidance'])) {
            try {
                $rows = json_decode(Crypt::decryptString($report['knowledge_guidance']), true, flags: JSON_THROW_ON_ERROR);
            } catch (DecryptException|\JsonException) {
                return $public;
            }
            foreach ($rows as $row) {
                $references = Arr::only($report['knowledge_sources'], $row['indexes']);
                $sources = BusinessKnowledge::present($references, $titles);
                if ($sources && count($sources) === count($row['indexes'])) {
                    $guidance[] = Arr::except($row, 'indexes') + ['sources' => $sources];
                }
            }
        }
        if ($warning || $guidance) {
            $public['knowledge'] = compact('guidance', 'warning');
        }

        return $public;
    }
}
