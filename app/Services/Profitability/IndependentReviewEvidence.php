<?php

namespace App\Services\Profitability;

use Illuminate\Support\Facades\Validator;

/** A closed set of browser-supplied measurements. No uploaded files, URLs or prior recommendations. */
final class IndependentReviewEvidence
{
    private const COUNTS = 'nullable|integer:strict|between:0,999999999';

    private const MONEY = 'nullable|integer:strict|between:0,99999999';

    private const CONVERSIONS = 'nullable|numeric:strict|between:0,999999999999';

    private const SAFE_TEXT = 'not_regex:~[<>\p{Cc}\p{Cf}@]|://|www\.|\b(?:gclid|fbclid|token|key|signature)=|(?:\d[\s().-]?){9,}~iu';

    private const TEXT = ['string', 'max:160', self::SAFE_TEXT];

    /** @param  array<string, string>  $facts */
    private function __construct(
        public readonly string $mode, public readonly array $facts, public readonly bool $verifyOnly,
    ) {}

    public static function from(array $body): ?self
    {
        $data = $body['evidence'] ?? null;
        if (($body['consent'] ?? null) !== true || count($body) !== 2 || ! is_array($data)) {
            return null;
        }

        $plan = ($data['mode'] ?? null) === 'plan';
        $fields = $plan ? 'priceSource,terms' : 'source,start,end,partial,shareKeywords,shareNotes,keywords';
        $rules = [
            'summary' => 'required|array:mode,currency,profile,values,'.$fields,
            'summary.mode' => 'required|string|in:plan,agency,agent',
            'summary.currency' => 'required|string|in:AUD,USD,GBP,NZD,CAD,EUR',
        ];
        foreach (($plan ? self::planRules() : self::campaignRules($data)) as $key => $rule) {
            $rules['summary.'.$key] = $rule;
        }

        if (Validator::make(['summary' => $data], $rules)->stopOnFirstFailure()->fails()) {
            return null;
        }

        return $plan ? self::plan($data) : self::campaign($data);
    }

    private static function planRules(): array
    {
        return [
            'priceSource' => 'required|string|in:manual,comparison,direct',
            'profile' => 'required|array:offer,market',
            'profile.offer' => ['required', ...self::TEXT],
            'profile.market' => ['required', ...self::TEXT],
            'values' => 'required|array:budget_cents,profit_cents,cpc_cents,lead_rate_bps,close_rate_bps',
            'values.budget_cents' => 'required|integer:strict|between:1,50000000',
            'values.profit_cents' => 'required|integer:strict|between:1,50000000',
            'values.cpc_cents' => 'required|integer:strict|between:1,1000000',
            'values.lead_rate_bps' => 'required|integer:strict|between:1,10000',
            'values.close_rate_bps' => 'required|integer:strict|between:1,10000',
            'terms' => 'present|array|list|max:3',
            'terms.*' => ['required', ...self::TEXT],
        ];
    }

