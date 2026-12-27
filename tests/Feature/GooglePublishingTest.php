<?php

namespace Tests\Feature;

use App\Services\AgentWork\Execution\ExecutionBlocked;
use App\Services\AgentWork\Execution\GooglePublishing;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

final class GooglePublishingTest extends TestCase
{
    private const CALLBACK = 'https://portal.example/auth/publishing/google/callback';

    private const TOKEN = 'https://oauth2.googleapis.com/token';

    private const SCOPE = 'https://www.googleapis.com/auth/business.manage';

    private const CHANNELS = ['google_business_profile'];

    private const ACCOUNTS = 'https://mybusinessaccountmanagement.googleapis.com/v1/accounts';

    private const LOCATIONS = 'https://mybusinessbusinessinformation.googleapis.com/v1/accounts/123/locations';

    private const ACCOUNT = ['name' => 'accounts/123', 'role' => 'MANAGER', 'accountName' => 'City Bikes'];

    private const PROFILE = ['name' => 'locations/567', 'title' => 'Sydney', 'openInfo' => ['status' => 'OPEN'], 'metadata' => ['hasVoiceOfMerchant' => true]];

    private const GRANT = ['scope' => self::SCOPE, 'token_type' => 'Bearer', 'access_token' => 'fake-access', 'refresh_token' => 'fake-refresh'];

    private GooglePublishing $service;

