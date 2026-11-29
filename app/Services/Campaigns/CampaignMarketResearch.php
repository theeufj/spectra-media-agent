<?php

namespace App\Services\Campaigns;

use App\Models\Campaign;
use App\Models\Customer;
use App\Models\Strategy;
use App\Services\GoogleAds\CommonServices\ReadGoogleMarketContext;
use App\Services\GoogleAds\InitialSearchBidPlanner;

/** Automatic proposals only. Research never authorizes or changes spend, targeting or platform objects. */
class CampaignMarketResearch
{
    // Unapproved quotes must be rerun when optimizer semantics change. This
    // version deliberately does not enter durable customer approval hashes.
    private const RESEARCH_VERSION = 11;

    private const MAX_PORTFOLIO_KEYWORDS = 75;

    public const APPROVAL_ACCOUNT_FIELDS = ['google_ads_customer_id', 'google_ads_link_status', 'facebook_ads_account_id',
        'microsoft_ads_customer_id', 'microsoft_ads_account_id', 'linkedin_ads_account_id'];

    public function fingerprint(Campaign $campaign, ?int $requestedDailyBudgetMicros = null): string
    {
        return hash('sha256', json_encode([self::RESEARCH_VERSION, $this->inputFingerprint($campaign, true), $requestedDailyBudgetMicros], JSON_THROW_ON_ERROR));
    }

    public function approvalFingerprint(Campaign $campaign, array $approvedAccounts = []): string
    {
        return $this->inputFingerprint($campaign, false, $approvedAccounts);
    }

