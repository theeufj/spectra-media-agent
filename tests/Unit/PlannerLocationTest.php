<?php

namespace Tests\Unit;

use App\Services\GoogleAds\BaseGoogleAdsService;
use App\Services\GoogleAds\PlannerLocation;
use Google\Ads\GoogleAds\Lib\V26\GoogleAdsClient;
use Google\Ads\GoogleAds\V26\Enums\GeoTargetConstantStatusEnum\GeoTargetConstantStatus;
use Google\Ads\GoogleAds\V26\Resources\GeoTargetConstant;
use Google\Ads\GoogleAds\V26\Services\Client\GeoTargetConstantServiceClient;
use Google\Ads\GoogleAds\V26\Services\GeoTargetConstantSuggestion;
use Google\Ads\GoogleAds\V26\Services\SuggestGeoTargetConstantsResponse;
use Google\ApiCore\Testing\MockStatus;
use Google\ApiCore\Testing\MockTransport;
use Google\Auth\Credentials\InsecureCredentials;
use Google\Rpc\Code;
use PHPUnit\Framework\TestCase;

class PlannerLocationTest extends TestCase
{
    private MockTransport $transport;

    private PlannerLocation $resolver;

    protected function setUp(): void
    {
        parent::setUp();
        $this->transport = new MockTransport;
        $service = new GeoTargetConstantServiceClient(['transport' => $this->transport,
            'credentials' => new InsecureCredentials, 'disableRetries' => true]);
        $client = $this->createMock(GoogleAdsClient::class);
        $client->method('getGeoTargetConstantServiceClient')->willReturn($service);
        $this->resolver = (new \ReflectionClass(PlannerLocation::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(BaseGoogleAdsService::class, 'client'))->setValue($this->resolver, $client);
    }

    private function suggest(array ...$rows): void
    {
        $suggestions = [];
        foreach ($rows as $row) {
            [$country, $name, $id] = $row;
            $suggestions[] = new GeoTargetConstantSuggestion(['geo_target_constant' => new GeoTargetConstant([
                'resource_name' => 'geoTargetConstants/'.$id, 'name' => explode(',', $name)[0],
                'country_code' => $country, 'canonical_name' => $name,
                'status' => $row[3] ?? GeoTargetConstantStatus::ENABLED,
            ])]);
        }
        $this->transport->addResponse(new SuggestGeoTargetConstantsResponse([
            'geo_target_constant_suggestions' => $suggestions,
        ]), new MockStatus(Code::OK));
    }

    public function test_explicit_countries_and_ambiguous_state_codes_never_need_a_lookup(): void
    {
        foreach (['Australia' => 2036, 'United States' => 2840, 'New Zealand' => 2554, 'Canada' => 2124] as $name => $id) {
            $this->assertSame(['name' => $name, 'resource' => 'geoTargetConstants/'.$id],
                $this->resolver->resolve(' '.strtoupper($name).' '));
        }
        $this->assertSame('United States', $this->resolver->resolve('US')['name']);
        foreach (['CA', 'IN', 'IL', 'Brisbane, CA', 'WA, Australia', '', 'Sydney,'] as $name) {
            $this->assertNull($this->resolver->resolve($name));
        }
        $this->assertSame([], $this->transport->popReceivedCalls());
    }

    public function test_country_qualified_city_is_constrained_and_never_widens_to_the_country(): void
    {
        $this->suggest(['CA', 'Sydney,Nova Scotia,Canada', 111], ['AU', 'Sydney,New South Wales,Australia', 222]);
        $this->assertSame(['name' => 'Sydney, New South Wales, Australia', 'resource' => 'geoTargetConstants/222'],
            $this->resolver->resolve('Sydney, Australia'));
        $request = $this->transport->popReceivedCalls()[0]->getRequestObject();
        $this->assertSame('AU', $request->getCountryCode());
        $this->assertSame('en', $request->getLocale());
        $this->assertSame(['Sydney'], iterator_to_array($request->getLocationNames()->getNames()));

        $this->suggest(['AU', 'Sydney,New South Wales,Australia', 222]);
        $this->assertNull($this->resolver->resolve('Sydney, Victoria, Australia'));
    }

    public function test_unqualified_place_requires_one_distinct_exact_enabled_match(): void
    {
        $brisbane = ['AU', 'Brisbane,Queensland,Australia', 333];
        $this->suggest($brisbane, $brisbane, ['AU', 'Brisbane City,Queensland,Australia', 444],
            ['US', 'Brisbane,California,United States', 555, GeoTargetConstantStatus::REMOVAL_PLANNED]);
        $this->assertSame(['name' => 'Brisbane, Queensland, Australia', 'resource' => 'geoTargetConstants/333'],
            $this->resolver->resolve('brisbane'));
        $this->assertFalse($this->transport->popReceivedCalls()[0]->getRequestObject()->hasCountryCode());

        $this->suggest($brisbane, ['US', 'Brisbane,California,United States', 555]);
        $this->assertNull($this->resolver->resolve('Brisbane'));
        $this->suggest($brisbane);
        $this->assertNull($this->resolver->resolve('Brisban'));
        $this->suggest();
        $this->assertNull($this->resolver->resolve('Unknown Place, Australia'));
    }
}
