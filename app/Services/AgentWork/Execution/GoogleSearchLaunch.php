<?php

namespace App\Services\AgentWork\Execution;

use App\Models\Customer;
use App\Services\GoogleAds\CommonServices\UpdateCampaignStatus;
use Carbon\CarbonImmutable;
use Google\Ads\GoogleAds\Lib\V26\GoogleAdsClient;
use Google\Ads\GoogleAds\V26\Enums\CustomerStatusEnum\CustomerStatus;
use Google\Ads\GoogleAds\V26\Enums\GeoTargetConstantStatusEnum\GeoTargetConstantStatus;
use Google\Ads\GoogleAds\V26\Services\SearchGoogleAdsRequest;
use Illuminate\Support\Facades\Validator;

final class GoogleSearchLaunch implements ExecutionChannel
{
    public const INPUT_RULES = [
        'name' => ['required', 'string', 'max:90', 'regex:/^[\pL\pN][\pL\pN ._-]*$/uD'],
        'url' => 'required|string|max:1024|url:https',
        'start' => 'required|date_format:Y-m-d', 'end' => 'required|date_format:Y-m-d|after_or_equal:start',
        'daily_budget' => ['required', 'string', PaidLimits::AMOUNT], 'bid' => ['required', 'string', PaidLimits::AMOUNT],
        'keywords' => 'required|string|max:2000', 'headlines' => 'required|string|max:600',
        'descriptions' => 'required|string|max:400', 'non_political' => 'required|accepted',
    ];

    public function prepare(Customer $business, array $binding, array $input): array
    {
        [, $payload] = $this->preflight($business, $binding, $input);
        $money = $binding['currency'].' ';
        $preview = [
            'Google Ads account' => $payload['account'],
            'Campaign and ad group' => $input['name'],
            'Delivery' => 'Paused Search campaign with one enabled ad group and ad. Starting paid delivery needs a separate approval.',
            'Network and location' => 'Google Search only, presence in '.$payload['location'].' (#'.$binding['location_id'].')',
            'Dates' => $input['start'].' to '.$input['end'].' ('.$payload['timezone'].')',
            'Average daily budget' => $money.$input['daily_budget'].' (operator limit '.$money.$binding['budget_limit'].')',
            'Manual CPC bid' => $money.$input['bid'].' (operator limit '.$money.$binding['bid_limit'].')',
            'Exact match keywords' => implode("\n", $payload['keywords']),
            'Final URL' => $input['url'],
            'Headlines (first pinned)' => implode("\n", $payload['headlines']),
            'Descriptions' => implode("\n", $payload['descriptions']),
            'Declaration' => 'This campaign does not contain EU political advertising.',
        ];

        return compact('preview', 'payload');
    }

    private function lines(string $text, int $min, int $max, int $length): array
    {
        $lines = array_map('trim', explode("\n", $text));
        if (count($lines) < $min || count($lines) > $max || count(array_unique(array_map('mb_strtolower', $lines))) !== count($lines)
            || array_any($lines, fn ($line) => $line === '' || mb_strlen($line) > $length || preg_match('/[\p{C}{}]/u', $line))) {
            throw new ExecutionBlocked("Supply {$min} to {$max} different lines of up to {$length} characters. Use plain text without dynamic inserts.");
        }

        return $lines;
    }