    public function research(Campaign $campaign, ?int $requestedDailyBudgetMicros = null): array
    {
        $campaign = $this->current($campaign);
        $fingerprint = $this->fingerprint($campaign, $requestedDailyBudgetMicros);
        $strategies = $campaign->strategies->sortBy('id')->values();
        $hasDrafts = $strategies->contains(fn (Strategy $strategy) => ! $this->hasFootprint($campaign, $strategy));
        $account = [];
        $accountIssue = null;
        if ($campaign->customer?->cleanGoogleCustomerId()) {
            try {
                $account = $this->accountContext($campaign->customer);
            } catch (\Throwable $e) {
                report($e);
                $accountIssue = 'The customer account currency and timezone could not be verified.';
            }
        } else {
            $accountIssue = 'Account-scoped pricing and reach research is waiting for a real customer Google Ads account.';
        }
        $missing = $strategies->filter(fn (Strategy $strategy) => CampaignSpendGuardrails::moneyToMicros($strategy->daily_budget) <= 0);
        $remaining = max(0, CampaignSpendGuardrails::moneyToMicros($campaign->daily_budget)
            - $strategies->sum(fn (Strategy $strategy) => CampaignSpendGuardrails::moneyToMicros($strategy->daily_budget)));
        // A missing draft allocation is a proposal, divided by the same cents
        // primitive as strategy normalization; existing allocations are untouched.
        $shares = $missing->isEmpty() ? [] : CampaignBudgetService::split(intdiv($remaining, 10_000), array_fill_keys($missing->modelKeys(), 1));
        $requestedAllocations = [];
        $requestedIssue = null;
        $only = $strategies->first();
        $existingSearchQuote = $requestedDailyBudgetMicros !== null && $strategies->count() === 1
            && $only instanceof Strategy && $this->isGoogleSearch($only) && $this->hasFootprint($campaign, $only);
        if ($requestedDailyBudgetMicros !== null) {
            $protected = $strategies->filter(fn (Strategy $strategy) => $strategy->hasDeploymentFootprint() || $this->hasFootprint($campaign, $strategy));
            $protectedTotal = $protected->sum(fn (Strategy $strategy) => CampaignSpendGuardrails::moneyToMicros($strategy->daily_budget));
            if ($requestedDailyBudgetMicros < 5_000_000 || $requestedDailyBudgetMicros > 10_000_000_000 || $requestedDailyBudgetMicros % 10_000 !== 0
                || (! $existingSearchQuote && ($protected->contains(fn (Strategy $strategy) => CampaignSpendGuardrails::moneyToMicros($strategy->daily_budget) <= 0)
                    || $requestedDailyBudgetMicros < $protectedTotal))) {
                $requestedIssue = 'The requested daily budget does not fit the supported range and existing platform allocations.';
            } elseif ($existingSearchQuote) {
                // A single existing Search campaign can be modelled at a
                // hypothetical amount. Its real allocation is never rewritten
                // or made approvable by this research-only projection.
                $requestedAllocations['strategy:'.$only->id] = intdiv($requestedDailyBudgetMicros, 10_000);
            } elseif (! $hasDrafts && $strategies->count() > 1 && $requestedDailyBudgetMicros !== $protectedTotal) {
                $requestedIssue = 'A custom total for multiple existing placements needs per-placement allocations. Existing budgets were retained; no combined traffic forecast was produced.';
            } else {
                $drafts = $strategies->reject(fn (Strategy $strategy) => $strategy->hasDeploymentFootprint() || $this->hasFootprint($campaign, $strategy));
                $weights = $drafts->mapWithKeys(fn (Strategy $strategy) => ['strategy:'.$strategy->id => max(1, intdiv(CampaignSpendGuardrails::moneyToMicros($strategy->daily_budget), 10_000))])->all();
                $requestedAllocations = $weights === [] ? [] : CampaignBudgetService::split(intdiv($requestedDailyBudgetMicros - $protectedTotal, 10_000), $weights);
            }
        }
        $results = [];
        foreach ($strategies as $strategy) {
            $budget = CampaignSpendGuardrails::moneyToMicros($strategy->daily_budget) ?: (($shares[$strategy->id] ?? 0) * 10_000);
            if ($requestedDailyBudgetMicros !== null && ($existingSearchQuote || (! $strategy->hasDeploymentFootprint() && ! $this->hasFootprint($campaign, $strategy)))) {
                $budget = ($requestedAllocations['strategy:'.$strategy->id] ?? 0) * 10_000;
            }
            $row = ['strategy_id' => $strategy->id, 'platform' => $strategy->platform,
                'channel' => $strategy->campaign_type, 'status' => 'needs_review',
                'current_budget_micros' => CampaignSpendGuardrails::moneyToMicros($strategy->daily_budget) ?: null,
                'current_cpc_bid_micros' => null, 'budget_micros' => $budget ?: null, 'cpc_bid_micros' => null,
                'current_bidding_strategy' => $strategy->bidding_strategy['name'] ?? null, 'bidding_strategy' => null,
                'current_keywords' => [], 'proposed_keywords' => [], 'forecast' => null,
                'currency_code' => $account['currency_code'] ?? $campaign->customer?->currency_code,
                'time_zone' => $account['time_zone'] ?? null, 'forecast_period' => null,
                'caveats' => [], 'reasons' => [], 'evidence' => ['account' => $account], 'activation_ready' => false, 'auto_repair_safe' => false];
            try {
                if ($strategy->campaign_type === 'performance_max' && preg_match('/google|adwords/i', $strategy->platform)
                    && ! $this->hasFootprint($campaign, $strategy)) {
                    $row = $this->performanceMaxProposal($campaign, $strategy, $row, $accountIssue ?: $requestedIssue);
                    $results[] = $row;

                    continue;
                }
                $inputIssue = null;
                try {
                    $inputs = $this->inputs($campaign, $strategy);
                } catch (\Throwable $e) {
                    $inputs = ['keywords' => []];
                    $inputIssue = $e->getMessage();
                }
                $selected = $this->keywords($inputs['keywords'] ?? []);
                $row['current_keywords'] = $row['proposed_keywords'] = $selected;
                $context = [...$account, ...array_diff_key($inputs, ['keywords' => true]),
                    ...$this->discoveryLimits($campaign, $strategy, $selected, $budget)];
                $business = $this->businessResearch($campaign, $strategy, $context, $selected);
                $row['evidence']['business_research'] = $business;
                $row['evidence']['input_context'] = $context;
                $platformProposal = $requestedIssue || ($hasDrafts && $this->hasFootprint($campaign, $strategy))
                    ? null : $this->platformProposal($campaign, $strategy, $business, $context);
                if ($hasDrafts && $this->hasFootprint($campaign, $strategy) && $row['current_budget_micros'] !== null && ! $requestedIssue) {
                    $row['status'] = 'preserved';
                    $row['budget_micros'] = $row['current_budget_micros'];
                    $row['approval_scope'] = 'unchanged_existing_allocation';
                    $row['reasons'][] = 'The existing allocation and campaign settings are retained. This approval only covers the new draft placements.';
                } elseif ($platformProposal !== null) {
                    $row = array_replace($row, $platformProposal);
                    $row['activation_ready'] = false;
                } elseif (! $this->isGoogleSearch($strategy)) {
                    $row['reasons'][] = 'Pricing and traffic estimates could not be verified for this placement. Review its market plan before approving a budget.';
                    $row['evidence']['coverage'] = 'platform_cost_and_reach_unverified';
                    $row['evidence']['proxy_note'] = 'Google keyword demand is proxy business evidence only, not this placement’s traffic or pricing.';
                } elseif ($accountIssue || $inputIssue) {
                    $row['reasons'][] = $accountIssue ?: $inputIssue;
                } elseif ($requestedIssue) {
                    $row['reasons'][] = $requestedIssue;
                } elseif ($budget <= 0) {
                    $row['reasons'][] = 'A proposed strategy allocation is required before budget and bid combinations can be estimated.';
                } elseif (! empty($inputs['unsupported_targeting'])) {
                    $row['reasons'][] = 'Some planned audience restrictions cannot be reproduced by this forecast. Review targeting before approving a market-backed budget.';
                } else {
                    $row = $this->searchProposal($campaign, $strategy, $context, $selected, $business, $budget, $row);
                    if ($this->hasFootprint($campaign, $strategy)) {
                        $row['proposal_status'] = $row['status'];
                        $row['status'] = 'needs_review';
                        $row['requires_live_review'] = true;
                        $row['reasons'][] = 'Existing platform allocations, bids and keywords were preserved. This recommendation needs a separate review before any live campaign changes.';
                    } elseif ($row['status'] === 'ready' && ! empty($campaign->keywords)
                        && $strategies->contains(fn (Strategy $sibling) => $this->isGoogleSearch($sibling) && $this->hasFootprint($campaign, $sibling))
                        && ! $this->sameKeywordSelection($selected, $row['proposed_keywords'])) {
                        $row['proposal_status'] = 'ready';
                        $row['status'] = 'needs_review';
                        $row['requires_shared_keyword_review'] = true;
                        $row['reasons'][] = 'This keyword selection is shared with an existing Search campaign. Review its scope before adopting different keywords for the new placement.';
                    }
                }
            } catch (\Throwable $e) {
                report($e);
                $row['reasons'][] = 'Market research could not be completed. Existing budgets, keywords and platform settings were preserved.';
            }
            $row['caveats'] = array_values(array_unique([...$row['caveats'],
                'Traffic estimates do not guarantee purchases. Purchase conversion rate and revenue remain unverified.',
                'Approval of a proposal does not approve launch; actual campaign settings and conversion tracking require separate verification.']));
            $results[] = $row;
        }
        $total = array_sum(array_column($results, 'budget_micros'));
        $withinRange = $total >= 5_000_000 && $total <= 10_000_000_000;
        $ready = $hasDrafts && $results !== [] && $withinRange && ! array_filter($results, fn ($row) => ! in_array($row['status'], ['ready', 'preserved'], true));

        $result = ['status' => $ready ? 'ready' : 'needs_review', 'fingerprint' => $fingerprint,
            'checked_at' => now()->toIso8601String(), 'strategies' => $results,
            'proposed_daily_budget_micros' => $total,
            'requested_daily_budget_micros' => $requestedDailyBudgetMicros,
            'reference_daily_budget_micros' => $requestedDailyBudgetMicros ?? CampaignSpendGuardrails::moneyToMicros($campaign->daily_budget),
            'approval_scope' => $existingSearchQuote ? 'existing_campaign_research_only' : 'unbuilt_strategies',
            'reasons' => $ready ? [] : ($results === [] ? ['Strategy generation must finish before market research can run.']
                : (! $withinRange ? ['The combined proposed daily budget falls outside the supported approval range. Review the allocations; no amount was automatically reduced or approved.']
                    : ['One or more placements require market review before this proposal can be approved.'])),
            'activation_ready' => false];

        return $this->withBudgetOptions($campaign, $result, $strategies, $requestedDailyBudgetMicros);
    }

