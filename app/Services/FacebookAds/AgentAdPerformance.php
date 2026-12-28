<?php

namespace App\Services\FacebookAds;

use App\Models\EnabledPlatform;
use Carbon\CarbonPeriodImmutable;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Throwable;

/** Reporting only. Never use a Page token, the publishing application or a provider-supplied URL. */
final class AgentAdPerformance extends BaseFacebookAdsService
{
    private float $deadline;

    public static function configured(): bool
    {
        return EnabledPlatform::isEnabled('facebook')
            && self::validId(config('services.facebook.business_manager_id'))
            && filled(config('services.facebook.system_user_token'))
            && preg_match('/^v[1-9][0-9]*\.[0-9]+$/D', (string) config('services.facebook.graph_version'));
    }

    /** Keep the system credential out of URLs, logs and exception messages. */
    protected function get(string $endpoint, array $params = []): ?array
    {
        $remaining = (int) ($this->deadline - microtime(true));
        if ($remaining <= 0) {
            return null;
        }

        try {
            $response = Http::withToken((string) $this->accessToken)->acceptJson()->withoutRedirecting()
                ->connectTimeout(4)->timeout(min($remaining, 10))->get($this->getBaseUrl().$endpoint, $params);
            $body = $response->json();
            if (! $response->ok() || ! is_array($body) || isset($body['error'])) {
                return null;
            }
            if (str_ends_with($endpoint, '/insights')) {
                // The inherited cursor reader requires a complete list, including an explicit [] for no delivery.
                $json = $response->object();
                if (! is_array($json->data ?? null)
                    || (array_key_exists('paging', $body) && ! is_object($json->paging))
                    || (array_key_exists('next', $body['paging'] ?? [])
                        && (! is_string($body['paging']['next']) || empty($body['paging']['next'])))) {
                    return null;
                }
            }

            return $body;
        } catch (Throwable) {
            return null;
        }
    }

    /** @return array<string, list<array>> Complete snapshots keyed by local day. */
    public function days(string $account, string $goal, string $from, string $to): array
    {
        if (! self::configured() || $this->accessToken !== $this->getAccessToken() || ! self::validId($account) || FacebookCampaignMetrics::pixelEvent($goal) === null) {
            throw ValidationException::withMessages(['meta' => 'Check the managed Meta Ads configuration and conversion goal.']);
        }
        $this->deadline = microtime(true) + 35;
        $path = '/act_'.$account;
        $info = $this->get($path, ['fields' => 'id,account_id,business{id},currency,timezone_name']);
        $currency = $this->customer->billingCurrency();
        if (($info['id'] ?? null) !== 'act_'.$account || ($info['account_id'] ?? null) !== $account
            || ($info['business']['id'] ?? null) !== config('services.facebook.business_manager_id')
            || ($info['currency'] ?? null) !== $currency || ($info['timezone_name'] ?? null) !== ($this->customer->timezone ?: 'UTC')) {
            throw ValidationException::withMessages(['meta' => 'Verify Meta Ads system user access, account ownership, currency and business time zone.']);
        }

        $fields = 'account_id,account_currency,spend,clicks,impressions,date_start,date_stop';
        $params = [
            'time_range' => json_encode(['since' => $from, 'until' => $to], JSON_THROW_ON_ERROR),
            'time_increment' => 1, 'limit' => 500,
        ];
        $totals = $this->getAllPages($path.'/insights', $params + ['fields' => $fields, 'level' => 'account'], complete: $complete);
        if (! $complete) {
            self::invalid();
        }
        $campaigns = $this->getAllPages($path.'/insights', $params + ['fields' => $fields.',campaign_id,actions', 'level' => 'campaign'], complete: $complete);
        if (! $complete) {
            self::invalid();
        }

        $days = [];
        foreach (CarbonPeriodImmutable::create($from, $to) as $day) {
            $days[$day->toDateString()] = [];
        }

        $accounts = $detail = [];
        foreach ([$totals, $campaigns] as $level => $rows) {
            foreach ($rows as $row) {
                $day = $row['date_start'] ?? null;
                if (! is_string($day) || ! isset($days[$day]) || ($row['date_stop'] ?? null) !== $day
                    || ($row['account_id'] ?? null) !== $account || ($row['account_currency'] ?? null) !== $currency) {
                    self::invalid();
                }
                $data = self::counts($row);
                if ($level === 0) {
                    if (isset($accounts[$day])) {
                        self::invalid();
                    }
                    $accounts[$day] = $data;

                    continue;
                }
                $id = $row['campaign_id'] ?? null;
                if (! self::validId($id) || isset($detail[$day][$id]) || count($detail[$day] ?? []) >= 500) {
                    self::invalid();
                }
                $actions = array_key_exists('actions', $row) ? $row['actions'] : [];
                if (! is_array($actions) || ! array_is_list($actions) || ! array_all($actions, static fn ($v) => is_array($v) && is_string($v['action_type'] ?? null) && is_string($v['value'] ?? null))) {
                    self::invalid();
                }
                // A single exact website pixel event avoids counting both a roll-up and its underlying conversion.
                $amount = FacebookCampaignMetrics::pixelAmount($actions, $goal);
                if ($amount === null || ! preg_match('/^\d{1,10}(?:\.\d{1,6})?$/D', $amount)) {
                    self::invalid();
                }
                $detail[$day][$id] = ['campaign_id' => $id, 'conversions' => (float) $amount] + $data;
            }
        }

        foreach ($days as $date => $_) {
            $campaignRows = $detail[$date] ?? [];
            if (! isset($accounts[$date]) && ! $campaignRows) {
                continue;
            }
            if (! isset($accounts[$date])) {
                self::invalid();
            }
            foreach ($accounts[$date] as $key => $total) {
                if (array_sum(array_column($campaignRows, $key)) !== $total) {
                    self::invalid();
                }
            }
            if ($campaignRows) {
                ksort($campaignRows, SORT_STRING);
                $days[$date] = [$accounts[$date] + [
                    'source' => 'meta_ads', 'campaigns' => array_values($campaignRows),
                    'conversions' => round(array_sum(array_column($campaignRows, 'conversions')), 6),
                ]];
            }
        }

        return $days;
    }

    private static function counts(array $row): array
    {
        $spend = $row['spend'] ?? null;
        if (! is_string($spend) || ! preg_match('/^(\d{1,9})(?:\.(\d{1,2}))?$/D', $spend, $parts)) {
            self::invalid();
        }
        $data = ['spend_cents' => (int) $parts[1] * 100 + (int) str_pad($parts[2] ?? '', 2, '0')];
        foreach (['clicks', 'impressions'] as $key) {
            $number = $row[$key] ?? null;
            if (! is_string($number) || ! preg_match('/^\d{1,10}$/D', $number) || (int) $number > 2147483647) {
                self::invalid();
            }
            $data[$key] = (int) $number;
        }

        return $data;
    }

    private static function validId(mixed $id): bool
    {
        return is_string($id) && preg_match('/^[1-9]\d{0,24}$/D', $id);
    }

    private static function invalid(): never
    {
        throw ValidationException::withMessages(['meta' => 'Meta Ads returned incomplete or inconsistent daily figures. Retry when campaign totals match the account.']);
    }
}
