<?php

namespace Tests\Feature;

use App\Jobs\RunSeoAudit;
use App\Models\Customer;
use App\Models\SeoAudit;
use App\Models\User;
use App\Services\GeminiService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\LegacyTestCase;

class AgentSeoRegressionTest extends LegacyTestCase
{
    use DatabaseTransactions;

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_an_owner_without_a_hire_can_run_and_reopen_a_one_off_audit(bool $enabled): void
    {
        config(['agent_work.enabled' => $enabled, 'browsershot.renderer_url' => null]);
        // Use a public IP literal so URL validation and the fetcher never need DNS.
        $customer = Customer::factory()->create(['website' => 'https://93.184.216.34']);
        $owner = User::factory()->create();
        $owner->customers()->attach($customer->id, ['role' => 'owner']);
        $url = $customer->website.'/services';
        Http::fake([$url => Http::response('<html><head><title>Workshop services</title></head><body><h1>Bike repairs</h1></body></html>')]);
        $this->mock(GeminiService::class)->shouldReceive('generateContent')->andReturn(['text' => '[]']);
        $queue = Queue::fake();

        $this->actingAs($owner)->withSession(['active_customer_id' => $customer->id])
            ->post(route('seo.audit'), ['url' => $url])->assertRedirect()->assertSessionHasNoErrors();
        $this->post(route('seo.audit'), ['url' => $url])->assertRedirect()->assertSessionHasNoErrors();

        $job = $queue->pushed(RunSeoAudit::class)->sole();
        $this->assertSame($customer->id, $job->customerId);
        $this->assertSame($url, $job->url);
        $this->assertNotNull($job->workRunId);
        $job->handle();

        $this->getJson(route('seo.work-status'))->assertOk()
            ->assertJsonPath('runs.seo-audit.id', $job->workRunId)
            ->assertJsonPath('runs.seo-audit.status', 'completed');
        $audit = SeoAudit::where('customer_id', $customer->id)->sole();
        $this->assertNotNull($audit->score);
        $this->get(route('seo.index'))->assertInertia(fn (AssertableInertia $page) => $page
            ->component('SEO/Index')->where('latestAudit.id', $audit->id)->where('audits.0.id', $audit->id));
        $this->get(route('seo.audit.detail', $audit))->assertInertia(fn (AssertableInertia $page) => $page
            ->component('SEO/Audit')->where('audit.url', $url)->where('audit.meta_analysis.title', 'Workshop services'));
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_existing_audit_history_and_detail_stay_private_to_the_business(bool $enabled): void
    {
        config(['agent_work.enabled' => $enabled]);
        Http::fake();
        $owner = User::factory()->create();
        $customer = Customer::factory()->create();
        $other = Customer::factory()->create();
        $owner->customers()->attach($customer->id, ['role' => 'owner']);
        $saved = SeoAudit::create(['customer_id' => $customer->id, 'url' => $customer->website, 'score' => 78]);
        $foreign = SeoAudit::create(['customer_id' => $other->id, 'url' => $other->website, 'score' => 97]);

        $this->actingAs($owner)->withSession(['active_customer_id' => $customer->id])
            ->get(route('seo.index'))->assertInertia(fn (AssertableInertia $page) => $page
            ->has('audits', 1)->where('audits.0.id', $saved->id));
        $this->get(route('seo.audit.detail', $saved))->assertOk();
        $this->get(route('seo.audit.detail', $foreign))->assertNotFound();
        Queue::assertNotPushed(RunSeoAudit::class);
        Http::assertNothingSent();
    }
}