    private function withBudgetOptions(Campaign $campaign, array $result, \Illuminate\Database\Eloquent\Collection $strategies, ?int $requestedDailyBudgetMicros): array
    {
        $result['budget_options'] = $result['budget_comparisons'] = [];
        $result['default_budget_option_id'] = $result['selected_budget_option_id'] = null;
        $result['requires_explicit_option_selection'] = false;
        $strategy = $strategies->first();
        if ($strategies->count() !== 1 || ! $strategy instanceof Strategy || ! $this->isGoogleSearch($strategy)) {
            return $result;
        }
        $row = $result['strategies'][0];
        $reference = $result['reference_daily_budget_micros'];
        if (! is_int($reference) || $reference < 5_000_000 || $reference > 10_000_000_000
            || $reference % 10_000 !== 0 || empty($row['proposed_keywords'])
            || ($requestedDailyBudgetMicros === null && ($row['budget_micros'] < 5_000_000 || $row['budget_micros'] > 10_000_000_000))
            || ($row['evidence']['comparison_allowed'] ?? false) !== true
            || empty($row['evidence']['input_context']['account_time_zone_verified'])
            || ! empty($row['evidence']['input_context']['unsupported_targeting'])) {
            return $result;
        }
        $proposal = array_diff_key($result, array_flip(['budget_options', 'budget_comparisons', 'default_budget_option_id', 'selected_budget_option_id', 'requires_explicit_option_selection']));
        $lowerBudget = $row['lower_budget_comparison'] ?? null;
        $amounts = array_values(array_unique([max(5_000_000, intdiv($reference, 20_000) * 10_000), $reference, min(10_000_000_000, $reference * 2)]));
        if ($lowerBudget !== null && ! in_array($lowerBudget['daily_budget_micros'], $amounts, true)) {
            $amounts[] = $lowerBudget['daily_budget_micros'];
        }
        if (count($amounts) < 3 && $reference * 3 <= 10_000_000_000) {
            $amounts[] = $reference * 3;
        }
        sort($amounts, SORT_NUMERIC);
        $liveReview = $this->hasFootprint($campaign, $strategy);
        foreach ($amounts as $amount) {
            if (isset($row['evidence']['rebooked_daily_budget_micros']) && $amount !== $row['evidence']['rebooked_daily_budget_micros']) {
                continue;
            }
            $optionRow = $row;
            $baseReady = ($row['status'] === 'ready' || ($row['proposal_status'] ?? null) === 'ready') && $amount === $row['budget_micros'];
            if ($amount === $reference && ! $baseReady) {
                $result['budget_comparisons'][] = ['daily_budget_micros' => $amount, 'status' => 'unavailable',
                    'forecast' => null, 'option_id' => null, 'reason' => 'No positive forecast was verified for the researched keyword sets at this amount.'];

                continue;
            }
            if (! $baseReady) {
                try {
                    $estimate = $amount === ($lowerBudget['daily_budget_micros'] ?? null)
                        ? ['ready' => true, 'cpc_bid_micros' => $lowerBudget['cpc_bid_micros'], 'evidence' => ['forecast' => $lowerBudget['forecast']]]
                        : $this->bidPlanner()->estimate($campaign, $row['proposed_keywords'], $row['evidence']['input_context'], $amount, $row['cpc_ceiling_micros'] ?? null);
                } catch (\Throwable $e) {
                    report($e);
                    $estimate = ['ready' => false, 'reason' => 'This comparison forecast was unavailable. No traffic was assumed.'];
                }
                if (($estimate['ready'] ?? false) !== true || ! is_int($estimate['cpc_bid_micros'] ?? null) || $estimate['cpc_bid_micros'] <= 0
                    || $estimate['cpc_bid_micros'] % 10_000 !== 0 || $estimate['cpc_bid_micros'] > $amount
                    || (($row['cpc_ceiling_micros'] ?? null) !== null && $estimate['cpc_bid_micros'] > $row['cpc_ceiling_micros'])
                    || ! is_array($estimate['evidence']['forecast'] ?? null)) {
                    $result['budget_comparisons'][] = ['daily_budget_micros' => $amount, 'status' => 'unavailable',
                        'forecast' => null, 'option_id' => null, 'reason' => $estimate['reason'] ?? 'No positive forecast was verified at this amount.'];

                    continue;
                }
                unset($optionRow['lower_budget_comparison']);
                $optionRow['budget_micros'] = $amount;
                $optionRow['cpc_bid_micros'] = $estimate['cpc_bid_micros'];
                $optionRow['bidding_strategy'] = 'MANUAL_CPC';
                $optionRow['forecast'] = [...$estimate['evidence']['forecast'], 'auto_repair_safe' => false];
                $optionRow['forecast_period'] = $optionRow['forecast']['forecast_period'] ?? null;
                $optionRow['evidence']['budget_option_forecast'] = $estimate['evidence'];
                $optionRow['caveats'] = array_values(array_unique([...$row['caveats'], ...($estimate['caveats'] ?? [])]));
            }
            $traffic = InitialSearchBidPlanner::trafficEvidence($optionRow['forecast']);
            $optionRow = [...$optionRow, ...$traffic, 'status' => $liveReview ? 'needs_review' : 'ready'];
            $optionRow['forecast'] = [...$optionRow['forecast'], ...$traffic];
            $optionRow['evidence']['selection_policy'] = $traffic['meets_traffic_threshold'] ? 'cost_efficient_reach' : 'limited_reach_comparison';
            $optionRow['reasons'] = [$traffic['traffic_warning'] ?? 'Fresh traffic estimate for this daily budget using the researched keywords and a bid tested within retained limits.'];
            if ($liveReview) {
                $optionRow['proposal_status'] = 'ready';
                $optionRow['requires_live_review'] = true;
                $optionRow['reasons'][] = 'Existing platform settings were preserved. This comparison requires a separate live review before adoption.';
            }
            $optionProposal = [...$proposal, 'status' => $liveReview ? 'needs_review' : 'ready',
                'reasons' => $liveReview ? $proposal['reasons'] : [], 'proposed_daily_budget_micros' => $amount, 'strategies' => [$optionRow]];
            $id = hash('sha256', json_encode($optionProposal, JSON_THROW_ON_ERROR));
            $result['budget_options'][] = ['id' => $id, 'daily_budget_micros' => $amount, 'cpc_bid_micros' => $optionRow['cpc_bid_micros'],
                ...$traffic, 'currency_code' => $row['currency_code'], 'time_zone' => $row['time_zone'],
                'forecast' => $optionRow['forecast'], 'proposal' => $optionProposal];
            $result['budget_comparisons'][] = ['daily_budget_micros' => $amount, 'status' => 'estimated',
                'forecast' => $optionRow['forecast'], 'option_id' => $id, 'reason' => $traffic['traffic_warning']];
            if ($amount === $reference) {
                $result['default_budget_option_id'] = $result['selected_budget_option_id'] = $id;
            }
        }
        if ($result['budget_options'] !== []) {
            $selected = collect($result['budget_options'])->firstWhere('id', $result['default_budget_option_id']) ?? $result['budget_options'][0];
            $result = [...$result, ...$selected['proposal'], 'budget_options' => $result['budget_options'],
                'budget_comparisons' => $result['budget_comparisons'],
                'default_budget_option_id' => $result['default_budget_option_id'], 'selected_budget_option_id' => $result['selected_budget_option_id'],
                'requires_explicit_option_selection' => $result['default_budget_option_id'] === null];
        }

        return $result;
    }