    private string $verifier;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.agent_google_business.client_id' => '123-publish.apps.googleusercontent.com',
            'services.agent_google_business.client_secret' => 'fake-secret',
            'services.agent_google_login.client_id' => '123-signin.apps.googleusercontent.com']);
        $this->service = new GooglePublishing;
        $this->verifier = str_repeat('a', 64);
    }

    private function choices(): array
    {
        return $this->service->choices(self::CALLBACK, 'fake-code', self::CHANNELS, $this->verifier);
    }

    public function test_authorization_requests_only_business_profile_access_and_s256(): void
    {
        self::assertTrue($this->service->ready());
        $url = $this->service->authorizeUrl(self::CALLBACK, 'one-use-state', self::CHANNELS, $this->verifier);
        self::assertStringStartsWith('https://accounts.google.com/o/oauth2/v2/auth?', $url);
        parse_str(parse_url($url, PHP_URL_QUERY), $query);
        self::assertEqualsCanonicalizing([
            'client_id' => '123-publish.apps.googleusercontent.com', 'response_type' => 'code',
            'redirect_uri' => self::CALLBACK, 'state' => 'one-use-state', 'access_type' => 'offline',
            'include_granted_scopes' => 'false', 'scope' => self::SCOPE, 'prompt' => 'consent select_account',
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $this->verifier, true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256',
        ], $query);
        self::assertStringNotContainsString('fake-secret', $url);
        self::assertStringNotContainsString($this->verifier, $url);
        Http::assertNothingSent();
    }

    #[TestWith(['agent_google_login', 'client_id'])]
    #[TestWith(['agent_google', 'client_secret'])]
    #[TestWith(['agent_ads.google_ads', 'client_id'])]
    #[TestWith(['google', 'client_id'])]
    #[TestWith(['youtube', 'client_secret'])]
    public function test_an_existing_client_cannot_be_used_for_publication(string $other, string $field): void
    {
        config(["services.{$other}.{$field}" => config("services.agent_google_business.{$field}")]);
        self::assertFalse($this->service->ready());
        $this->assertThrows(fn () => $this->service->authorizeUrl(self::CALLBACK, 'state', self::CHANNELS, $this->verifier), ExecutionBlocked::class);
        $this->assertThrows(fn () => $this->choices(), ExecutionBlocked::class);
        $this->assertThrows(fn () => $this->service->refresh(self::GRANT), ExecutionBlocked::class);
        Http::assertNothingSent();
    }

    public function test_requires_google_only_intent_a_verifier_and_a_configured_client(): void
    {
        $this->assertThrows(fn () => $this->service->authorizeUrl(self::CALLBACK, 'state', ['facebook'], $this->verifier), ExecutionBlocked::class);
        $this->assertThrows(fn () => $this->service->choices(self::CALLBACK, 'code', self::CHANNELS, ''), ExecutionBlocked::class);
        config(['services.agent_google_business.client_secret' => '']);
        self::assertFalse($this->service->ready());
        $this->assertThrows(fn () => $this->choices(), ExecutionBlocked::class);
        Http::assertNothingSent();
    }

    public function test_paginated_picker_filters_roles_closed_unverified_and_duplicate_locations_without_any_publication(): void
    {
        Http::fake([
            self::TOKEN => Http::response(self::GRANT),
            self::ACCOUNTS.'?*' => Http::sequence()
                ->push(['accounts' => [['role' => 'SITE_MANAGER'] + self::ACCOUNT, ['name' => 'accounts/123?url=invalid'] + self::ACCOUNT], 'nextPageToken' => 'more accounts'])
                ->push(['accounts' => [self::ACCOUNT]]),
            self::LOCATIONS.'?*' => Http::sequence()
                ->push(['locations' => [
                    ['openInfo' => ['status' => 'CLOSED_TEMPORARILY']] + self::PROFILE,
                    ['metadata' => ['hasVoiceOfMerchant' => false]] + self::PROFILE,
                    ['metadata' => ['hasVoiceOfMerchant' => true, 'duplicateLocation' => 'locations/22']] + self::PROFILE,
                    ['name' => 'locations/1/images'] + self::PROFILE,
                ], 'nextPageToken' => 'more locations'])
                ->push(['locations' => [self::PROFILE, self::PROFILE, ['name' => 'locations/891', 'title' => "North\nSydney\u{202E}"] + self::PROFILE]]),
        ]);

        $choices = $this->choices();
        self::assertCount(2, $choices);
        self::assertSame(['channel' => 'google_business_profile', 'label' => 'Sydney #567 · City Bikes #123',
            'binding' => ['account_id' => '123', 'location_id' => '567', 'refresh_token' => 'fake-refresh']], $choices[0]);
        self::assertSame('North Sydney #891 · City Bikes #123', $choices[1]['label']);
        self::assertStringNotContainsString('fake-access', json_encode($choices, JSON_THROW_ON_ERROR));
        Http::assertSentCount(5);
        Http::assertSent(fn (Request $r) => $r->url() === self::TOKEN && $r->method() === 'POST' && $r->isForm()
            && $r['code'] === 'fake-code' && $r['code_verifier'] === $this->verifier && $r['grant_type'] === 'authorization_code'
            && $r['redirect_uri'] === self::CALLBACK && $r['client_id'] === '123-publish.apps.googleusercontent.com' && $r['client_secret'] === 'fake-secret');
        Http::assertSent(fn (Request $r) => ($r['pageToken'] ?? null) === 'more accounts');
        Http::assertSent(fn (Request $r) => ($r['pageToken'] ?? null) === 'more locations' && str_contains($r['readMask'], 'metadata'));
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'fake-') || ($r->url() !== self::TOKEN
            && ($r->method() !== 'GET' || ! $r->hasHeader('Authorization', 'Bearer fake-access'))));
    }

    #[TestWith(['scope', 'https://www.googleapis.com/auth/business.manage https://www.googleapis.com/auth/adwords'])]
    #[TestWith(['scope', ''])]
    #[TestWith(['token_type', 'Basic'])]
    #[TestWith(['access_token', "bad\r\nheader"])]
    #[TestWith(['refresh_token', null])]
    public function test_insufficient_or_surplus_grants_stop_before_discovery(string $field, ?string $value): void
    {
        Http::fake([self::TOKEN => Http::response([$field => $value] + self::GRANT)]);
        $this->assertThrows(fn () => $this->choices(), ExecutionBlocked::class);
        Http::assertSentCount(1);
    }

    public function test_discovery_errors_never_reveal_credentials_or_follow_a_redirect(): void
    {
        Http::fake([self::TOKEN => Http::response(self::GRANT), self::ACCOUNTS.'?*' => Http::response(
            ['error' => 'fake-secret'], 302, ['Location' => 'https://untrusted.example/'])]);
        try {
            $this->choices();
            self::fail('Expected a blocked connection.');
        } catch (ExecutionBlocked $e) {
            self::assertStringNotContainsString('fake-', $e->getMessage());
        }
        Http::assertSentCount(2);
    }

    public function test_repeated_page_tokens_do_not_create_an_endless_callback(): void
    {
        Http::fake([self::TOKEN => Http::response(self::GRANT), self::ACCOUNTS.'?*' => Http::response(['nextPageToken' => 'same'])]);
        $this->assertThrows(fn () => $this->choices(), ExecutionBlocked::class);
        Http::assertSentCount(3);
    }

    public function test_refresh_requires_the_same_scope_and_does_not_reuse_a_reporting_client(): void
    {
        Http::fake([self::TOKEN => Http::sequence()->push(['scope' => 'other'] + self::GRANT)->push(array_diff_key(self::GRANT, ['refresh_token' => null]))]);
        $this->assertThrows(fn () => $this->service->refresh(self::GRANT), ExecutionBlocked::class);
        $this->service->refresh(self::GRANT);
        Http::assertSentCount(2);
        Http::assertSent(fn (Request $r) => $r['grant_type'] === 'refresh_token' && $r['refresh_token'] === 'fake-refresh'
            && $r['client_id'] === '123-publish.apps.googleusercontent.com' && ! isset($r['code']));
    }
}
