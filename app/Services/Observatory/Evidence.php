<?php

namespace App\Services\Observatory;

/** Only decision facts. No exception prose, headers, prompts, request bodies or model completions. */
final class Evidence
{
    private const FIELDS = [
        'historical', 'outstanding', 'ad_strength', 'review_run', 'reviewer_score', 'attempts', 'fallback_reason',
        'single_page_verified', 'eligible_callouts', 'eligible_snippets', 'proposed_callouts', 'proposed_snippets',
        'existing_headlines', 'existing_descriptions', 'proposed_headlines', 'proposed_descriptions',
        'blocker_counts', 'key', 'accounts', 'summary', 'total', 'blocked', 'stalled', 'serving', 'never_launched',
        'by_resource', 'coverage', 'reporting_lag_possible', 'granularity', 'time_zone', 'from', 'until', 'improvement', 'days', 'ctr', 'cpc_micros', 'conversion_value', 'spend_micros',
        'submitted', 'budget_cents', 'criterion', 'cpc', 'modifier', 'role', 'network', 'target_search_network', 'target_content_network',
        'test_id', 'lift_pct', 'warning_count', 'skipped', 'resource_ids', 'resources', 'verified_platform_status',
        'agent', 'action', 'agent_type', 'origin', 'reason', 'status', 'stage', 'provider', 'platform', 'operation', 'event',
        'resource', 'resource_id', 'strategy_id', 'campaign_id', 'action_id', 'recommendation_id', 'issue_code', 'code',
        'before', 'after', 'expected', 'observed', 'target', 'actual', 'result', 'outcome', 'source', 'checked_at',
        'attempt', 'duration_ms', 'actions_taken', 'warnings', 'errors', 'blocked_reason', 'delivery_status', 'reach_status',
        'measurement', 'impressions', 'clicks', 'conversions', 'cost_micros', 'complete_hours', 'hours', 'required_hours',
        'keyword_trial', 'keyword_performance', 'performance', 'started_at', 'created', 'rolled_back', 'verified_at',
        'names', 'terms', 'selected', 'themes', 'forecasted', 'added_keywords', 'added_count', 'theme', 'match_type',
        'baseline_clicks', 'projected_clicks', 'period_days', 'improved', 'bid_micros', 'verified_limits',
        'cpc_ceiling_micros', 'total_budget_micros', 'actual_cpc_ceiling_micros', 'currency_code', 'budget_micros',
        'campaign_budget', 'budget', 'quantity', 'count', 'selected_count', 'candidate_count', 'error_count',
        'selection_reason', 'max_cpc_micros', 'verification', 'value', 'keyword', 'keywords', 'ad_group_resource',
        'cost_protection', 'search_term_review', 'eligibility', 'error_type', 'timeout', 'trigger', 'model', 'service',
        'task_type', 'input_tokens', 'output_tokens', 'cost', 'receipt_id', 'trial_id', 'queue_id', 'job',
        'requested', 'readback', 'enabled', 'verified', 'recovered', 'pending', 'action_type', 'metric', 'comparison',
        'prompt_version', 'model_version', 'forecast', 'basis', 'gate', 'decision', 'condition', 'threshold',
        'selected_action', 'sample_size', 'score', 'category', 'confidence', 'severity', 'finding_type', 'issue',
    ];

    public static function safe(array $facts, int $depth = 0, bool $keyword = false): array
    {
        if ($depth >= 5) {
            return [];
        }
        $out = [];
        foreach (array_slice($facts, 0, 50, true) as $key => $value) {
            if (! is_int($key) && ! in_array($key, self::FIELDS, true) && ! ($keyword && $key === 'text')) {
                continue;
            }
            if (is_array($value)) {
                $value = self::safe($value, $depth + 1, $key === 'added_keywords' || ($keyword && is_int($key)));
                if ($value === []) {
                    continue;
                }
            } elseif (is_string($value)) {
                if (! self::publicValue($value)) {
                    continue;
                }
            } elseif (! is_numeric($value) && ! is_bool($value)) {
                continue;
            }
            $out[$key] = $value;
        }

        return $out;
    }

    private static function publicValue(string $value): bool
    {
        return strlen($value) <= 175
            && ! preg_match('/(?:@|:\/\/|[?&=]|\b(?:bearer|password|secret|token|cookie|authorization|private[ _-]?key|api[ _-]?key)\b|AIza|sk[-_]|ya29\.|eyJ[A-Za-z0-9_-]{12}|[a-z0-9]{40})/i', $value)
            && preg_match('/^[\pL\pN _~.,+\-:\/()$%\x27]+$/uD', $value);
    }

    public static function code(mixed $code): ?string
    {
        return is_string($code) && preg_match('/^[a-zA-Z][a-zA-Z0-9_.-]{0,96}$/D', $code) && self::publicValue($code) ? $code : null;
    }
}