    private function searchProposal(Campaign $campaign, Strategy $strategy, array $context, array $selected, array $business, int $budget, array $row): array
    {
        $cap = $strategy->bidding_strategy['parameters']['cpcBidCeilingMicros'] ?? $strategy->bidding_strategy['cpc_bid_ceiling_micros'] ?? null;
        if ($cap !== null && ((! is_int($cap) && ! is_string($cap)) || ! ctype_digit((string) $cap) || (int) $cap <= 0)) {
            $row['reasons'][] = 'The existing CPC ceiling is invalid and cannot be replaced by an automatic proposal.';

            return $row;
        }
        $cap = $cap === null ? null : (int) $cap;
        if ($limits = CampaignSpendGuardrails::automationLimits($campaign)) {
            $approvedCap = $limits['max_cpc_bid_micros'] ?? null;
            if (! is_int($approvedCap) || ! CampaignSpendGuardrails::permitsKeywordBid($campaign, $approvedCap)) {
                if (! CampaignSpendGuardrails::canForecastRebookedBudget($campaign, $strategy, $budget)) {
                    $row['reasons'][] = 'The approved ongoing CPC limit could not be verified. Review it before researching replacement keywords.';

                    return $row;
                }
                $row['evidence']['rebooked_daily_budget_micros'] = $budget;
            }
            $cap = min($cap ?? $approvedCap, $approvedCap);
        }
        $keywordCap = null;
        foreach ($selected as $keyword) {
            $limit = $keyword['cpc_bid_micros'] ?? null;
            if ($limit === null || $limit === 0 || $limit === '0') {
                continue;
            }
            if ((! is_int($limit) && (! is_string($limit) || ! preg_match('/^\d{1,16}$/', $limit))) || (int) $limit <= 0) {
                $row['reasons'][] = 'An existing keyword CPC limit is invalid. Review it before replacing or approving the keyword selection.';

                return $row;
            }
            $keywordCap = min($keywordCap ?? (int) $limit, (int) $limit);
        }
        if ($keywordCap !== null) {
            $cap = min($cap ?? $keywordCap, $keywordCap);
        }
        $row['cpc_ceiling_micros'] = $cap;
        $row['evidence']['comparison_allowed'] = true;
        $alternatives = $this->keywords($business['keywords'] ?? [], true);
        if ($keywordCap !== null) {
            // An alternative selection cannot discard a lower reviewed keyword
            // limit just because the replacement terms have different names.
            $alternatives = array_map(fn ($keyword) => array_replace($keyword, ['cpc_bid_micros' => $keywordCap]), $alternatives);
        }
        $sets = [$selected];
        $setKinds = ['selected'];
        if ($alternatives !== [] && $alternatives !== $selected) {
            $sets[] = $alternatives;
            $setKinds[] = 'combined';
        }
        $profileKinds = [];
        foreach (array_slice($business['keyword_sets'] ?? [], 0, 3) as $profile) {
            $kind = $profile['kind'] ?? null;
            if (! in_array($kind, ['category', 'specific', 'cost_efficient'], true) || in_array($kind, $profileKinds, true)) {
                continue;
            }
            $profileKinds[] = $kind;
            $keywords = $this->keywords($profile['keywords'] ?? [], true);
            if ($keywordCap !== null) {
                $keywords = array_map(fn ($keyword) => array_replace($keyword, ['cpc_bid_micros' => $keywordCap]), $keywords);
            }
            if ($keywords !== []) {
                $sets[] = $keywords;
                $setKinds[] = $kind;
            }
        }
        $portfolio = $this->keywordPortfolio($business['portfolio_candidates'] ?? [], $keywordCap);
        if (count($portfolio) > max(array_map('count', $sets))) {
            $sets[] = $portfolio;
            $setKinds[] = 'keyword_portfolio';
        }
        $planner = $this->bidPlanner();
        $testedSets = $candidates = [];
        // Compare every relevant set at the existing proposed spend before
        // recommending a larger budget for the original terms.
        foreach ($sets as $set => $keywords) {
            if ($keywords === []) {
                continue;
            }
            $estimate = $planner->estimate($campaign, $keywords, $context, $budget, $cap);
            $testedSets[$set] = ['kind' => $setKinds[$set], 'keywords' => $keywords, 'budgets' => [['budget_micros' => $budget, 'result' => $estimate]]];
            if (($estimate['ready'] ?? false) === true) {
                $candidates[] = ['set' => $set, 'budget' => $budget, 'estimate' => $estimate];
            }
        }
        // A tiny positive estimate is not useful reach. Exhaust one bounded,
        // cost-aware new-theme pass before settling on limited traffic or a
        // higher-budget comparison, even when the first profiles contain many terms.
        if (! $this->hasUsefulForecast($candidates) && ($business['discovery']['affordable_recovery_attempted'] ?? false) !== true) {
            $recoveryContext = [...$context, 'daily_budget_micros' => $budget,
                'max_cpc_bid_micros' => $cap ?? ($context['max_cpc_bid_micros'] ?? null),
                'failed_candidates' => array_map(fn ($tested) => ['kind' => $tested['kind'],
                    'keywords' => array_column($tested['keywords'], 'text')], array_values($testedSets)),
                'failed_forecasts' => array_map(fn ($tested) => ['kind' => $tested['kind'],
                    'observations' => array_map(fn ($trial) => ['budget_micros' => $trial['budget_micros'],
                        'ready' => $trial['result']['ready'] ?? false,
                        'forecast' => array_intersect_key($trial['result']['evidence']['forecast'] ?? [],
                            array_flip(['clicks', 'cost_micros', 'period_days']))], $tested['budgets'])], array_values($testedSets))];
            try {
                $recovery = $this->businessResearchRecovery($campaign, $strategy, $recoveryContext, $selected);
            } catch (\Throwable $e) {
                report($e);
                $recovery = ['keywords' => [], 'status' => 'unavailable',
                    'reason' => 'Additional affordable-theme research was unavailable; the original tested choices were retained.'];
            }
            $row['evidence']['business_recovery'] = $recovery;
            $recoveryShortlist = array_slice($recovery['keywords'] ?? [], 0, 12);
            $recoverySets = ['affordable_recovery' => $this->keywords($recoveryShortlist, true),
                'affordable_cost_recovery' => $this->keywords(array_slice($recovery['cost_candidates'] ?? [], 0, 6), true)];
            $recoveryPortfolio = $this->keywordPortfolio([
                ...($recovery['keywords'] ?? []), ...($recovery['cost_candidates'] ?? []),
                ...($business['portfolio_candidates'] ?? []),
            ], $keywordCap);
            if (count($recoveryPortfolio) > max(array_map('count', $recoverySets))
                && ! $this->sameKeywordSelection($recoveryPortfolio, $portfolio)) {
                $recoverySets['affordable_keyword_portfolio'] = $recoveryPortfolio;
            }
            foreach ($recoverySets as $kind => $recovered) {
                if ($keywordCap !== null) {
                    $recovered = array_map(fn ($keyword) => array_replace($keyword, ['cpc_bid_micros' => $keywordCap]), $recovered);
                }
                if ($recovered !== [] && ! in_array($recovered, $sets, true)) {
                    $sets[] = $recovered;
                    $setKinds[] = $kind;
                    $set = array_key_last($sets);
                    $estimate = $planner->estimate($campaign, $recovered, $context, $budget, $cap);
                    $testedSets[$set] = ['kind' => $setKinds[$set], 'keywords' => $recovered, 'budgets' => [['budget_micros' => $budget, 'result' => $estimate]]];
                    if (($estimate['ready'] ?? false) === true) {
                        $candidates[] = ['set' => $set, 'budget' => $budget, 'estimate' => $estimate];
                    }
                }
            }
        }
        $row['evidence']['tested_sets'] = array_values($testedSets);
        if ($candidates !== []) {
            $minimumBudget = min(array_column($candidates, 'budget'));
            $eligible = array_map(fn ($candidate) => [...$candidate,
                'forecast' => $candidate['estimate']['evidence']['forecast'],
                'meets_traffic_threshold' => InitialSearchBidPlanner::trafficEvidence($candidate['estimate']['evidence']['forecast'])['meets_traffic_threshold'],
                'cpc_bid_micros' => $candidate['estimate']['cpc_bid_micros']],
                array_values(array_filter($candidates, fn ($candidate) => $candidate['budget'] === $minimumBudget)));
            $chosen = InitialSearchBidPlanner::bestForecast($eligible);
            $estimate = $chosen['estimate'];
            $keywords = $sets[$chosen['set']];
            if (! SingleGoogleSearchLandingPage::enabled($strategy) && ! $this->hasFootprint($campaign, $strategy)) {
                try {
                    $groups = app(SearchOfferGroups::class)->propose($campaign, $keywords);
                    if ($groups !== []) {
                        $keywords = SearchOfferGroups::keywords($groups);
                        $row['search_offer_groups'] = $groups;
                        $estimate = $planner->estimate($campaign, $keywords, $context, $chosen['budget'], $cap);
                        if (($estimate['ready'] ?? false) !== true) {
                            throw new \RuntimeException('The offer-specific Search ad groups need a verified traffic forecast.');
                        }
                    }
                } catch (\Throwable $e) {
                    report($e);
                    $row['reasons'][] = 'Review the Search offers and their landing pages, then retry research. The matching ad groups and their forecast could not be verified.';
                    $row['evidence']['comparison_allowed'] = false;

                    return $row;
                }
            }
            $row['status'] = 'ready';
            $row['proposed_keywords'] = $keywords;
            $row['budget_micros'] = $chosen['budget'];
            $row['cpc_bid_micros'] = $estimate['cpc_bid_micros'];
            $row['bidding_strategy'] = 'MANUAL_CPC';
            $row['forecast'] = $estimate['evidence']['forecast'];
            $row['forecast']['auto_repair_safe'] = false;
            $traffic = InitialSearchBidPlanner::trafficEvidence($row['forecast']);
            $row = [...$row, ...$traffic];
            $row['evidence']['selection_policy'] = $traffic['meets_traffic_threshold'] ? 'cost_efficient_reach' : 'limited_reach_comparison';
            $row['forecast'] = [...$row['forecast'], ...$traffic];
            $row['forecast_period'] = $row['forecast']['forecast_period'] ?? null;
            $row['lower_budget_comparison'] = isset($row['evidence']['rebooked_daily_budget_micros']) || $this->hasFootprint($campaign, $strategy)
                ? null : $this->compareLowerSearchBudget($campaign, $planner, $row, $context);
            $row['caveats'] = [...$estimate['caveats'],
                'Google’s forecast does not model negative keywords. Retained or subsequently added negatives may reduce delivery; this proposal cannot establish their effect.'];
            $row['reasons'] = [$traffic['traffic_warning'] ?? 'This plan favours lower estimated cost per click among relevant keywords that meet the traffic guideline. Purchase profitability still needs conversion evidence.'];

            return $row;
        }
        $row['reasons'][] = 'No positive traffic forecast could be verified for the researched keywords at this reference budget. Review the comparisons, offer, target market or retained CPC limit; no traffic was assumed.';

        return $row;
    }

