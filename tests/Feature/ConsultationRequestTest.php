<?php

namespace Tests\Feature;

use App\Mail\ConsultationReceived;
use App\Models\ConsultationRequest;
use App\Models\Customer;
use App\Models\Role;
use App\Models\User;
use App\Services\Commercial\ServiceCatalogue;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class ConsultationRequestTest extends TestCase
{
    use DatabaseTransactions;

    private const FORM = 'https://sitetospend.com/book-a-consultation';

    private const INBOX = '/admin/agents/consultations';

    private const DETAILS = [
        'name' => 'Jamie Sample', 'business' => 'Example Bikes', 'email' => 'jamie@example.org',
        'service' => 'paid-advertising', 'preferred_time' => 'Monday morning, Brisbane',
        'message' => 'How many leads came from our advertising?',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config(['agent_work.enabled' => true, 'services.cloudflare.turnstile_site_key' => null, 'mail.consultation_recipients' => '']);
        Mail::fake();
        Notification::fake();
    }

    private function operator(string $role = 'admin'): User
    {
        $operator = User::factory()->create();
        $operator->roles()->attach(Role::unguarded(fn () => Role::firstOrCreate(['name' => $role])));

        return $operator;
    }

    public function test_a_consultation_is_an_encrypted_enquiry_and_never_an_invitation(): void
    {
        Http::fake();
        $users = User::count();
        $businesses = Customer::count();
        $this->post(self::FORM, [
            ...self::DETAILS, 'is_admin' => true, 'contacted_at' => now(), 'cf_turnstile_response' => 'do-not-store',
        ])->assertSessionHasNoErrors()->assertRedirect(self::FORM)->assertSessionHas('success');

        $entry = ConsultationRequest::sole();
        $this->assertEquals(self::DETAILS, $entry->details);
        $this->assertNull($entry->contacted_at);
        $this->assertStringNotContainsString(self::DETAILS['email'], $entry->getRawOriginal('details'));
        $this->assertArrayNotHasKey('details', $entry->toArray());
        $this->assertGuest();
        $this->assertSame($users, User::count());
        $this->assertSame($businesses, Customer::count());
        $this->get(self::FORM)->assertOk()->assertDontSee(self::DETAILS['email'])->assertDontSee(self::DETAILS['message']);
        Mail::assertNothingOutgoing();
        Notification::assertNothingSent();
        Queue::assertNothingPushed();
        Http::assertNothingSent();
    }

    public function test_unknown_services_invalid_fields_and_excess_requests_are_rejected(): void
    {
        $this->from(self::FORM)->post(self::FORM, [
            'name' => '   ', 'email' => 'not-email', 'service' => 'unknown-service',
            'message' => str_repeat('a', 2001), 'preferred_time' => ['unexpected'],
        ])->assertSessionHasErrors(['name', 'business', 'email', 'service', 'message', 'preferred_time'])
            ->assertRedirect(self::FORM)->assertSessionMissing('_old_input');
        for ($i = 0; $i < 4; $i++) {
            $this->postJson(self::FORM)->assertUnprocessable();
        }
        $this->post(self::FORM, self::DETAILS)->assertTooManyRequests();
        $this->post(self::FORM, self::DETAILS, ['X-Inertia' => 'true'])->assertRedirect(self::FORM)
            ->assertSessionHasErrors('request')->assertSessionMissing('_old_input');
        $this->assertDatabaseCount('consultation_requests', 0);
    }

    public function test_another_tenant_cannot_submit_to_the_sitetospend_inbox(): void
    {
        $this->post('https://realpropertyads.com/book-a-consultation', self::DETAILS)->assertNotFound();
        $this->assertDatabaseCount('consultation_requests', 0);
    }

    public function test_the_existing_security_check_applies_when_configured_and_is_never_stored(): void
    {
        config(['services.cloudflare.turnstile_site_key' => 'test', 'services.cloudflare.turnstile_secret_key' => 'test']);
        Http::fake(['https://challenges.cloudflare.com/turnstile/v0/siteverify' => Http::sequence()
            ->push(['success' => false])->push(['success' => true, 'hostname' => 'sitetospend.com', 'action' => 'consultation'])]);
        $this->postJson(self::FORM, self::DETAILS)->assertJsonValidationErrors('cf_turnstile_response');
        $this->postJson(self::FORM, self::DETAILS + ['cf_turnstile_response' => 'expired'])->assertJsonValidationErrors('cf_turnstile_response');
        $this->assertDatabaseCount('consultation_requests', 0);
        $data = array_diff_key(self::DETAILS, array_flip(['service', 'preferred_time']));
        $this->post(self::FORM, $data + ['cf_turnstile_response' => 'valid'])->assertSessionHasNoErrors()->assertRedirect(self::FORM);
        $this->assertEquals($data, ConsultationRequest::sole()->details);
        Http::assertSentCount(2);
    }

    public function test_each_configured_staff_member_gets_one_private_replyable_alert(): void
    {
        config([
            'mail.consultation_recipients' => ' ONE@example.org, two@example.org,one@example.org, ,three@example.org ',
            'services.cloudflare.turnstile_site_key' => 'test', 'services.cloudflare.turnstile_secret_key' => 'test',
        ]);
        Http::fake(['https://challenges.cloudflare.com/turnstile/v0/siteverify' => Http::response([
            'success' => true, 'hostname' => 'sitetospend.com', 'action' => 'consultation',
        ])]);
        $data = [...self::DETAILS, 'message' => '<img src=x> Is this working?'];
        $this->post(self::FORM, $data + ['to' => 'visitor@example.org', 'cf_turnstile_response' => 'private-check'])
            ->assertSessionHasNoErrors()->assertRedirect(self::FORM);
        $entry = ConsultationRequest::sole();
        $this->assertEquals($data, $entry->details);
        Mail::assertQueuedCount(3);
        Mail::assertNothingSent();
        $keys = [];
        foreach (['one@example.org', 'two@example.org', 'three@example.org'] as $to) {
            $mail = Mail::queued(ConsultationReceived::class, fn ($m) => $m->hasTo($to))->sole();
            $this->assertCount(1, $mail->to);
            $this->assertEmpty($mail->cc);
            $this->assertEmpty($mail->bcc);
            $this->assertSame('agents', $mail->queue);
            $this->assertTrue((new \Illuminate\Mail\SendQueuedMailable($mail))->shouldBeEncrypted);
            $serialized = serialize($mail);
            $this->assertStringNotContainsString($data['message'], $serialized);
            $mail = unserialize($serialized);
            $key = $mail->headers()->text['Resend-Idempotency-Key'];
            $this->assertSame($key, (new ConsultationReceived($entry, $to))->headers()->text['Resend-Idempotency-Key']);
            $keys[] = $key;
            $mail->assertHasReplyTo($data['email']);
            $mail->assertHasSubject('SiteToSpend consultation request #'.$entry->id);
            $html = $mail->render();
            foreach ([$data['name'], $data['email'], $data['business'], $data['preferred_time'], $data['message'],
                ServiceCatalogue::SERVICES['paid-advertising']['name'], route('admin.agents.consultations.index')] as $text) {
                $this->assertStringContainsString(e($text), $html);
            }
            $this->assertStringNotContainsString('<img src=x>', $html);
            $this->assertStringNotContainsString('private-check', $html);
        }
        $this->assertCount(3, array_unique($keys));
        $this->actingAs($this->operator())->post(self::INBOX.'/'.$entry->id.'/contacted')->assertRedirect();
        Mail::assertQueuedCount(3);
    }

    public function test_queued_email_links_to_the_protected_get_route_even_on_another_default_host(): void
    {
        $entry = ConsultationRequest::create(['details' => self::DETAILS]);
        $mail = new ConsultationReceived($entry, 'staff@example.org');
        $this->get('https://realpropertyads.com/login');
        $html = $mail->render();
        $this->assertStringContainsString('href="https://sitetospend.com'.self::INBOX.'"', $html);
        $route = app('router')->getRoutes()->match(\Illuminate\Http\Request::create('https://sitetospend.com'.self::INBOX, 'GET'));
        $this->assertSame('admin.agents.consultations.index', $route->getName());
        $this->assertContains('admin', $route->gatherMiddleware());
    }

    public function test_missing_wrong_site_wrong_form_and_unavailable_checks_never_create_or_email_an_enquiry(): void
    {
        config(['mail.consultation_recipients' => 'staff@example.org',
            'services.cloudflare.turnstile_site_key' => 'test', 'services.cloudflare.turnstile_secret_key' => 'test']);
        $result = ['success' => true, 'action' => 'consultation', 'hostname' => 'sitetospend.com'];
        Http::fake(['https://challenges.cloudflare.com/turnstile/v0/siteverify' => Http::sequence()
            ->push([...$result, 'hostname' => 'realpropertyads.com'])
            ->push([...$result, 'action' => 'login'])
            ->push($result, 503)
            ->pushResponse(Http::failedConnection())]);
        foreach ([null, 'other-site', 'other-form', 'unavailable', 'offline'] as $token) {
            $this->postJson(self::FORM, self::DETAILS + ['cf_turnstile_response' => $token])
                ->assertJsonValidationErrors('cf_turnstile_response');
        }
        $this->assertDatabaseCount('consultation_requests', 0);
        Mail::assertNothingOutgoing();
        // Every supplied token was checked, including the one that timed out.
        Http::assertSentCount(4);
    }

    public function test_a_queue_failure_does_not_lose_the_enquiry_or_the_other_alerts(): void
    {
        config(['mail.consultation_recipients' => 'one@example.org,two@example.org']);
        Mail::shouldReceive('queue')->once()->with(\Mockery::on(fn ($m) => $m->hasTo('one@example.org')))
            ->andThrow(new \RuntimeException('Test queue unavailable'));
        Mail::shouldReceive('send')->once()->with(\Mockery::on(fn ($m) => $m->hasTo('one@example.org')))
            ->andThrow(new \RuntimeException('Test provider unavailable'));
        Mail::shouldReceive('queue')->once()->with(\Mockery::on(fn ($m) => $m->hasTo('two@example.org')));
        $this->post(self::FORM, self::DETAILS)->assertSessionHas('success');
        $this->assertDatabaseCount('consultation_requests', 1);
    }

    public function test_only_verified_full_admins_can_read_or_update_the_inbox(): void
    {
        $entry = ConsultationRequest::create(['details' => self::DETAILS]);
        $contacted = self::INBOX.'/'.$entry->id.'/contacted';
        $this->get(self::INBOX)->assertRedirect(route('login'));
        $this->post($contacted)->assertRedirect(route('login'));
        foreach ([User::factory()->create(), $this->operator('support')] as $user) {
            $this->actingAs($user)->get(self::INBOX)->assertForbidden();
            $this->post($contacted)->assertForbidden();
        }
        $admin = $this->operator();
        $admin->forceFill(['email_verified_at' => null])->save();
        $this->actingAs($admin)->get(self::INBOX)->assertRedirect(route('verification.notice'));
        $this->post($contacted)->assertRedirect(route('verification.notice'));
        $admin->forceFill(['email_verified_at' => now()])->save();
        $this->withSession(['impersonate_user_id' => 12])->get(self::INBOX)->assertForbidden();
        $this->post($contacted)->assertForbidden();
        $this->assertNull($entry->refresh()->contacted_at);
    }

    public function test_a_staff_reply_moves_the_enquiry_once_without_sending_anything(): void
    {
        $entry = ConsultationRequest::create(['details' => self::DETAILS]);
        $admin = $this->operator();
        $contacted = self::INBOX.'/'.$entry->id.'/contacted';
        $this->actingAs($admin)->get('/admin/agents')->assertOk()->assertDontSee(self::DETAILS['email'])
            ->assertInertia(fn (Assert $page) => $page->where('pendingConsultations', 1));
        $this->get(self::INBOX)->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertHeader('Referrer-Policy', 'no-referrer')
            ->assertInertia(fn (Assert $page) => $page->component('Agents/Consultations')
                ->where('requests.0.email', self::DETAILS['email'])
                ->where('requests.0.service', ServiceCatalogue::SERVICES['paid-advertising']['name'])
                ->where('requests.0.preferred_time', self::DETAILS['preferred_time']));
        $this->post($contacted)->assertRedirect(route('admin.agents.consultations.index'));
        $this->assertNotNull($entry->refresh()->contacted_at);
        $this->actingAs($this->operator())->post($contacted)->assertRedirect();
        $this->assertDatabaseHas('consultation_requests', ['id' => $entry->id, 'contacted_by' => $admin->id]);
        $this->get(self::INBOX)->assertInertia(fn (Assert $page) => $page->has('requests', 0));
        $this->get(self::INBOX.'?status=contacted')->assertInertia(fn (Assert $page) => $page->where('requests.0.id', $entry->id));
        Mail::assertNothingOutgoing();
        Notification::assertNothingSent();
    }
}