    private static function campaignRules(array $data): array
    {
        $labels = ($data['shareKeywords'] ?? false) === true && ($data['source'] ?? null) === 'keyword';
        $notes = ($data['shareNotes'] ?? false) === true;
        $rules = [
            'source' => 'required|string|in:manual,campaign,summary,keyword,search term,landing page',
            'partial' => 'required|boolean:strict',
            'shareNotes' => 'required|boolean:strict',
            'shareKeywords' => 'required|boolean:strict',
            'start' => 'nullable|required_with:summary.end|date_format:Y-m-d',
            'end' => 'nullable|required_with:summary.start|date_format:Y-m-d|after_or_equal:summary.start',
            'profile' => 'present|array:model,offer,market,win,timezone,changeDate,expected,goal,tracking,change,approval'.($notes ? ',notes' : ''),
            'profile.model' => 'nullable|string|in:subscription,service,store,other',
            'profile.changeDate' => 'nullable|date_format:Y-m-d',
            'profile.goal' => 'nullable|string|in:Page view,Enquiry,Demo or signup,Qualified lead,Paid sale,Mixed actions',
            'profile.tracking' => 'nullable|string|in:Gaps found,Checked',
            'profile.change' => 'nullable|string|in:Bids,Budget,Keywords,Ads or sitelinks,Targeting,Conversion tracking,No changes',
            'profile.approval' => 'nullable|string|in:Within approval,Owner requested,Outside approval,Awaiting evidence',
            'profile.notes' => ['nullable', 'string', 'max:500', self::SAFE_TEXT],
            'values' => 'required|array:spend,clicks,impressions,conversions,leads,sales,profit,fees,cap,limit,sitelinks,visits,sitelinkSpend,payback',
            'values.spend' => 'required|integer:strict|between:0,999999999999',
            'values.clicks' => 'required|integer:strict|between:0,999999999',
            'values.impressions' => 'nullable|integer:strict|between:0,9007199254740991',
            'values.conversions' => self::CONVERSIONS,
            'keywords' => 'present|array|list|max:'.($labels ? 5 : 1),
            'keywords.*' => 'required|array:spend,clicks,impressions,conversions'.($labels ? ',label' : ''),
            'keywords.*.label' => ['sometimes', 'required', ...self::TEXT],
            'keywords.*.spend' => 'required|integer:strict|between:0,999999999999',
            'keywords.*.clicks' => 'required|integer:strict|between:0,999999999',
            'keywords.*.impressions' => 'nullable|integer:strict|between:0,9007199254740991',
            'keywords.*.conversions' => self::CONVERSIONS,
        ];
        foreach (['offer', 'market', 'win', 'timezone', 'expected'] as $key) {
            $rules['profile.'.$key] = ['nullable', ...self::TEXT];
        }
        foreach (['leads', 'sales', 'sitelinks', 'visits', 'payback'] as $key) {
            $rules['values.'.$key] = self::COUNTS;
        }
        foreach (['profit', 'fees', 'cap', 'limit', 'sitelinkSpend'] as $key) {
            $rules['values.'.$key] = self::MONEY;
        }

        return $rules;
    }

    private static function money(string $currency, ?int $cents): string
    {
        return $cents === null ? 'unknown' : $currency.' '.number_format(intdiv($cents, 100)).'.'.str_pad((string) ($cents % 100), 2, '0', STR_PAD_LEFT);
    }

    private static function plan(array $data): self
    {
        $p = $data['profile'];
        $v = $data['values'];
        $money = fn (int $cents) => self::money($data['currency'], $cents);
        $rate = $v['lead_rate_bps'] * $v['close_rate_bps'];
        $ceiling = intdiv($v['profit_cents'] * $rate, 100000000);
        $basis = match ($data['priceSource']) {
            'direct' => 'historical full-offer price',
            'comparison' => 'related search only, full offer price unknown',
            default => 'manual estimate, no confirmed market price',
        };
        $facts = [
            'offer' => $p['offer'].' · '.$p['market'],
            'scenario' => 'Monthly planning example, no actuals. Budget '.$money($v['budget_cents']).', click cost '.$money($v['cpc_cents']).' ('.$basis.').',
            'assumptions' => 'Gross profit per sale '.$money($v['profit_cents']).', '.($v['lead_rate_bps'] / 100).'% clicks to leads, '.($v['close_rate_bps'] / 100).'% leads to sales. Fees unknown.',
            'break_even' => 'Media only. Break-even per click '.$money($ceiling).'. About '.number_format((int) ceil(100000000 / $rate)).' clicks per expected sale. No delivery forecast supplied.',
        ];
        if ($data['terms']) {
            $facts['suggestions'] = 'Proposed searches, demand unconfirmed. '.implode(' · ', $data['terms']);
        }

        return new self('plan', $facts, $v['cpc_cents'] >= $ceiling || $data['priceSource'] !== 'direct');
    }

    private static function quantity(int|float|null $value, string $label): string
    {
        return ($value ?? 'unknown').' '.$label.($value == 1 ? '' : 's');
    }