    /** Compare spending headroom at the same keyword set, bid and forecast dates. */
    private function compareLowerSearchBudget(Campaign $campaign, InitialSearchBidPlanner $planner, array $row, array $context): ?array
    {
        $reference = $row['budget_micros'];
        $bid = $row['cpc_bid_micros'];
        $base = $row['forecast'];
        $days = $base['period_days'] ?? null;
        $cost = $base['cost_micros'] ?? null;
        $clicks = $base['clicks'] ?? null;
        $period = $base['forecast_period'] ?? null;
        if (! is_int($bid) || $bid <= 0 || ! is_int($cost) || $cost <= 0 || ! is_int($days) || $days <= 0
            || ! is_numeric($clicks) || ! is_finite((float) $clicks) || $clicks <= 0
            || empty($period['from']) || empty($period['through'])) {
            return null;
        }

        $lower = max(5_000_000, $bid, intdiv($reference, 40_000) * 10_000);
        if ($lower * 2 >= $reference || $cost > $lower * $days) {
            return null;
        }

        try {
            $result = $planner->forecastAtBid($campaign, $row['proposed_keywords'], $context, $lower, $bid, $row['cpc_ceiling_micros']);
        } catch (\Throwable $e) {
            report($e);

            return null;
        }

        $forecast = $result['evidence']['forecast'] ?? [];
        $lowerClicks = $forecast['clicks'] ?? null;
        $lowerCost = $forecast['cost_micros'] ?? null;
        if (($result['ready'] ?? false) !== true || ($result['cpc_bid_micros'] ?? null) !== $bid
            || ($forecast['success'] ?? false) !== true || ($forecast['forecast_period'] ?? null) !== $period || ($forecast['period_days'] ?? null) !== $days
            || ! is_numeric($lowerClicks) || ! is_finite((float) $lowerClicks) || $lowerClicks < $clicks * 0.95
            || ! is_int($lowerCost) || $lowerCost <= 0 || $lowerCost > $lower * $days || $lowerCost * 100 > $cost * 105) {
            return null;
        }

        return ['daily_budget_micros' => $lower, 'cpc_bid_micros' => $bid, 'forecast' => $forecast];
    }

