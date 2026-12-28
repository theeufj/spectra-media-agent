<?php

namespace Tests\Feature;

use App\Models\AgentHire;
use App\Models\Customer;
use App\Models\User;
use App\Services\AgentWork\Pages\TagReceipt;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Smalot\PdfParser\Parser;
use Tests\TestCase;

final class AgentReportPdfTest extends TestCase
{
    use DatabaseTransactions;

    public function test_owner_downloads_a_private_tag_report_with_a_masked_receipt_without_chromium(): void
    {
        config(['agent_work.enabled' => true, 'agent_work.customer_ids' => [], 'browsershot.node_binary_path' => '/missing/node']);
        $business = Customer::factory()->create(['advertising_enabled' => false, 'website' => 'https://shop.example.com']);
        $owner = User::factory()->create();
        $owner->customers()->attach($business, ['role' => 'owner']);

        $journey = ['url' => 'https://shop.example.com/book', 'event_name' => 'generate_lead', 'destination' => 'G-ABCD123'];
        $hire = AgentHire::forceCreate([
            'customer_id' => $business->id, 'operator_managed' => true, 'role' => 'tag_manager',
            'timezone' => 'UTC', 'status' => 'active', 'settings' => ['monitor' => true] + $journey,
        ]);
        $item = $hire->workItems()->create([
            'customer_id' => $business->id, 'action' => 'inspect', 'target' => $journey['url'], 'trigger' => 'manual',
            'request_key' => (string) Str::uuid(), 'scope_version' => $hire->scope_version,
            'status' => 'completed', 'deadline_at' => now()->addHour(),
        ]);
        $completedAt = now();
        $item->forceFill(['finished_at' => $completedAt, 'scan_state' => ['complete' => true]])->save();
        $item->record('completed', null, [
            'title' => 'Event check', 'summary' => 'Café <b>booking</b>', 'findings' => [],
            'metrics' => [
                ['label' => 'Events', 'value' => '1'], ['label' => 'Tags', 'value' => '3'],
                ['label' => 'Triggers', 'value' => '5'], ['label' => 'Duplicate events', 'value' => '0'],
            ],
            'delivery' => [
                'url' => $journey['url'], 'event' => $journey['event_name'], 'destination' => $journey['destination'],
                'browser' => 'passed', 'verified' => false, 'receipt' => null, 'issues' => [(string) Str::uuid()],
            ],
        ]);
        TagReceipt::record($hire, $item, $owner, 'a12z');

        $url = route('agents.pdf', [$business, $item]);
        $this->actingAs(User::factory()->create())->get($url)->assertNotFound();
        $response = $this->actingAs($owner)->get($url)->assertOk()->assertDownload('inspect-'.$item->uuid.'.pdf')
            ->assertHeader('Content-Type', 'application/pdf');
        $this->assertTrue($response->headers->hasCacheControlDirective('no-store'));

        $text = (new Parser)->parseContent($response->getContent())->getText();
        $this->assertStringContainsString('Café <b>booking</b>', $text);
        $this->assertStringContainsString($completedAt->format('d M Y H:i'), $text);
        $this->assertStringContainsString('Duplicate events', $text);
        $this->assertStringContainsString('••••A12Z', $text);
        $this->assertStringContainsString('Delivery unverified', $text);
        $this->assertStringNotContainsString($owner->email, $text);
        $this->assertSame(1, $item->events()->where('event', 'downloaded')->count());
    }
}