    private static function campaign(array $data): ?self
    {
        $p = $data['profile'];
        $v = $data['values'];
        $source = $data['source'];
        $partial = $data['partial'];
        $breakdown = in_array($source, ['keyword', 'search term', 'landing page'], true);
        if ((! $breakdown && ($partial || $data['keywords'])) || ($data['shareKeywords'] && $source !== 'keyword')
            || ($v['sitelinks'] ?? 0) > $v['clicks'] || ($v['sitelinkSpend'] ?? 0) > $v['spend']
            || (($v['sitelinkSpend'] ?? 0) > 0 && ($v['sitelinks'] ?? $v['clicks']) === 0)
            || array_sum(array_column($data['keywords'], 'spend')) > $v['spend']
            || array_sum(array_column($data['keywords'], 'clicks')) > $v['clicks']) {
            return null;
        }
        $money = fn (?int $cents) => self::money($data['currency'], $cents);
        $date = isset($data['start']) ? $data['start'].' to '.$data['end'] : 'Dates unknown';
        $scope = $source === 'manual' ? 'Manual figures' : 'Google Ads '.$source.' export';
        $scope .= $partial ? ' · Partial rows only, totals unverified' : ($breakdown ? ' · Owner matched totals' : '');
        $clicks = $v['clicks'];
        $spend = $v['spend'];
        $sales = $v['sales'] ?? null;
        $fees = $v['fees'] ?? null;
        $profit = $v['profit'] ?? null;
        $cap = $v['cap'] ?? null;
        $facts = [
            'scope' => $scope.'. '.trim($date.' '.($p['timezone'] ?? '')).'.',
            'traffic' => ucfirst(self::quantity($v['impressions'] ?? null, 'impression')).', '.self::quantity($clicks, 'click').', '.$money($spend).' spent. Average CPC '.($clicks ? $money((int) round($spend / $clicks)) : 'undefined').'.',
            'tracking' => 'Google Ads conversions '.($v['conversions'] ?? 'unknown').'. Bidding goal '.($p['goal'] ?? 'unknown').'. Destination tracking '.($p['tracking'] ?? 'unchecked').'.',
            'outcomes' => 'Owner-reported qualified leads '.($v['leads'] ?? 'unknown').', new paying customers '.($sales ?? 'unknown').'. No payment register supplied.',
            'margin' => 'Gross profit per customer '.$money($profit).'. Payback days '.($v['payback'] ?? 'unknown').'. Fees '.$money($fees).'.',
            'limits' => 'Approved period spend '.$money($cap).'. Agreed click price '.$money($v['limit'] ?? null).'. Individual bids unverified.',
        ];
        foreach (['model' => 'Business model', 'offer' => 'Offer', 'market' => 'Target market', 'win' => 'Success criterion', 'expected' => 'Expected result', 'notes' => 'Aggregate notes'] as $key => $label) {
            if (! empty($p[$key])) {
                $facts[$key] = 'Owner · '.$label.' · '.$p[$key];
            }
        }
        if (isset($p['change']) || isset($p['changeDate']) || isset($p['approval'])) {
            $facts['change'] = 'Reported change · '.($p['change'] ?? 'unspecified').' · '.($p['changeDate'] ?? 'date unknown').' · '.($p['approval'] ?? 'approval unknown').'. No platform change history supplied.';
        }
        if (isset($v['sitelinks']) || isset($v['visits']) || isset($v['sitelinkSpend'])) {
            $cost = $v['sitelinkSpend'] ?? null;
            $share = $cost !== null && $spend ? ' ('.number_format(100 * $cost / $spend, 1).'% of reported spend)' : '';
            $facts['destinations'] = 'Owner · '.self::quantity($v['sitelinks'] ?? null, 'sitelink click').' costing '.$money($cost).$share.'. Visible visits '.($v['visits'] ?? 'unknown').'.';
        }
        foreach ($data['keywords'] as $i => $group) {
            $facts['group_'.($i + 1)] = ucfirst($source).' · '.($group['label'] ?? 'name withheld').' · '.self::quantity($group['clicks'], 'click').', '.$money($group['spend'])
                .($spend ? ' ('.number_format(100 * $group['spend'] / $spend, 1).'% of reported spend)' : '')
                .', '.self::quantity($group['impressions'] ?? null, 'impression').' and '.self::quantity($group['conversions'] ?? null, 'platform conversion').'.';
        }
        $covered = false;
        if (! $partial && $profit !== null && $fees !== null && $sales !== null) {
            $cost = $spend + $fees;
            $required = $profit ? intdiv($cost + $profit - 1, $profit) : null;
            $covered = $required !== null && $sales >= $required && $sales > 0;
            $facts['economics'] = 'Spend including fees '.$money($cost).'. Cost per paying customer '.($sales ? $money((int) round($cost / $sales)) : 'undefined').'. Customers needed to cover cost '.($required ?? 'undefined at zero margin').'.';
        }
        $verify = $partial || ! $covered || ! $clicks || $cap === null || $spend > $cap
            || ($p['tracking'] ?? null) !== 'Checked' || ($p['approval'] ?? null) === 'Outside approval';

        return new self($data['mode'], $facts, $verify);
    }
}