    protected function inputs(Campaign $campaign, Strategy $strategy): array
    {
        return (new SearchMarketInputs($campaign->customer))->forStrategy($campaign, $strategy);
    }

    private function performanceMaxProposal(Campaign $campaign, Strategy $strategy, array $row, ?string $issue): array
    {
        $row['evidence']['coverage'] = 'conversion_goal_and_destination';
        $row['bidding_strategy'] = 'MAXIMIZE_CONVERSIONS';
        $row['caveats'][] = 'This plan uses the approved daily allocation. A Performance Max traffic or revenue forecast is unavailable for this proposal.';
        $start = $campaign->getAttribute('start_date');
        $end = $campaign->getAttribute('end_date');
        if ($start !== null && $end !== null) {
            $scheduledDays = (int) $start->diffInDays($end) + 1;
            if ($scheduledDays > 0 && $scheduledDays < 42) {
                $duration = $scheduledDays === 1 ? '1 day' : "{$scheduledDays} days";
                $row['caveats'][] = "This campaign is scheduled for {$duration}. Google recommends running a new Performance Max campaign for at least six weeks. Delivery can start slowly and the campaign may end before there is enough data to judge signup or sales costs.";
            }
        }
        if ($issue || $row['budget_micros'] <= 0) {
            $row['reasons'][] = $issue ?: 'Set a daily allocation for Performance Max.';

            return $row;
        }
        $goal = app(\App\Services\GoogleAds\ReconcileCampaignConversionGoals::class, ['customer' => $campaign->customer])->prepare($strategy);
        if (($goal['ready'] ?? false) !== true) {
            $row['reasons'][] = 'Verify the Google conversion action before approving the Performance Max plan. '
                .\App\Services\Agents\AgentIssue::toSentence($goal['issues'] ?? [], '. ');
            if ($campaign->customer->service_type === 'managed' && $campaign->customer->hasPaidDeploymentAccess()) {
                $row['conversion_setup_url'] = route('campaigns.conversion-goal.edit', ['campaign' => $campaign, 'strategy' => $strategy], false);
            }

            return $row;
        }
        $evidence = app(AdvertisingEvidence::class);
        $url = $evidence->url((string) ($campaign->landing_page_url ?: ($strategy->bidding_strategy['landing_page_url'] ?? $campaign->customer->website)));
        if (! str_starts_with($url, 'https://') || ! $evidence->sameSite($url, (string) $campaign->customer->website)
            || app(\App\Services\Deployment\AdDestinationCheck::class)->check($url)['status'] !== 'reachable') {
            $row['reasons'][] = 'Performance Max needs a reachable HTTPS landing page on the customer’s website.';

            return $row;
        }
        $row['status'] = 'ready';
        $row['landing_page_url'] = $url;
        $row['conversion_goal'] = $goal['intent'];
        $row['reasons'][] = 'Review the landing page, the selected conversion action and the daily allocation. Creative approval and a Google readback are required at launch.';
        $themes = \App\Services\GoogleAds\PerformanceMaxServices\AddAudienceSignals::themes($strategy->targetingConfig?->google_options['search_themes'] ?? []);
        if ($themes !== []) {
            $row['reasons'][] = 'Proposed Performance Max search themes include '.implode(', ', $themes).'.';
        }

        return $row;
    }

