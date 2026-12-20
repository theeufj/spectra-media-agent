<?php

namespace App\Services\Profitability;

use App\Models\Customer;
use App\Models\MccAccount;
use App\Services\GoogleAds\KeywordResearch\GenerateKeywordIdeas;
use App\Services\GoogleAds\MCCAccountManager;
use App\Services\GoogleAds\PlannerLocation;
use Illuminate\Support\Facades\Cache;

/** Read-only Google Search history for the calculator. No campaign or budget is created. */
final class PartnerKeywordPlan
{
    public function estimate(string $offer, string $market): array
    {
        $account = preg_replace('/[^0-9]/', '', MccAccount::getActive()->google_customer_id ?? '');
        $intent = new OfferKeywords($offer);
        if (! $intent->seeds()) {
            return ['reason' => 'details'];
        }
        if (! $account) {
            return ['reason' => 'unavailable'];
        }

        $customer = new Customer(['name' => 'Partner keyword estimates']);
        $customer->id = 0;
        $location = Cache::remember('partner-geo:'.hash('sha256', mb_strtolower($market)), now()->addDay(),
            fn () => app()->makeWith(PlannerLocation::class, ['customer' => $customer])->resolve($market));
        if (! $location) {
            return ['reason' => 'location'];
        }

        $currency = Cache::remember('partner-currency:'.$account, now()->addHour(), function () use ($account, $customer) {
            $info = app()->makeWith(MCCAccountManager::class, ['customer' => $customer])->getAccountInfo($account);

            return (string) ($info['account_id'] ?? '') === $account && ($info['is_manager'] ?? false)
                ? ($info['currency_code'] ?? null) : null;
        });
        if (! in_array($currency, ['AUD', 'USD', 'CAD', 'NZD', 'GBP', 'EUR'], true)) {
            return ['reason' => 'unavailable'];
        }

        $ideas = app()->makeWith(GenerateKeywordIdeas::class, ['customer' => $customer]);
        // The scan already supplied the offer. A URL seed here would also
        // bring unrelated pages and features back into the research.
        $rows = $ideas($account, $intent->seeds(), null, 'languageConstants/1000', [$location['resource']], 80);
        $keywords = $intent->select($rows);
        $basis = null;
        foreach ($keywords as $keyword) {
            if ($keyword['cpc_cents'] !== null) {
                $basis = $keyword['fit'];
                break;
            }
        }
        $comparable = array_filter($keywords, fn ($row) => $row['fit'] === $basis);
        $prices = array_values(array_filter(array_column($comparable, 'cpc_cents')));
        sort($prices, SORT_NUMERIC);
        $n = count($prices);
        // Never blend different levels of intent. Give each distinct idea one
        // vote, not a weight based on searches that may never become clicks.
        $median = $n ? intdiv($prices[intdiv($n - 1, 2)] + $prices[intdiv($n, 2)] + 1, 2) : null;

        return ['location' => $location['name'], 'currency' => $currency,
            'keywords' => $keywords, 'basis' => $basis, 'cpc_cents' => $median];
    }
}
