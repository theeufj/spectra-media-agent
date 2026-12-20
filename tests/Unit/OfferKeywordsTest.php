<?php

namespace Tests\Unit;

use App\Services\Profitability\OfferKeywords;
use PHPUnit\Framework\TestCase;

class OfferKeywordsTest extends TestCase
{
    private function ideas(string ...$keywords): array
    {
        return array_map(fn ($keyword) => ['keyword' => $keyword, 'avg_monthly_searches' => 100], $keywords);
    }

    public function test_role_platform_and_full_product_remain_distinct_for_other_integrations(): void
    {
        $intent = new OfferKeywords('AI support assistant for Slack');
        $result = $intent->select($this->ideas(
            'AI support agent for Zendesk', 'best AI support assistant', 'Slack login', 'Slack AI assistant',
            'Slack AI support agent', 'AI marketing assistant', 'support jobs', 'Slack',
        ));

        $this->assertSame(['Slack AI support agent', 'Slack AI assistant', 'best AI support assistant'], array_column($result, 'keyword'));
        $this->assertSame(['direct', 'platform', 'category'], array_column($result, 'fit'));
        $this->assertSame([null, null, null], array_column($result, 'cpc_cents'));
    }

    public function test_ordinary_offers_need_every_specific_term_and_allow_local_modifiers(): void
    {
        $intent = new OfferKeywords('Emergency roof repair');
        $result = $intent->select($this->ideas('emergency car repair', 'roof repair', 'emergency roof repairs in Sydney'));
        $this->assertSame(['emergency roof repairs in Sydney'], array_column($result, 'keyword'));
    }

    public function test_an_agent_for_an_audience_is_not_expanded_into_a_fictitious_integration(): void
    {
        $this->assertSame(['ai sales agent for small businesses'], (new OfferKeywords('AI sales agent for small businesses'))->seeds());
    }
}
