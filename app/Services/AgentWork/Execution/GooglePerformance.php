<?php

namespace App\Services\AgentWork\Execution;

use App\Models\Customer;
use App\Models\MarketingExecution;
use Carbon\CarbonImmutable;
use Google\Ads\GoogleAds\V26\Services\SearchGoogleAdsRequest;

/** Owner-requested read of a single campaign. Never infer causality from a before/after comparison. */
final readonly class GooglePerformance
{
    public function __construct(private GoogleCampaign $campaign) {}

    public function compare(Customer $business, array $binding, ?MarketingExecution $experiment): array
    {
        if (! isset($binding['budget_limit']) || $business->google_ads_link_status !== 'active') {
            throw new ExecutionBlocked('Campaign analysis requires a separate operator limit and active advertiser link.');
        }
        try {
            [$client, $state] = $this->campaign->read($business, $binding);
            if (! $state['timezone']) {
                throw new ExecutionBlocked('Confirm the advertiser’s reporting time zone.');
            }
            $today = CarbonImmutable::today($state['timezone']);
            $change = $experiment?->finished_at?->setTimezone($state['timezone'])->startOfDay();
            $split = $change ?? $today->subDays(7);
            $start = $split->subDays(7);
            $after = $change ? $split->addDay() : $split;
            $end = $after->addDays(6);
            $response = ['campaign' => $state['name'], 'timezone' => $state['timezone'], 'currency' => $state['currency'],
                'budget' => PaidLimits::display($state['micros']), 'status' => $state['status']];
            if ($end->gte($today)) {
                return $response + ['pending' => $end->addDay()->toDateString()];
            }
            $range = fn ($from) => ['from' => $from->toDateString(), 'to' => $from->addDays(6)->toDateString(),
                'clicks' => 0, 'cost' => 0, 'conversions' => 0];
            $windows = ['before' => $range($start), 'after' => $range($after)];
            $rows = $client->getGoogleAdsServiceClient()->search(new SearchGoogleAdsRequest([
                'customer_id' => $state['account'],
                'query' => "SELECT campaign.resource_name, segments.date, metrics.clicks, metrics.cost_micros, metrics.conversions
                    FROM campaign WHERE campaign.resource_name = '{$state['resource']}'
                    AND segments.date BETWEEN '{$start->toDateString()}' AND '{$end->toDateString()}' LIMIT 16",
            ]), GoogleCampaign::RPC)->iterateAllElements();
            $seen = [];
            foreach ($rows as $row) {
                $date = $row->getSegments()?->getDate();
                $metrics = $row->getMetrics();
                if (! $date || ! $metrics || $row->getCampaign()?->getResourceName() !== $state['resource'] || isset($seen[$date])
                    || $date < $start->toDateString() || $date > $end->toDateString() || $metrics->getCostMicros() < 0) {
                    throw new ExecutionBlocked('The campaign returned inconsistent results.');
                }
                $seen[$date] = true;
                if ($date === $change?->toDateString()) {
                    continue;
                }
                $key = $date < $split->toDateString() ? 'before' : 'after';
                $windows[$key]['clicks'] += (int) $metrics->getClicks();
                $windows[$key]['cost'] += (int) $metrics->getCostMicros();
                $windows[$key]['conversions'] += $metrics->getConversions();
            }
            $other = $experiment && MarketingExecution::forCustomer($business)->where('marketing_destination_id', $experiment->marketing_destination_id)
                ->where('id', '!=', $experiment->id)->whereIn('status', ['succeeded', 'confirmed_applied', 'unconfirmed'])
                ->whereBetween('finished_at', [$start->utc(), $end->endOfDay()->utc()])->exists();
            $now = $windows['after'];
            $prior = $windows['before'];
            $suggest = null;
            $recommendation = match (true) {
                $other => 'Another recorded change overlaps this period. Repeat with one change before drawing conclusions.',
                $now['cost'] === 0 => 'No recent spend was reported. Check delivery, eligibility and billing before adjusting the budget.',
                $now['conversions'] <= 0 => 'Verify tracking, conversion lag and lead quality before increasing spend.',
                $prior['conversions'] <= 0 || $prior['cost'] === 0 => 'The earlier week has no comparable cost per conversion. Gather a second week of results.',
                $now['cost'] * $prior['conversions'] > $prior['cost'] * $now['conversions'] => 'Cost per conversion rose. Review search terms and lead quality before any increase.',
                default => 'Cost per conversion held or improved. Check sales quality before scaling.',
            };
            if (! $experiment && $state['status'] === 'ENABLED' && $now['clicks'] >= 30 && $now['cost'] > 0 && $now['conversions'] <= 0) {
                // A reversible reduction only, rounded down to cents. Never prefill the owner's approval ceiling.
                $cents = intdiv(min($state['micros'], PaidLimits::micros($binding['budget_limit'])), 10000);
                $reduced = intdiv($cents * 9, 10);
                if ($reduced > 0) {
                    $suggest = PaidLimits::display($reduced * 10000);
                    $recommendation .= ' If tracking is sound, test a lower daily budget to limit spend while investigating.';
                }
            }
            foreach ($windows as $key => $period) {
                $windows[$key]['cost'] = PaidLimits::display($period['cost']);
                $windows[$key]['conversions'] = round($period['conversions'], 2);
            }

            return $response + compact('windows', 'recommendation', 'suggest');
        } catch (ExecutionBlocked $e) {
            throw $e;
        } catch (\Throwable) {
            throw new ExecutionBlocked('Could not verify this campaign’s reporting periods. Check the Google Ads connection.');
        }
    }
}
