<?php

namespace Tests\Unit\GoogleAds;

use App\Models\Campaign;
use App\Models\Customer;
use App\Services\GoogleAds\KeywordResearch\MeasureKeywordTrial;
use Carbon\CarbonImmutable;
use Google\Ads\GoogleAds\V26\Common\Metrics;
use Google\Ads\GoogleAds\V26\Common\Segments;
use Google\Ads\GoogleAds\V26\Enums\AdNetworkTypeEnum\AdNetworkType;
use Google\Ads\GoogleAds\V26\Resources\AdGroupCriterion;
use Google\Ads\GoogleAds\V26\Resources\Campaign as GoogleCampaign;
use Google\Ads\GoogleAds\V26\Resources\Customer as GoogleCustomer;
use Google\Ads\GoogleAds\V26\Services\GoogleAdsRow;
use Tests\TestCase;

class MeasureKeywordTrialTest extends TestCase
{
    private const CAMPAIGN = 'customers/1234567890/campaigns/11';

    private const ORIGINAL = 'customers/1234567890/adGroupCriteria/20~100';

    private const FIRST = 'customers/1234567890/adGroupCriteria/20~101';

    private const SECOND = 'customers/1234567890/adGroupCriteria/20~102';

    private Campaign $campaign;

    private TrialMeasurementFixture $reporter;

    private CarbonImmutable $from;

    private CarbonImmutable $until;

    protected function setUp(): void
    {
        parent::setUp();
        $this->from = CarbonImmutable::parse('2026-12-17T01:37:25Z');
        $this->until = CarbonImmutable::parse('2026-12-18 00:30:00', 'Australia/Sydney');
        $this->travelTo($this->until);

        $customer = new Customer(['google_ads_customer_id' => '123-456-7890']);
        $customer->id = 7;
        $this->campaign = new Campaign(['customer_id' => 7, 'google_ads_campaign_id' => '11',
            'search_delivery_state' => ['repair' => ['purpose' => 'bounded_expansion',
                'started_at' => $this->from->toIso8601String(), 'errors' => [],
                'baseline_keyword_resources' => [self::ORIGINAL], 'added_keywords' => [
                    ['resource' => self::FIRST], ['resource' => self::SECOND],
                ]]]]);
        $this->campaign->setRelation('customer', $customer);
        $this->reporter = new TrialMeasurementFixture($customer);
    }

    private function measure(array $resources = [self::FIRST, self::SECOND]): array
    {
        return $this->reporter->measure($this->campaign, $resources, $this->from, $this->until);
    }

    private function row(string $resource, string $date, int $impressions, int $clicks, int $micros): GoogleAdsRow
    {
        return new GoogleAdsRow([
            'campaign' => new GoogleCampaign(['resource_name' => self::CAMPAIGN]),
            'customer' => new GoogleCustomer(['time_zone' => 'Australia/Sydney']),
            'ad_group_criterion' => new AdGroupCriterion(['resource_name' => $resource]),
            'segments' => new Segments(['date' => $date, 'ad_network_type' => AdNetworkType::SEARCH]),
            'metrics' => new Metrics(['impressions' => $impressions, 'clicks' => $clicks, 'cost_micros' => $micros]),
        ]);
    }

    public function test_reports_the_trial_resources_only_through_the_partial_account_day(): void
    {
        $before = $this->campaign->getAttributes();
        $this->reporter->data = [
            $this->row(self::FIRST, '2026-12-17', 4, 1, 4_400_000),
            $this->row(self::FIRST, '2026-12-18', 2, 1, 2_700_001),
            $this->row(self::SECOND, '2026-12-18', 1, 0, 0),
        ];
        $result = $this->measure();

        $this->assertSame('measured', $result['status']);
        $this->assertSame('2026-12-17T12:37:25+11:00', $result['from']);
        $this->assertSame('2026-12-18T00:30:00+11:00', $result['until']);
        $this->assertStringContainsString('Reporting can lag', $result['note']);
        $this->assertSame(['impressions' => 6, 'clicks' => 2, 'cost_micros' => 7_100_001], $result['by_resource'][self::FIRST]);
        $this->assertSame(['impressions' => 1, 'clicks' => 0, 'cost_micros' => 0], $result['by_resource'][self::SECOND]);
        $this->assertSame(7, $result['impressions']);
        $this->assertSame(2, $result['clicks']);
        $this->assertSame(7_100_001, $result['cost_micros']);
        $this->assertCount(1, $this->reporter->queries);
        [$account, $query] = $this->reporter->queries[0];
        $this->assertSame('1234567890', $account);
        $this->assertStringContainsString("FROM keyword_view WHERE campaign.resource_name = '".self::CAMPAIGN."'", $query);
        $this->assertStringContainsString("ad_group_criterion.resource_name IN ('".self::FIRST."', '".self::SECOND."')", $query);
        $this->assertStringContainsString("segments.date BETWEEN '2026-12-17' AND '2026-12-18'", $query);
        $this->assertStringContainsString('segments.ad_network_type = SEARCH', $query);
        $this->assertStringNotContainsString('segments.hour', $query);
        $this->assertSame($before, $this->campaign->getAttributes());
    }

