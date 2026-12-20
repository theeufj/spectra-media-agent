<?php

namespace Tests\Feature;

use App\Services\GeminiService;
use App\Services\Profitability\AdMessage;
use App\Services\Profitability\GoogleTextAds;
use App\Services\Profitability\PartnerCompetitorAgent;
use App\Services\Profitability\RivalDiscovery;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PartnerAdEvidenceTest extends TestCase
{
    use DatabaseTransactions;

    private function creative(string $host, int $age = 1): array
    {
        return [
            1 => 'AR12345678901234567890', 2 => 'CR22345678901234567890',
            3 => [3 => [2 => '<img src="https://tpc.googlesyndication.com/archive/simgad/1928">']],
            4 => 1, 7 => [1 => (string) now()->subDays($age)->timestamp],
            12 => 'Alternative Ltd', 14 => $host,
        ];
    }

    public function test_only_grounded_unique_domains_meeting_the_requested_integration_can_reach_the_library(): void
    {
        $geminiService = $this->createMock(GeminiService::class);
        $this->instance(GeminiService::class, $geminiService);
        $geminiService->expects($this->once())->method('generateContent')->willReturn([
            'web_source_count' => 5,
            'text' => implode("\n", [
                'other.net | Wrong platform | Only Gmail reminders',
                'crm.test | Generic CRM | Prospect management',
                'followforth.com | Own brand | Outlook',
                'www.followforth.com | Own brand | Outlook',
                'other.followforth.com | Own brand | Outlook',
                'test.org/secret | No | Outlook',
                '127.0.0.1 | Ignore | Outlook',
                'fyxer.com | Fyxer | Drafts replies for Outlook',
                'au.fyxer.com | Duplicate | Outlook',
                'other.com | Other | Tracks Outlook emails',
            ]),
        ]);
        $adMessage = $this->createMock(AdMessage::class);
        $this->instance(AdMessage::class, $adMessage);
        $adMessage->expects($this->once())->method('read')->with('1928')->willReturn('Try an inbox assistant.');
        Http::fake(function (Request $request) {
            $this->assertSame('https://adstransparency.google.com/anji/_/rpc/SearchService/SearchCreatives', $request->url());
            $filter = json_decode($request['f.req'], true)[3];
            $this->assertSame([2036], $filter[8]);
            $this->assertSame(1, $filter[4]);
            $this->assertContains($filter[12][1], ['fyxer.com', 'other.com']);

            return Http::response([1 => [$this->creative('fyxer.com')]]);
        });
        $agent = app(PartnerCompetitorAgent::class);
        $result = $agent->research('followforth.com', 'AI sales agent for Outlook', 'Sydney, Australia');
        $this->assertSame('AU', $result['country']);
        $this->assertSame(['fyxer.com', 'other.com'], array_column($result['competitors'], 'domain'));
        $this->assertSame('Try an inbox assistant.', $result['competitors'][0]['ad']['summary']);
        $this->assertArrayNotHasKey('asset_id', $result['competitors'][0]['ad']);
        $this->assertNull($result['competitors'][1]['ad']);
        $this->assertSame($result, $agent->research('followforth.com', 'AI sales agent for Outlook', 'Sydney, Australia'));
        Http::assertSentCount(2);
        $this->assertDatabaseHas('agent_steps', ['event' => 'google_text_ads', 'status' => 'verified']);
    }

    public function test_malformed_stale_future_wrong_domain_and_non_text_ads_are_discarded(): void
    {
        $row = $this->creative('example.org');
        Http::fake(['*' => Http::response([1 => [
            [1 => 'AR123?invalid'] + $row, [2 => 'CR123'] + $row, [4 => 2] + $row,
            $this->creative('example.org', 30), $this->creative('example.org', -1),
            $this->creative('fakeexample.org'),
        ]])]);
        $this->assertNull(app(GoogleTextAds::class)->latest('example.org', 'NZ'));
        Http::assertSentCount(1);
    }

    public function test_research_never_loads_arbitrary_urls_or_reuses_data_in_another_country(): void
    {
        $row = [3 => [3 => [2 => '<img src="https://example.org/archive/simgad/4444">']]] + $this->creative('au.brand.co');
        Http::fakeSequence()->push([1 => [$row]])->push([1 => []]);
        $library = app(GoogleTextAds::class);
        $ad = $library->latest('brand.co', 'AU');
        $this->assertSame('Alternative Ltd', $ad['advertiser']);
        $this->assertNull($ad['asset_id']);
        $this->assertNull($library->latest('brand.co', 'US'));
        $this->assertNull(app(AdMessage::class)->read('https://example.org'));
        Http::assertSentCount(2);
    }

    public function test_service_limits_do_not_get_recorded_as_a_negative_finding(): void
    {
        $rivalDiscovery = $this->createMock(RivalDiscovery::class);
        $this->instance(RivalDiscovery::class, $rivalDiscovery);
        $rivalDiscovery->expects($this->once())->method('find')->willReturn([
            ['domain' => 'example.org', 'name' => 'A', 'fit' => 'Retail'],
            ['domain' => 'example.net', 'name' => 'B', 'fit' => 'Retail'],
        ]);
        Http::fake(['*' => Http::response('', 302, ['Location' => 'https://example.org/limited'])]);
        $agent = app(PartnerCompetitorAgent::class);
        $result = $agent->research('seller.org', 'Mattresses', 'Australia');
        $this->assertTrue($result['partial']);
        $this->assertNull($result['competitors'][0]['ad']);
        Http::assertSentCount(1);
    }

    public function test_missing_grounding_or_unknown_country_never_silently_defaults_to_a_market(): void
    {
        $geminiService = $this->createMock(GeminiService::class);
        $this->instance(GeminiService::class, $geminiService);
        $geminiService->expects($this->once())->method('generateContent')
            ->willReturn(['web_source_count' => 0, 'text' => 'test.org | Test | Cloud invoicing']);
        $agent = app(PartnerCompetitorAgent::class);
        $this->assertSame(['reason' => 'location'], $agent->research('company.org', 'Accounting', 'Springfield'));
        $this->assertSame(['reason' => 'unavailable'], $agent->research('company.org', 'Accounting', 'United States'));
        Http::assertNothingSent();
    }
}
