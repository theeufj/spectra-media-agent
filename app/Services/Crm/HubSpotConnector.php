<?php

namespace App\Services\Crm;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;

class HubSpotConnector implements CrmConnectorInterface
{
    protected string $accessToken;

    protected string $baseUrl = 'https://api.hubapi.com';

    private ?string $consentField;

    private ?string $currency;

    public function __construct(array $credentials)
    {
        $field = $credentials['consent_field'] ?? '';
        $this->consentField = is_string($field) && preg_match('/^[A-Za-z][A-Za-z0-9_]{0,79}$/D', $field) ? $field : null;
        $this->currency = $credentials['default_currency'] ?? null;
        $this->accessToken = $credentials['access_token'] ?? '';
    }

    public function getProvider(): string
    {
        return 'hubspot';
    }

    public function testConnection(): bool
    {
        try {
            $response = Http::withToken($this->accessToken)
                ->get("{$this->baseUrl}/crm/v3/objects/contacts", ['limit' => 1]);

            return $response->successful();
        } catch (\Throwable $e) {
            report($e);
            Log::debug('HubSpot connection test failed', ['error' => $e->getMessage()]);

            return false;
        }
    }

    public function fetchClosedLeads(\DateTimeInterface $since): array
    {
        $leads = [];
        $after = null;

        do {
            $params = [
                'limit' => 100,
                'properties' => ['dealname', 'amount', 'deal_currency_code', 'closedate', 'gclid', 'pipeline', 'dealstage', 'hs_analytics_source', 'hs_analytics_first_url', ...($this->consentField ? [$this->consentField] : [])],
                'filterGroups' => [[
                    'filters' => [
                        ['propertyName' => 'dealstage', 'operator' => 'EQ', 'value' => 'closedwon'],
                        ['propertyName' => 'closedate', 'operator' => 'GTE', 'value' => $since->getTimestamp() * 1000],
                    ],
                ]],
            ];

            if ($after) {
                $params['after'] = $after;
            }

            $response = Http::withToken($this->accessToken)
                ->post("{$this->baseUrl}/crm/v3/objects/deals/search", $params);

            if (! $response->successful()) {
                Log::warning('HubSpot fetchClosedLeads failed', ['status' => $response->status()]);
                throw new \RuntimeException('HubSpot sales sync was refused (HTTP '.$response->status().').');
            }

            $data = $response->json();
            foreach ($data['results'] ?? [] as $deal) {
                $props = $deal['properties'] ?? [];
                $firstUrl = $props['hs_analytics_first_url'] ?? '';

                // Extract click IDs from first URL
                $gclid = $this->extractParam($firstUrl, 'gclid') ?: ($props['gclid'] ?? null);
                $fbclid = $this->extractParam($firstUrl, 'fbclid');
                $msclid = $this->extractParam($firstUrl, 'msclid');

                $leads[] = [
                    'crm_lead_id' => (string) $deal['id'],
                    'conversion_name' => 'CRM Deal Won',
                    'conversion_value' => (float) ($props['amount'] ?? 0),
                    'conversion_time' => $props['closedate'] ? date('Y-m-d H:i:s', strtotime($props['closedate'])) : now()->toDateTimeString(),
                    'gclid' => $gclid,
                    'fbclid' => $fbclid,
                    'msclid' => $msclid,
                    'ad_measurement_consent' => in_array($props[$this->consentField ?? ''] ?? null, [true, 'true', 'granted'], true),
                    'currency_code' => $props['deal_currency_code'] ?? $this->currency,
                    'crm_data' => $props,
                ];
            }

            $after = $data['paging']['next']['after'] ?? null;
        } while ($after);

        return $leads;
    }

