<?php

namespace Tests\Feature;

use App\Jobs\RunAgentWork;
use App\Models\Customer;
use App\Models\User;
use App\Services\AgentWork\AgentCatalogue;
use App\Services\AgentWork\AgentTools;
use App\Services\AgentWork\AgentWork;
use App\Services\AgentWork\WorkspaceInvitations;
use App\Services\AgentWork\WorkUnavailable;
use App\Services\Creative\StudioContext;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class StudioContextTest extends TestCase
{
    use DatabaseTransactions;

    private const SITE = 'https://1.1.1.1/shop';

    public function test_brand_suggestion_reads_only_the_approved_page_and_returns_plain_text(): void
    {
        Http::fake([self::SITE => Http::response(<<<'HTML'
            <html><head>
            <title>Page title</title><meta property="og:site_name" content="Cycles &amp; Co">
            <meta name="theme-color" content="#0aF">
            <meta name="description" content="&lt;b&gt;Friendly&lt;/b&gt; repairs &lt;script&gt;secret&lt;/script&gt; today.">
            <script src="/other"></script></head>
            <body><p>Unrelated content</p><a href="/about">About us</a></body></html>
            HTML)]);
        $business = new Customer(['website' => self::SITE]);
        $this->assertSame([
            'name' => 'Cycles & Co', 'colour' => '#00aaff', 'voice' => 'Friendly repairs today.',
        ], app(StudioContext::class)->suggest($business));
        Http::assertSentCount(1);
    }

    public function test_brand_suggestion_falls_back_to_visible_copy_and_button_colour(): void
    {
        Http::fake([self::SITE => Http::response('<html><head><title>Cycles</title></head><body>'
            .'<main><p>Fast <script>hidden</script> repairs</p><button style="background-color: #123456">Book</button></main></body></html>')]);
        $this->assertSame([
            'name' => 'Cycles', 'colour' => '#123456', 'voice' => 'Fast repairs',
        ], app(StudioContext::class)->suggest(new Customer(['website' => self::SITE])));
    }

    public function test_private_addresses_and_off_site_redirects_are_rejected(): void
    {
        Http::fake([self::SITE => Http::response('', 302, ['Location' => 'https://8.8.8.8/'])]);
        foreach (['http://127.0.0.1', self::SITE] as $site) {
            try {
                app(StudioContext::class)->suggest(new Customer(['website' => $site]));
                $this->fail('Unexpectedly read outside the approved page.');
            } catch (WorkUnavailable $e) {
                $this->assertSame('page_scope', $e->issueCode);
            }
        }
        Http::assertSentCount(1);
    }

    public function test_only_current_draft_and_authorised_aggregate_metrics_are_returned(): void
    {
        config(['agent_work.enabled' => true, 'services.xai.api_key' => null, 'services.openrouter.api_key' => null]);
        Mail::fake();
        $owner = User::factory()->create();
        $business = app(WorkspaceInvitations::class)->create($owner->email, ['ad_creative_producer']);
        $business->users()->attach($owner, ['role' => 'owner']);
        $business->website = self::SITE;
        $business->save();
        $this->actingAs($owner);

        $tools = app(AgentTools::class);
        $studio = app(StudioContext::class);
        $hire = $business->agentHires()->sole();
        $this->assertSame('pending', $studio->copy($business, $hire)['status']);
        $day = now('UTC')->subDay()->toDateString();
        $tools->grant($owner, $business, 'performance', 'export', 'Export', [
            'performance_csv' => "date,spend,clicks,conversions\n{$day},75.20,25,0",
        ]);
        $tools->grant($owner, $business, 'brief', 'brief', 'Brief', ['brief' => 'Bicycle repairs']);
        $this->assertSame('queued', $studio->copy($business, $hire->refresh())['status']);
        $item = $hire->workItems()->where('status', 'queued')->sole();
        (new RunAgentWork($business->id, $hire->id, $item->id))->handle(app(AgentWork::class), app(AgentCatalogue::class));

        $copy = $studio->copy($business, $hire);
        $this->assertSame('completed', $copy['status'], json_encode($copy['error']));
        $this->assertSame('Bicycle repairs', $copy['brief']);
        $this->assertCount(3, $copy['headlines']);
        $this->assertCount(2, $copy['descriptions']);
        $this->assertCount(2, $copy['directions']);
        $this->assertSame(['25', '0'], array_column($copy['metrics'], 'value'));
        $this->assertStringContainsString('conversion tracking', $copy['recommendations'][0]);
        $this->assertStringNotContainsString('75.20', json_encode($copy));
        $this->assertSame('', $studio->copy(new Customer, $hire)['brief']);

        $tools->disconnect($owner, $business, 'performance');
        $this->assertSame([], $studio->copy($business, $hire)['metrics']);
        $this->assertSame([], $studio->copy($business, $hire->refresh())['headlines']);
        $tools->disconnect($owner, $business, 'brief');
        $this->assertSame('', $studio->copy($business, $hire)['brief']);
        Http::assertNothingSent();
    }

    public function test_prompt_is_distinct_per_variant_and_contains_only_requested_brand_fields(): void
    {
        $studio = app(StudioContext::class);
        $brand = ['name' => 'Cycles', 'voice' => 'Friendly', 'colour' => '#00aaff', 'token' => 'secret', 'metrics' => ['Ad clicks']];
        $instruction = 'Add the text "Book a repair"';
        $edit = $studio->prompt($instruction, $brand, 1, true, true);
        foreach (['Cycles', 'Friendly', '#00aaff', 'first reference', 'last reference', $instruction] as $expected) {
            $this->assertStringContainsString($expected, $edit);
        }
        $this->assertStringNotContainsString('secret', $edit);
        $this->assertStringNotContainsString('Ad clicks', $edit);
        $variants = array_map(fn ($n) => $studio->prompt($instruction, $brand, $n, false, false), [1, 2, 3]);
        $this->assertCount(3, array_unique($variants));
        $this->assertStringNotContainsString('last reference', $variants[0]);
    }
}
