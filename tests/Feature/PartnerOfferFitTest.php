<?php

namespace Tests\Feature;

use App\Services\GeminiService;
use App\Services\Profitability\PartnerCompetitorAgent;
use App\Services\Profitability\RivalWebsiteEvidence;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PartnerOfferFitTest extends TestCase
{
    use DatabaseTransactions;

    public static function inboxOffers(): array
    {
        return [
            ['AI sales agent for Outlook', 'Outlook', 'Gmail'],
            ['AI email agent for Outlook', 'Outlook', 'Gmail'],
            ['AI sales agent for Gmail', 'Gmail', 'Outlook'],
            ['AI email agent for Gmail', 'Gmail', 'Outlook'],
        ];
    }

    #[DataProvider('inboxOffers')]
    public function test_only_a_site_confirming_the_requested_inbox_reaches_google_even_when_it_is_the_sixth_suggestion(
        string $offer, string $platform, string $wrongPlatform,
    ): void {
        $terms = [
            'unreadable.example' => [],
            'generic.example' => ['AI'],
            'sales.example' => ['sales', 'agent'],
            'other.example' => [$wrongPlatform],
            'unrelated.example' => ['AI', $wrongPlatform],
            'confirmed.example' => [$platform, 'AI'],
        ];
        $suggestions = [];
        foreach (array_keys($terms) as $domain) {
            $suggestions[] = "$domain | ".ucfirst(explode('.', $domain)[0])." | Drafts sales email replies in $platform";
        }
        $gemini = $this->createMock(GeminiService::class);
        $this->instance(GeminiService::class, $gemini);
        $gemini->expects($this->once())->method('generateContent')
            ->willReturn(['text' => implode("\n", $suggestions)]);
        $websites = $this->createMock(RivalWebsiteEvidence::class);
        $this->instance(RivalWebsiteEvidence::class, $websites);
        $websites->expects($this->exactly(count($terms)))->method('terms')
            ->willReturnCallback(fn (string $domain) => $terms[$domain]);

        // Any queried candidate has a real-looking ad, even the wrong-platform ones.
        Http::fake(function (Request $request) {
            $domain = json_decode($request['f.req'], true)[3][12][1];

            return Http::response([1 => [[
                1 => 'AR12345678901234567890', 2 => 'CR22345678901234567890', 4 => 1,
                7 => [1 => now()->subDay()->timestamp], 12 => 'Advertiser Ltd', 14 => $domain,
            ]]]);
        });

        $result = app(PartnerCompetitorAgent::class)->research('seller.example', $offer, 'Australia');
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request) => json_decode($request['f.req'], true)[3][12][1] === 'confirmed.example');
        $this->assertSame(['confirmed.example'], array_column($result['competitors'], 'domain'));
        $this->assertContains($platform, $result['competitors'][0]['website_terms']);
        $this->assertSame('CR22345678901234567890', $result['competitors'][0]['ad']['creative_id']);
    }

    public function test_generic_ai_and_software_words_alone_do_not_establish_a_competitor_without_an_ad(): void
    {
        $gemini = $this->createMock(GeminiService::class);
        $this->instance(GeminiService::class, $gemini);
        $gemini->expects($this->once())->method('generateContent')
            ->willReturn(['text' => 'generic.example | Generic | AI accounting software for small businesses']);
        $websites = $this->createMock(RivalWebsiteEvidence::class);
        $this->instance(RivalWebsiteEvidence::class, $websites);
        $websites->expects($this->once())->method('terms')->willReturn(['AI', 'software']);
        Http::fake(['*' => Http::response([1 => []])]);

        $result = app(PartnerCompetitorAgent::class)->research('seller.example', 'AI accounting software', 'Australia');

        $this->assertSame(['reason' => 'unavailable'], $result);
    }
}
