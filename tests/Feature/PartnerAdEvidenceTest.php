<?php

namespace Tests\Feature;

use App\Services\GeminiService;
use App\Services\Profitability\AdMessage;
use App\Services\Profitability\GoogleTextAds;
use App\Services\Profitability\PartnerCompetitorAgent;
use App\Services\Profitability\RivalDiscovery;
use App\Services\Profitability\RivalWebsiteEvidence;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PartnerAdEvidenceTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->mock(RivalWebsiteEvidence::class)->shouldReceive('terms')->andReturn(['Outlook']);
    }

    private function creative(string $host, int $age = 1): array
    {
        return [
            1 => 'AR12345678901234567890', 2 => 'CR22345678901234567890',
            3 => [3 => [2 => '<img src="https://tpc.googlesyndication.com/archive/simgad/1928">']],
            4 => 1, 7 => [1 => (string) now()->subDays($age)->timestamp],
            12 => 'Alternative Ltd', 14 => $host,
        ];
    }

    public function test_repeated_reports_recheck_ads_and_domains_without_google_search_grounding_or_shared_cached_results(): void
    {
        $geminiService = $this->createMock(GeminiService::class);
        $this->instance(GeminiService::class, $geminiService);
        $geminiService->expects($this->exactly(2))->method('generateContent')
            ->with($this->anything(), $this->anything(), $this->anything(), null, false, false)
            ->willReturn([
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
        $adMessage->expects($this->exactly(2))->method('read')->with('1928', 'AI sales agent for Outlook')->willReturn(['summary' => 'Try an inbox assistant.', 'offer_match' => 'unclear']);
        Http::fake(function (Request $request) {
            $this->assertSame('https://adstransparency.google.com/anji/_/rpc/SearchService/SearchCreatives', $request->url());
            $filter = json_decode($request['f.req'], true)[3];
            $this->assertSame([2036], $filter[8]);
            $this->assertSame((int) now('UTC')->subDays(29)->format('Ymd'), $filter[6]);
            $this->assertSame((int) now('UTC')->addDay()->format('Ymd'), $filter[7]);
            $this->assertSame(1, $filter[4]);
            $this->assertContains($filter[12][1], ['fyxer.com', 'other.com']);

            return Http::response([1 => [$this->creative('fyxer.com')]]);
        });
        $agent = app(PartnerCompetitorAgent::class);
        $key = hash('sha256', json_encode(['followforth.com', 'ai sales agent for outlook', 'sydney, australia']));
        $old = 'v2:rivals-and-ads:'.now('UTC')->toDateString().':'.$key;
        Cache::put($old, ['competitors' => []], 60);
        Cache::put('v2:rivals:'.$key, [['domain' => 'stale.example']], 60);
        $result = $agent->research('followforth.com', 'AI sales agent for Outlook', 'Sydney, Australia');
        $this->assertSame('AU', $result['country']);
        $this->assertSame(['fyxer.com', 'other.com'], array_column($result['competitors'], 'domain'));
        $this->assertSame('Try an inbox assistant.', $result['competitors'][0]['ad']['summary']);
        $this->assertArrayNotHasKey('asset_id', $result['competitors'][0]['ad']);
        $this->assertNull($result['competitors'][1]['ad']);
        $this->assertSame(['Outlook'], $result['competitors'][0]['website_terms']);
        Cache::forget($old);
        Cache::forget('v2:rivals:'.$key);
        $this->assertSame($result, $agent->research('followforth.com', 'AI sales agent for Outlook', 'Sydney, Australia'));
        Http::assertSentCount(4);
        $this->assertFalse(Cache::has($old));
        $this->assertFalse(Cache::has('v2:rivals:'.$key));
        $this->assertFalse(Cache::has('v2:ads-window:'.now('UTC')->subDays(29)->format('Ymd').':2036:fyxer.com'));
        $this->assertDatabaseHas('agent_steps', ['event' => 'competitor_websites', 'status' => 'found']);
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
        $this->assertSame([], app(GoogleTextAds::class)->recent('example.org', 'NZ'));
        Http::assertSentCount(1);
    }

    public function test_research_never_loads_arbitrary_urls_or_reuses_data_in_another_country(): void
    {
        $row = [3 => [3 => [2 => '<img src="https://example.org/archive/simgad/4444">']]] + $this->creative('au.brand.co');
        Http::fakeSequence()->push([1 => [$row]])->push([1 => []]);
        $library = app(GoogleTextAds::class);
        $ad = $library->recent('brand.co', 'AU')[0];
        $this->assertSame('Alternative Ltd', $ad['advertiser']);
        $this->assertNull($ad['asset_id']);
        $this->assertSame([], $library->recent('brand.co', 'US'));
        $this->assertNull(app(AdMessage::class)->read('https://example.org', 'service'));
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
        $step = DB::table('agent_steps')->where('event', 'google_text_ads')->latest('id')->firstOrFail();
        $evidence = json_decode($step->evidence, true);
        $this->assertSame('unavailable', $step->status);
        $this->assertSame('provider_cooldown', $evidence['reason']);
        $this->assertSame(302, $evidence['code']);
        $this->assertSame(1, $evidence['requested']);
        $this->assertSame(1, $evidence['skipped']);
    }

    public function test_missing_ad_and_website_evidence_or_unknown_country_never_invents_a_competitor(): void
    {
        $geminiService = $this->createMock(GeminiService::class);
        $this->instance(GeminiService::class, $geminiService);
        $geminiService->expects($this->once())->method('generateContent')
            ->willReturn(['text' => 'test.org | Test | Cloud invoicing']);
        $websites = $this->createMock(RivalWebsiteEvidence::class);
        $websites->expects($this->once())->method('terms')->willReturn([]);
        $this->instance(RivalWebsiteEvidence::class, $websites);
        Http::fake(['*' => Http::response([1 => []])]);
        $agent = app(PartnerCompetitorAgent::class);
        $this->assertSame(['reason' => 'location'], $agent->research('company.org', 'Accounting', 'Springfield'));
        $this->assertSame(['reason' => 'unavailable'], $agent->research('company.org', 'Accounting', 'United States'));
        Http::assertSentCount(1);
    }

    public function test_a_better_offer_match_from_the_same_page_replaces_a_newer_unrelated_ad(): void
    {
        $discovery = $this->createMock(RivalDiscovery::class);
        $this->instance(RivalDiscovery::class, $discovery);
        $discovery->expects($this->once())->method('find')->willReturn([
            ['domain' => 'example.org', 'name' => 'Brand', 'fit' => 'Homeware'],
        ]);
        $first = $this->creative('example.org');
        $second = $this->creative('example.org', 3);
        $second[2] = 'CR92345678901234567890';
        $second[3][3][2] = str_replace('1928', '2143', $second[3][3][2]);
        Http::fake(['*' => Http::response([1 => [$first, $first, $second]])]);
        $message = $this->createMock(AdMessage::class);
        $this->instance(AdMessage::class, $message);
        $message->expects($this->exactly(2))->method('read')->with($this->anything(), 'Mattresses')
            ->willReturnCallback(fn ($id) => $id === '1928' ? ['offer_match' => 'other', 'summary' => 'A bed base.']
                : ['offer_match' => 'direct', 'summary' => 'Try a mattress.']);
        $result = app(PartnerCompetitorAgent::class)->research('seller.com', 'Mattresses', 'Australia');
        $ad = $result['competitors'][0]['ad'];
        $this->assertSame('direct', $ad['offer_match']);
        $this->assertSame('Try a mattress.', $ad['summary']);
        $this->assertSame($second[2], $ad['creative_id']);
        $this->assertArrayNotHasKey('asset_id', $ad);
        $this->assertDatabaseHas('agent_steps', ['event' => 'offer_match', 'status' => 'found']);
        Http::assertSentCount(1);
    }

    public function test_ad_interpretation_is_offer_specific_and_rejects_unrecognised_answers(): void
    {
        $image = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=');
        Http::fake(['https://tpc.googlesyndication.com/*' => Http::response($image)]);
        $gemini = $this->createMock(GeminiService::class);
        $this->instance(GeminiService::class, $gemini);
        $gemini->expects($this->exactly(7))->method('generateContent')->willReturn(
            ['text' => 'DIRECT | Try a mattress.'],
            ['text' => 'UNCLEAR | A bedroom offer.'],
            ['text' => 'OTHER | Try a mattress.'],
            ['text' => 'Unknown'],
            ['text' => 'UNCLEAR | Google shows an error message about too many requests being sent recently.'],
            ['text' => 'OTHER | Too many requests.'],
            ['text' => 'DIRECT | This ad is unavailable.'],
        );
        $reader = app(AdMessage::class);
        $this->assertSame('direct', $reader->read('123', 'Mattresses')['offer_match']);
        $this->assertSame('unclear', $reader->read('123', 'mattresses')['offer_match']);
        $this->assertSame('other', $reader->read('123', 'Pillows')['offer_match']);
        $this->assertNull($reader->read('456', 'Pillows'));
        foreach (['457', '458', '459'] as $asset) {
            $this->assertNull($reader->read($asset, 'AI sales agent for Outlook'));
        }
        Http::assertSentCount(7);
        $this->assertFalse(Cache::has('v2:ad-match:123:'.hash('sha256', 'mattresses')));
    }
}
