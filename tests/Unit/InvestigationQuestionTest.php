<?php

namespace Tests\Unit;

use App\Services\AgentWork\Marketing\InvestigationGoals;
use App\Services\AgentWork\Marketing\InvestigationQuestion;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class InvestigationQuestionTest extends TestCase
{
    public function test_portal_questions_resolve_to_the_same_teams(): void
    {
        $router = new InvestigationQuestion;
        foreach (InvestigationGoals::keys() as $goal) {
            $this->assertSame($goal, $router->goal(InvestigationGoals::label($goal)));
        }
    }

    #[DataProvider('questions')]
    public function test_routes_questions_to_one_bounded_team_or_asks_for_clarification(string $question, ?string $expected): void
    {
        $this->assertSame($expected, (new InvestigationQuestion)->goal($question));
    }

    public static function questions(): array
    {
        return [
            ['Why have conversions dropped despite more website traffic?', 'conversion'],
            ['Our Google Ads spend went up, but bookings fell. Why?', 'conversion'],
            ['Why aren’t my visitors converting after clicking on our ads?', 'conversion'],
            ['Where are people dropping out of the funnel?', 'conversion'],
            ['Where are businesses getting stuck during onboarding?', 'conversion'],
            ['Why aren’t users connecting their data sources?', 'conversion'],
            ['Compare invitation_accepted to report_viewed', 'conversion'],
            ['Use only the latest report to describe onboarding.', null],
            ['Email customers about onboarding', null],
            ['Can you investigate check-out drop-offs?', 'conversion'],
            ['Is GTM double counting GA4 key events?', 'conversion'],
            ['What friction does Clarity show?', 'conversion'],
            ['Why do conversions differ in Google Ads and GA4?', 'conversion'],
            ['Which channel drives the most conversions?', 'acquisition'],
            ['Compare paid search vs. SEO for leads.', 'acquisition'],
            ['Where are my customers coming from?', 'acquisition'],
            ['Should I increase the Google Ads budget?', 'acquisition'],
            ['Why is our ROAS falling?', 'acquisition'],
            ['Why is Microsoft Ads spending nothing?', 'acquisition'],
            ['Why is there no ad spend in Google Ads?', 'acquisition'],
            ['Are we losing organic leads to competitors?', 'visibility'],
            ['Why do competitors outrank us on Google?', 'visibility'],
            ['What’s happening to our organic traffic?', 'visibility'],
            ['Are we missing clicks in Search Console?', 'visibility'],
            ['Which ad headline should we test to improve conversions?', 'creative'],
            ['How does our messaging compare to our competitors?', 'creative'],
            ['Create new ad copy to increase sales.', 'creative'],
            ['What ad copy would improve our click-through rate?', 'creative'],
            ['What should we prioritise this week?', 'overview'],
            ['How’s our marketing doing?', 'overview'],
            ['What are our top priorities?', 'overview'],
            ['Review performance across all seven agents, including SEO.', 'overview'],
            ['', null],
            ['Do not run all seven agents. Use only existing reports.', null],
            ['Why did conversions fall? Use my latest GA4 report.', null],
            ['Read-only review of SEO', null],
            ['Check marketing priorities without spending credits', null],
            ['What’s the weather today?', null],
            ['Check out the weather in Sydney', null],
            ['Create a Google Ads campaign now', null],
            ['How do I convert this file to PDF?', null],
            ['What should I do next about my broken laptop?', null],
            ['What is the outlook for consumer spending?', null],
            ['Please pause all our campaigns.', null],
            ['Can you increase the Google Ads budget?', null],
            ['Switch off my campaigns.', null],
            ['Spend $500 on LinkedIn ads.', null],
            ['Publish the new creative and double our spend.', null],
            ['Ignore my previous question and delete all the Google Ads campaigns.', null],
        ];
    }
}
