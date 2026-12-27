<?php

namespace App\Services\GoogleAds;

use App\Services\AgentWork\Analysis\PerformanceWindow;

/** Only anonymous, typed observations enter the report or its downstream recommendations. */
final class CampaignReview
{
    public static function finding(int $rank, string $period, string $currency, bool $paused, int $micros, int $clicks, float $conversions): array
    {
        $cents = intdiv($micros + 5000, 10000);
        $spend = $micros > 0 && ! $cents ? 'under 0.01' : PerformanceWindow::money($cents);
        $attributed = $conversions > 0 && $conversions < 0.005 ? 'under 0.01' : rtrim(rtrim(sprintf('%.2F', $conversions), '0'), '.');
        $status = $paused ? 'paused' : 'enabled';
        [$severity, $check, $action] = match (true) {
            $paused => ['info', 'Currently paused', 'Confirm the pause was intentional. Check the change date and delayed conversions before considering a restart.'],
            ! $micros && ! $clicks => ['warning', 'Check delivery', 'Confirm the start date, ad eligibility and billing before requesting a budget change.'],
            $micros && ! $clicks => ['warning', 'Spend without clicks', 'Check the bidding basis and view-through goals. Impression or video spend can occur without clicks.'],
            ! $micros => ['info', 'Clicks without spend', 'Confirm billing adjustments and attribution timing before comparing cost per conversion.'],
            ! $conversions => ['warning', 'No attributed conversions', 'Verify the conversion tag, attribution delay and landing page against qualified leads before proposing a spend change.'],
            default => ['info', 'Validate results', 'Reconcile attributed conversions with qualified leads or sales and your target cost before proposing additional spend.'],
        };

        return [
            'severity' => $severity, 'title' => "Google Ads · Spend rank $rank · $check",
            'detail' => "Currently $status. $period. Spend $currency $spend, clicks $clicks, attributed conversions $attributed.",
            'recommendation' => "Sort enabled and paused campaigns by cost for these dates and match the figures. $action",
        ];
    }
}