    /**
     * A bounded, read-only search for the agent ledger. No click IDs, contact
     * details or conversion uploads. Preserve exact decimal strings and require
     * an explicit total, even when no deals were won.
     *
     * @return list<\stdClass>
     */
    public function wonDeals(\DateTimeInterface $from, \DateTimeInterface $until): array
    {
        $query = [
            'limit' => 200,
            'properties' => ['amount', 'deal_currency_code', 'closedate', 'dealstage'],
            'filterGroups' => [[
                'filters' => [
                    ['propertyName' => 'dealstage', 'operator' => 'EQ', 'value' => 'closedwon'],
                    ['propertyName' => 'closedate', 'operator' => 'GTE', 'value' => (string) ($from->getTimestamp() * 1000)],
                    ['propertyName' => 'closedate', 'operator' => 'LT', 'value' => (string) ($until->getTimestamp() * 1000)],
                ],
            ]],
        ];
        $deals = [];
        $total = null;
        // Leave room for the final HTTP timeout and commit inside the queue job.
        $deadline = hrtime(true) + 50_000_000_000;
        do {
            if (hrtime(true) > $deadline) {
                throw new \UnexpectedValueException('HubSpot took too long to return the complete search.');
            }
            if (isset($query['after'])) {
                Sleep::for(210)->milliseconds();
            }
            $response = Http::withToken($this->accessToken)->withoutRedirecting()->connectTimeout(5)->timeout(15)
                ->post("{$this->baseUrl}/crm/v3/objects/deals/search", $query);
            if (! $response->ok()) {
                throw new \UnexpectedValueException('HubSpot refused the deal search (HTTP '.$response->status().').');
            }
            $data = $response->object();
            if (! is_int($data->total ?? null) || ! is_array($data->results ?? null)
                || isset($data->errors) || isset($data->status)
                || ($total !== null && $total !== $data->total) || $data->total < 0 || $data->total > 5000) {
                throw new \UnexpectedValueException('Expected a complete HubSpot search with up to 5,000 deals. Retry with a smaller date range.');
            }
            $total = $data->total;
            foreach ($data->results as $deal) {
                if (! is_object($deal) || ! is_string($deal->id ?? null) || ! ctype_digit($deal->id)
                    || isset($deals[$deal->id]) || ($deal->archived ?? false) !== false) {
                    throw new \UnexpectedValueException('HubSpot returned a duplicate or invalid deal.');
                }
                $deals[$deal->id] = $deal;
            }
            $next = $data->paging->next->after ?? null;
            if (isset($data->paging->next) && $next === null) {
                throw new \UnexpectedValueException('HubSpot omitted a pagination cursor.');
            }
            if ($next !== null) {
                if (! $data->results || count($deals) >= $total
                    || ! (is_int($next) || (is_string($next) && ctype_digit($next)))
                    || (int) $next <= ($query['after'] ?? 0)) {
                    throw new \UnexpectedValueException('HubSpot returned inconsistent pagination.');
                }
                $query['after'] = (int) $next;
            }
        } while ($next !== null);

        if (count($deals) !== $total) {
            throw new \UnexpectedValueException('HubSpot did not return the expected number of deals.');
        }
        // A different page order alone must never create a revision.
        ksort($deals, SORT_STRING);

        return array_values($deals);
    }

    public function getPipelineStages(): array
    {
        $response = Http::withToken($this->accessToken)
            ->get("{$this->baseUrl}/crm/v3/pipelines/deals");

        if (! $response->successful()) {
            return [];
        }

        $stages = [];
        foreach ($response->json()['results'] ?? [] as $pipeline) {
            foreach ($pipeline['stages'] ?? [] as $stage) {
                $stages[] = [
                    'id' => $stage['id'],
                    'label' => $pipeline['label'].' > '.$stage['label'],
                    'pipeline' => $pipeline['label'],
                ];
            }
        }

        return $stages;
    }

    protected function extractParam(string $url, string $param): ?string
    {
        if (! $url) {
            return null;
        }
        parse_str(parse_url($url, PHP_URL_QUERY) ?: '', $params);

        return $params[$param] ?? null;
    }
}