    protected function accountContext(Customer $customer): array
    {
        return (app(ReadGoogleMarketContext::class, ['customer' => $customer]))();
    }

    protected function businessResearch(Campaign $campaign, Strategy $strategy, array $context, array $selected): array
    {
        return app(CampaignKeywordResearch::class, ['customer' => $campaign->customer])->discover($campaign, $strategy, $context, $selected);
    }

    protected function businessResearchRecovery(Campaign $campaign, Strategy $strategy, array $context, array $selected): array
    {
        return app(CampaignKeywordResearch::class, ['customer' => $campaign->customer])->discoverAffordableAlternatives($campaign, $strategy, $context, $selected);
    }

    private function hasUsefulForecast(array $candidates): bool
    {
        foreach ($candidates as $candidate) {
            $forecast = $candidate['estimate']['evidence']['forecast'] ?? null;
            if (is_array($forecast) && InitialSearchBidPlanner::trafficEvidence($forecast)['meets_traffic_threshold']) {
                return true;
            }
        }

        return false;
    }

    /** Supply research with its actual cost bounds, not an invitation to invent a higher budget. */
    private function discoveryLimits(Campaign $campaign, Strategy $strategy, array $selected, int $budget): array
    {
        $values = [$strategy->bidding_strategy['parameters']['cpcBidCeilingMicros'] ?? $strategy->bidding_strategy['cpc_bid_ceiling_micros'] ?? null];
        foreach ($selected as $keyword) {
            if (($keyword['cpc_bid_micros'] ?? null) !== null && $keyword['cpc_bid_micros'] !== 0 && $keyword['cpc_bid_micros'] !== '0') {
                $values[] = $keyword['cpc_bid_micros'];
            }
        }
        $limits = CampaignSpendGuardrails::automationLimits($campaign);
        if ($limits) {
            $values[] = $limits['max_cpc_bid_micros'] ?? 'unverified';
        }
        $caps = [];
        foreach ($values as $value) {
            if ($value === null) {
                continue;
            }
            if ((! is_int($value) && (! is_string($value) || ! preg_match('/^\d{1,16}$/D', $value))) || (int) $value <= 0) {
                return ['daily_budget_micros' => $budget, 'max_cpc_bid_micros' => null];
            }
            $caps[] = (int) $value;
        }
        $cap = $caps === [] ? intdiv($budget, max(1, (int) config('optimization.search_cost_protection.min_clicks_per_day', 5))) : min($caps);

        return ['daily_budget_micros' => $budget, 'max_cpc_bid_micros' => min($budget, $cap)];
    }

    protected function bidPlanner(): InitialSearchBidPlanner
    {
        return app(InitialSearchBidPlanner::class);
    }

    protected function platformProposal(Campaign $campaign, Strategy $strategy, array $business, array $context): ?array
    {
        foreach (app()->tagged('campaign.market_research.providers') as $provider) {
            if ($provider instanceof CampaignMarketResearchProvider && $provider->supports($strategy)) {
                return $provider->propose($campaign, $strategy, $business, $context);
            }
        }

        return null;
    }

