<?php

namespace Tests\Feature;

use App\Models\Campaign;
use App\Models\Customer;
use App\Services\GoogleAds\CommonServices\ReadMinedKeyword;
use Google\Ads\GoogleAds\V26\Common\KeywordInfo;
use Google\Ads\GoogleAds\V26\Enums\AdGroupCriterionStatusEnum\AdGroupCriterionStatus;
use Google\Ads\GoogleAds\V26\Enums\AdGroupStatusEnum\AdGroupStatus;
use Google\Ads\GoogleAds\V26\Enums\CampaignCriterionStatusEnum\CampaignCriterionStatus;
use Google\Ads\GoogleAds\V26\Enums\CampaignStatusEnum\CampaignStatus;
use Google\Ads\GoogleAds\V26\Enums\CriterionTypeEnum\CriterionType;
use Google\Ads\GoogleAds\V26\Enums\KeywordMatchTypeEnum\KeywordMatchType;
use Google\Ads\GoogleAds\V26\Resources\AdGroup;
use Google\Ads\GoogleAds\V26\Resources\AdGroupCriterion;
use Google\Ads\GoogleAds\V26\Resources\Campaign as RemoteCampaign;
use Google\Ads\GoogleAds\V26\Resources\CampaignCriterion;
use Google\Ads\GoogleAds\V26\Services\GoogleAdsRow;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class GoogleMinedKeywordReadbackTest extends TestCase
{
    use DatabaseTransactions;

    public static function scopes(): array
    {
        return [
            'ad group positive' => [false, 'customers/123/adGroups/7', 'customers/123/adGroupCriteria/7~9'],
            'campaign negative' => [true, 'customers/123/campaigns/4', 'customers/123/campaignCriteria/4~9'],
        ];
    }

    #[DataProvider('scopes')]
    public function test_exact_criterion_is_required_in_the_expected_scope(bool $negative, string $target, string $resource): void
    {
        $customer = Customer::factory()->create(['is_sandbox' => false, 'google_ads_customer_id' => '123']);
        $campaign = Campaign::factory()->create(['customer_id' => $customer->id, 'google_ads_campaign_id' => '4']);
        $reader = new class($customer) extends ReadMinedKeyword
        {
            public array $records = [];

            public array $queries = [];

            protected function rows(string $customerId, string $query): iterable
            {
                $this->queries[] = [$customerId, $query];

                return $this->records;
            }
        };
        $keyword = new KeywordInfo(['text' => 'Marketing', 'match_type' => KeywordMatchType::EXACT]);
        $criteria = ['resource_name' => $resource, 'type' => CriterionType::KEYWORD, 'negative' => $negative, 'keyword' => $keyword];
        $criterion = $negative
            ? new CampaignCriterion($criteria + ['status' => CampaignCriterionStatus::ENABLED])
            : new AdGroupCriterion($criteria + ['status' => AdGroupCriterionStatus::ENABLED]);
        $parent = new RemoteCampaign(['resource_name' => 'customers/123/campaigns/4', 'status' => CampaignStatus::ENABLED]);
        $row = new GoogleAdsRow(['campaign' => $parent]);
        if ($negative) {
            $row->setCampaignCriterion($criterion);
        } else {
            $row->setAdGroup(new AdGroup(['resource_name' => $target, 'status' => AdGroupStatus::ENABLED]));
            $row->setAdGroupCriterion($criterion);
        }
        $matches = fn () => $reader->matches($campaign, $target, $resource, 'marketing', KeywordMatchType::EXACT, $negative);
        $this->assertFalse($reader->matches($campaign, $target, str_replace('123/', '456/', $resource), 'marketing', KeywordMatchType::EXACT, $negative));
        $this->assertFalse($reader->matches($campaign, $target, $resource."' OR 1=1", 'marketing', KeywordMatchType::EXACT, $negative));
        $this->assertSame(0, count($reader->queries));
        $this->assertFalse($matches());
        $reader->records = [$row, $row];
        $this->assertFalse($matches());
        $reader->records = [$row];
        $this->assertTrue($matches());
        $this->assertSame('123', $reader->queries[0][0]);
        $this->assertStringContainsString('campaign.id = 4 AND '.($negative ? 'campaign_criterion' : 'ad_group_criterion').".resource_name = '{$resource}'", $reader->queries[0][1]);

        $keyword->setMatchType(KeywordMatchType::BROAD);
        $this->assertFalse($matches());
        $keyword->setMatchType(KeywordMatchType::EXACT)->setText('another word');
        $this->assertFalse($matches());
        $keyword->setText('marketing');
        $criterion->setNegative(! $negative);
        $this->assertFalse($matches());
        $criterion->setNegative($negative)->setResourceName($resource.'8');
        $this->assertFalse($matches());
        $criterion->setResourceName($resource);
        $parent->setResourceName('customers/123/campaigns/5');
        $this->assertFalse($matches());
        $parent->setResourceName('customers/123/campaigns/4');
        if (! $negative) {
            $row->getAdGroup()->setStatus(AdGroupStatus::PAUSED);
            $this->assertFalse($matches());
            $row->getAdGroup()->setStatus(AdGroupStatus::ENABLED);
        }
        $this->assertTrue($matches());
        $criterion->setStatus($negative ? CampaignCriterionStatus::REMOVED : AdGroupCriterionStatus::PAUSED);
        $this->assertFalse($matches());
    }
}