    public function test_only_a_successful_read_can_report_zero_and_partial_results_are_discarded(): void
    {
        $empty = $this->measure();
        $this->assertSame('measured', $empty['status']);
        $this->assertSame(0, $empty['impressions']);
        $this->assertSame(0, $empty['by_resource'][self::SECOND]['clicks']);
        $this->reporter->data = [$this->row(self::FIRST, '2026-12-17', 4, 1, 700_000)];
        $this->reporter->failAfterRows = true;
        $failed = $this->measure();
        $this->assertSame('unavailable', $failed['status']);
        $this->assertNull($failed['impressions']);
        $this->assertNull($failed['clicks']);
        $this->assertNull($failed['cost_micros']);
        $this->assertSame([], $failed['by_resource']);
    }

    public function test_unverified_or_cross_account_inputs_never_reach_google(): void
    {
        $state = $this->campaign->search_delivery_state;
        foreach ([[], [self::ORIGINAL], [self::FIRST, self::FIRST], ['customers/999/adGroupCriteria/20~101'],
            [self::FIRST."' OR TRUE"], [self::FIRST, self::SECOND, self::ORIGINAL, self::FIRST]] as $resources) {
            $state['repair']['added_keywords'] = array_map(fn ($resource) => ['resource' => $resource], $resources);
            $this->campaign->search_delivery_state = $state;
            $this->assertSame('unavailable', $this->measure($resources)['status']);
        }
        $state['repair']['added_keywords'] = [['resource' => self::FIRST], ['resource' => self::SECOND]];
        $this->campaign->search_delivery_state = $state;
        $this->assertSame('unavailable', $this->measure([self::FIRST])['status']);
        $this->assertSame('unavailable', $this->reporter->measure($this->campaign, [self::FIRST, self::SECOND],
            $this->from->subDay(), $this->until)['status']);
        $this->campaign->google_ads_campaign_id = 'customers/999/campaigns/11';
        $this->assertSame('unavailable', $this->measure()['status']);
        $this->campaign->google_ads_campaign_id = self::CAMPAIGN;
        $this->campaign->customer_id = 8;
        $this->assertSame('unavailable', $this->measure()['status']);
        $this->assertSame([], $this->reporter->queries);
    }

    public function test_unexpected_scope_duplicate_or_missing_metrics_cannot_be_attributed_to_the_trial(): void
    {
        $first = $this->row(self::FIRST, '2026-12-17', 1, 0, 0);
        foreach (['duplicate', 'campaign', 'network', 'time_zone', 'date', 'resource', 'metrics', 'cost'] as $case) {
            $row = $this->row(self::FIRST, '2026-12-18', 2, 1, 1_000_000);
            match ($case) {
                'duplicate' => $row = $first,
                'campaign' => $row->getCampaign()->setResourceName('customers/1234567890/campaigns/22'),
                'network' => $row->getSegments()->setAdNetworkType(AdNetworkType::SEARCH_PARTNERS),
                'time_zone' => $row->getCustomer()->setTimeZone('UTC'),
                'date' => $row->getSegments()->setDate('2026-12-16'),
                'resource' => $row->getAdGroupCriterion()->setResourceName(self::ORIGINAL),
                'metrics' => $row->getMetrics()->clearClicks(),
                'cost' => $row->getMetrics()->setCostMicros(-1),
            };
            $this->reporter->data = [$first, $row];
            $result = $this->measure();
            $this->assertSame('unavailable', $result['status'], $case);
            $this->assertNull($result['impressions']);
            $this->assertSame([], $result['by_resource']);
        }
    }
}

class TrialMeasurementFixture extends MeasureKeywordTrial
{
    public array $queries = [];

    public array $data = [];

    public bool $failAfterRows = false;

    public function __construct(Customer $customer)
    {
        $this->customer = $customer;
    }

    protected function rows(string $customerId, string $query): iterable
    {
        $this->queries[] = [$customerId, $query];
        yield from $this->data;
        if ($this->failAfterRows) {
            throw new \Error('Simulated page failure');
        }
    }
}