    /** @return array{GoogleAdsClient, array} */
    private function preflight(Customer $business, array $binding, array $input): array
    {
        $url = is_string($input['url'] ?? null) ? parse_url($input['url']) : false;
        if (array_diff_key($input, self::INPUT_RULES) || Validator::make($input, self::INPUT_RULES)->fails()
            || $business->google_ads_link_status !== 'active' || ! preg_match('/^[1-9]\d{0,9}$/D', $binding['location_id'] ?? '')
            || ! isset($url['host']) || array_intersect(['port', 'user', 'pass', 'fragment'], array_keys($url))
            || strcasecmp($url['host'], (string) parse_url((string) $business->website, PHP_URL_HOST)) !== 0
            || preg_match('/[{}\\\\\s]/', $input['url'])) {
            throw new ExecutionBlocked('Check the advertiser link, campaign details and HTTPS landing page on this business’s website.');
        }
        $daily = PaidLimits::micros($input['daily_budget']);
        $bid = PaidLimits::micros($input['bid']);
        PaidLimits::check($daily, $binding, $bid);
        $headlines = $this->lines($input['headlines'], 3, 15, 30);
        $descriptions = $this->lines($input['descriptions'], 2, 4, 90);
        $keywords = $this->lines($input['keywords'], 1, 20, 80);
        if (array_any($keywords, fn ($word) => preg_match('/["\[\]*]/', $word))) {
            throw new ExecutionBlocked('Enter plain keywords, one per line. Exact matching is applied automatically.');
        }
        try {
            $client = app(UpdateCampaignStatus::class, ['customer' => $business])->getClient();
            if (! $client) {
                throw new ExecutionBlocked('The Google Ads manager connection is unavailable.');
            }
            [$account, $currency, $manager] = GoogleCampaign::account($client, $business, $binding);
            $query = fn (string $sql) => iterator_to_array($client->getGoogleAdsServiceClient()->search(
                new SearchGoogleAdsRequest(['customer_id' => $account, 'query' => $sql]), GoogleCampaign::RPC
            )->iterateAllElements(), false);
            $rows = $query('SELECT customer.id, customer.manager, customer.status, customer.currency_code, customer.time_zone FROM customer LIMIT 2');
            $advertiser = count($rows) === 1 ? $rows[0]->getCustomer() : null;
            if (! $advertiser || (string) $advertiser->getId() !== $account || ! $advertiser->hasManager() || $advertiser->getManager()
                || $advertiser->getStatus() !== CustomerStatus::ENABLED || $advertiser->getCurrencyCode() !== $currency || ! $advertiser->getTimeZone()) {
                throw new ExecutionBlocked('The Google advertiser is unavailable or the currency changed.');
            }
            $timezone = $advertiser->getTimeZone();
            $start = CarbonImmutable::parse($input['start'], $timezone);
            if ($start->lt(CarbonImmutable::today($timezone)) || $input['end'] > $start->addDays(30)->toDateString()) {
                throw new ExecutionBlocked('Start today or later and select up to 31 days in the advertiser’s time zone.');
            }
            $geo = 'geoTargetConstants/'.$binding['location_id'];
            $rows = $query("SELECT geo_target_constant.resource_name, geo_target_constant.canonical_name, geo_target_constant.status
                FROM geo_target_constant WHERE geo_target_constant.resource_name = '{$geo}' LIMIT 2");
            $target = count($rows) === 1 ? $rows[0]->getGeoTargetConstant() : null;
            if (! $target || $target->getResourceName() !== $geo || $target->getStatus() !== GeoTargetConstantStatus::ENABLED || ! trim($target->getCanonicalName())) {
                throw new ExecutionBlocked('The approved delivery region could not be verified.');
            }
            $location = $target->getCanonicalName();
            if ($query("SELECT campaign.id FROM campaign WHERE campaign.name = '{$input['name']}' LIMIT 1")) {
                throw new ExecutionBlocked('A campaign already uses this name. Review it in Google Ads before creating another.');
            }
            $payload = compact('input', 'daily', 'bid', 'account', 'manager', 'currency', 'timezone', 'geo', 'location', 'headlines', 'descriptions', 'keywords');

            return [$client, $payload];
        } catch (ExecutionBlocked $e) {
            throw $e;
        } catch (\Throwable) {
            throw new ExecutionBlocked('Could not confirm the advertiser and location in Google Ads.');
        }
    }

    public function execute(Customer $business, array $binding, array $payload, \Closure $beforeWrite): array
    {
        [$client, $current] = $this->preflight($business, $binding, $payload['input']);
        if ($current !== $payload) {
            throw new ExecutionBlocked('Google Ads settings changed. Preview again.');
        }
        try {
            $writer = $client->getGoogleAdsServiceClient();
            $request = GoogleSearchBatch::request($payload);
            // Validate the exact batch at Google before crossing the single-write boundary.
            $validation = $writer->mutate((clone $request)->setValidateOnly(true), GoogleCampaign::RPC);
            if ($validation->hasPartialFailureError()) {
                throw new \RuntimeException;
            }
        } catch (\Throwable) {
            throw new ExecutionBlocked('Google Ads could not validate this campaign. Review the copy, bids and targeting.');
        }
        $beforeWrite();
        try {
            $response = $writer->mutate($request, GoogleCampaign::RPC);
            $results = $response->getMutateOperationResponses();
            $root = 'customers/'.$payload['account'];
            if ($response->hasPartialFailureError() || count($results) !== count($request->getMutateOperations())
                || ! preg_match("~^{$root}/campaigns/([1-9]\d*)$~D", $results[1]->getCampaignResult()?->getResourceName() ?? '', $match)
                || ! preg_match("~^{$root}/adGroups/([1-9]\d*)$~D", $results[3]->getAdGroupResult()?->getResourceName() ?? '', $group)
                || ! preg_match("#^{$root}/campaignCriteria/{$match[1]}~[1-9]\d*$#D", $results[2]->getCampaignCriterionResult()?->getResourceName() ?? '')
                || ! preg_match("#^{$root}/adGroupAds/{$group[1]}~[1-9]\d*$#D", $results[count($results) - 1]->getAdGroupAdResult()?->getResourceName() ?? '')) {
                throw new \RuntimeException;
            }
            $seen = [];
            foreach (array_keys($payload['keywords']) as $index) {
                $criterion = $results[4 + $index]->getAdGroupCriterionResult()?->getResourceName() ?? '';
                if (isset($seen[$criterion]) || ! preg_match("#^{$root}/adGroupCriteria/{$group[1]}~[1-9]\d*$#D", $criterion)) {
                    throw new \RuntimeException;
                }
                $seen[$criterion] = true;
            }
            [, $state] = app(GoogleCampaign::class)->read($business, $binding + ['campaign_id' => $match[1]]);
            if ($state['status'] !== 'PAUSED' || $state['name'] !== $payload['input']['name'] || $state['channel'] !== 'SEARCH'
                || $state['bidding'] !== 'MANUAL_CPC' || $state['budget'] !== $results[0]->getCampaignBudgetResult()?->getResourceName()
                || $state['micros'] !== $payload['daily'] || $state['manager'] !== $payload['manager'] || $state['timezone'] !== $payload['timezone']
                || substr($state['start'], 0, 10) !== $payload['input']['start'] || substr($state['end'], 0, 10) !== $payload['input']['end']) {
                throw new \RuntimeException;
            }

            return ['reference' => $match[0], 'summary' => "Google verified paused campaign #{$match[1]} with ad group #{$group[1]}. Review the ad and targeting before connecting it for a separate activation."];
        } catch (\Throwable) {
            throw new \RuntimeException('Confirm campaign creation in Google Ads before trying again.');
        }
    }
}