    private function isGoogleSearch(Strategy $strategy): bool
    {
        return (bool) preg_match('/google|adwords/i', $strategy->platform)
            && strtolower((string) $strategy->campaign_type) === 'search';
    }

    private function sameKeywordSelection(array $left, array $right): bool
    {
        $keys = function (array $keywords): array {
            $result = array_map(fn ($keyword) => mb_strtolower(trim($keyword['text'])).'|'.$keyword['match_type'].'|'.(int) ($keyword['cpc_bid_micros'] ?? 0), $keywords);
            sort($result, SORT_STRING);

            return $result;
        };

        return $keys($left) === $keys($right);
    }

    private function hasFootprint(Campaign $campaign, Strategy $strategy): bool
    {
        $strategy->setRelation('campaign', $campaign);

        return ! $strategy->requiresInitialMarketResearch();
    }

    /** Use measured, offer-relevant terms for the full forecast, with one match type per phrase. */
    private function keywordPortfolio(array $candidates, ?int $keywordCap): array
    {
        $measured = array_filter($candidates, fn ($keyword) => is_array($keyword) && is_numeric($keyword['avg_monthly_searches'] ?? null)
            && $keyword['avg_monthly_searches'] > 0);
        $unique = [];
        foreach ($this->keywords($measured, true) as $keyword) {
            $key = mb_strtolower(preg_replace('/\s+/u', ' ', $keyword['text']) ?? $keyword['text']);
            $unique[$key] ??= $keyword;
            if (count($unique) === self::MAX_PORTFOLIO_KEYWORDS) {
                break;
            }
        }

        if ($keywordCap !== null) {
            $unique = array_map(fn (array $keyword) => [...$keyword, 'cpc_bid_micros' => $keywordCap], $unique);
        }

        return array_values($unique);
    }

    private function keywords(array $keywords, bool $alternatives = false): array
    {
        $result = [];
        foreach ($keywords as $keyword) {
            if (! is_array($keyword) || ! is_string($keyword['text'] ?? null) || trim($keyword['text']) === ''
                || ! in_array($keyword['match_type'] ?? null, $alternatives ? ['EXACT', 'PHRASE'] : ['EXACT', 'PHRASE', 'BROAD'], true)
                || $alternatives && (! is_string($keyword['selection_reason'] ?? null) || trim($keyword['selection_reason']) === '')) {
                continue;
            }
            $row = ['text' => trim($keyword['text']), 'match_type' => $keyword['match_type']];
            if (is_string($keyword['selection_reason'] ?? null)) {
                $row['selection_reason'] = $keyword['selection_reason'];
            }
            if (array_key_exists('cpc_bid_micros', $keyword)) {
                // Keep the reviewed limit, including an invalid value requiring
                // review, instead of silently dropping a spending constraint.
                $row['cpc_bid_micros'] = $keyword['cpc_bid_micros'];
            }
            $result[] = $row;
        }

        return $result;
    }

    private function current(Campaign $campaign): Campaign
    {
        return $campaign->exists ? ($campaign->fresh(['customer.brandGuideline', 'strategies.targetingConfig']) ?? throw new \RuntimeException('The campaign no longer exists.')) : $campaign;
    }

    private function inputFingerprint(Campaign $campaign, bool $operational, array $approvedAccounts = []): string
    {
        $campaign = $this->current($campaign);
        $customer = $campaign->customer;
        $fields = ['name', 'daily_budget', 'approved_daily_budget', 'start_date', 'end_date', 'keywords', 'geographic_targeting',
            'goals', 'target_market', 'product_focus', 'landing_page_url', 'exclusions', 'platforms'];
        $strategies = [];
        foreach ($campaign->strategies->sortBy('id') as $strategy) {
            $row = $strategy->only(['id', 'uuid', 'generation_id', 'platform', 'campaign_type', 'daily_budget', 'bidding_strategy', 'conversion_goals']);
            $row['targeting'] = $strategy->targetingConfig?->getAttributes();
            if ($operational) {
                $row['lifecycle'] = $strategy->only(['signed_off_at', 'deployed_at', 'deployment_status', 'google_ads_campaign_id',
                    'google_ads_ad_group_id', 'facebook_campaign_id', 'microsoft_campaign_id', 'linkedin_campaign_id']);
                $row['platform_ids'] = $strategy->execution_result['platform_ids'] ?? [];
            }
            $strategies[] = $row;
        }
        $context = $customer?->only(['id', 'name', 'description', 'website', 'business_type', 'country', 'currency_code', 'timezone',
            'service_type', ...self::APPROVAL_ACCOUNT_FIELDS]);
        if ($context && $approvedAccounts) {
            $context = array_replace($context, array_intersect_key($approvedAccounts, array_flip(self::APPROVAL_ACCOUNT_FIELDS)));
        }
        $inputs = [$campaign->id, $campaign->customer_id, $campaign->only($fields), $context,
            $customer?->brandGuideline?->getAttributes(), $strategies];
        if ($operational) {
            $inputs[] = $campaign->only(['status', 'spend_safety_hold', 'spend_guardrails', 'google_ads_campaign_id',
                'facebook_ads_campaign_id', 'microsoft_ads_campaign_id', 'linkedin_ads_campaign_id']);
        }
        $sort = function (mixed $value) use (&$sort): mixed {
            if (! is_array($value)) {
                return $value;
            }
            $value = array_map($sort, $value);
            if (! array_is_list($value)) {
                ksort($value);
            }

            return $value;
        };

        return hash('sha256', json_encode($sort($inputs), JSON_THROW_ON_ERROR));
    }
}
