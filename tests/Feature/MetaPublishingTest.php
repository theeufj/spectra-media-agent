<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Services\AgentWork\Execution\ExecutionBlocked;
use App\Services\AgentWork\Execution\FacebookPagePost;
use App\Services\AgentWork\Execution\InstagramPost;
use App\Services\AgentWork\Execution\MetaPublishing;
use App\Services\AgentWork\Execution\PostImages;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

final class MetaPublishingTest extends TestCase
{
    private const GRAPH = 'https://graph.facebook.com/v27.0/';

    private const CALLBACK = 'https://portal.example/auth/publishing/meta/callback';

    private const VERIFIER = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    private const PAGE = [
        'id' => '123', 'name' => 'Local Store', 'is_published' => true, 'tasks' => ['CREATE_CONTENT'],
        'access_token' => 'page-private', 'instagram_business_account' => ['id' => '456', 'username' => 'local.shop'],
    ];

    private const BOTH = ['facebook', 'instagram'];

    private const PERMISSIONS = ['pages_show_list', 'pages_read_engagement', 'pages_manage_posts', 'instagram_basic', 'instagram_content_publish'];

    private MetaPublishing $provider;

    protected function setUp(): void
    {
        parent::setUp();
        $this->provider = new MetaPublishing;
        config([
            'services.agent_meta_publish.client_id' => '1234567',
            'services.agent_meta_publish.client_secret' => 'client-private',
            'services.facebook.graph_version' => 'v27.0',
            'services.facebook.system_user_token' => 'managed-private',
        ]);
    }

    private function consent(array $channels = self::BOTH): array
    {
        return $this->provider->choices(self::CALLBACK, 'code-private', $channels, self::VERIFIER);
    }

    private function fakeDiscovery(array $permissions = self::PERMISSIONS): void
    {
        Http::fake([
            self::GRAPH.'oauth/access_token' => Http::sequence()
                ->push(['token_type' => 'bearer', 'access_token' => 'short-private'])
                ->push(['token_type' => 'Bearer', 'access_token' => 'long-private']),
            self::GRAPH.'me/permissions*' => Http::response(['data' => array_map(
                fn ($permission) => ['permission' => $permission, 'status' => 'granted'], $permissions)]),
        ]);
    }

    #[TestWith([['instagram'], ['pages_show_list', 'pages_read_engagement', 'instagram_basic', 'instagram_content_publish']])]
    #[TestWith([['facebook'], ['pages_show_list', 'pages_read_engagement', 'pages_manage_posts']])]
    #[TestWith([self::BOTH, self::PERMISSIONS])]
    public function test_one_consent_requests_only_the_selected_organic_permissions(array $channels, array $expected): void
    {
        $url = $this->provider->authorizeUrl(self::CALLBACK, 'random', $channels, self::VERIFIER);
        $this->assertStringStartsWith('https://www.facebook.com/v27.0/dialog/oauth?', $url);
        parse_str(parse_url($url, PHP_URL_QUERY), $query);
        $this->assertSame('1234567', $query['client_id']);
        $this->assertSame(self::CALLBACK, $query['redirect_uri']);
        $this->assertSame('random', $query['state']);
        $this->assertSame('code', $query['response_type']);
        $this->assertSame('S256', $query['code_challenge_method']);
        $this->assertSame(rtrim(strtr(base64_encode(hash('sha256', self::VERIFIER, true)), '+/', '-_'), '='), $query['code_challenge']);
        $this->assertSame($expected, explode(',', $query['scope']));
        $this->assertStringNotContainsString('private', $url);
        $this->assertStringNotContainsString(self::VERIFIER, $url);
        Http::assertNothingSent();
    }

    public function test_matching_pages_and_professional_accounts_expose_only_selected_bindings(): void
    {
        $this->fakeDiscovery();
        Http::fake([self::GRAPH.'me/accounts*' => Http::sequence()
            ->push(['data' => [
                ['tasks' => ['ADVERTISE']] + self::PAGE,
                ['is_published' => false] + self::PAGE,
                ['id' => '12/3'] + self::PAGE,
                ['access_token' => "invalid\nheader"] + self::PAGE,
                ['id' => '777', 'tasks' => ['MANAGE'], 'instagram_business_account' => ['id' => '888', 'username' => 'test.brand']] + self::PAGE,
            ], 'paging' => ['next' => 'https://foreign.invalid/?access_token=hidden', 'cursors' => ['after' => 'next-cursor']]])
            ->push(['data' => [self::PAGE, self::PAGE, ['id' => '999', 'instagram_business_account' => null] + self::PAGE]])]);
        $choices = $this->consent();
        $this->assertSame(['instagram', 'facebook', 'instagram', 'facebook'], array_column($choices, 'channel'));
        $this->assertSame(['page_id' => '123', 'page_token' => 'page-private'], $choices[1]['binding']);
        $this->assertSame(['page_id' => '123', 'page_token' => 'page-private', 'instagram_id' => '456'], $choices[2]['binding']);
        $this->assertSame('Local Store (#123)', $choices[1]['label']);
        $this->assertStringContainsString('@local.shop', $choices[2]['label']);
        $this->assertStringNotContainsString('private', json_encode(array_column($choices, 'label')));
        $requests = Http::recorded()->pluck(0);
        $this->assertCount(5, $requests);
        foreach ($requests as $i => $request) {
            $this->assertStringStartsWith(self::GRAPH, $request->url());
            $this->assertStringNotContainsString('private', $request->url());
            if ($i < 2) {
                $this->assertSame('POST', $request->method());
                $this->assertSame('client-private', $request['client_secret']);
            } else {
                $this->assertTrue($request->hasHeader('Authorization', 'Bearer long-private'));
            }
        }
        $this->assertSame('code-private', $requests[0]['code']);
        $this->assertSame(self::VERIFIER, $requests[0]['code_verifier']);
        $this->assertSame(self::CALLBACK, $requests[0]['redirect_uri']);
        $this->assertSame('fb_exchange_token', $requests[1]['grant_type']);
        $this->assertSame('short-private', $requests[1]['fb_exchange_token']);
        $this->assertSame('next-cursor', $requests[4]['after']);
    }

    public function test_a_facebook_only_request_never_fetches_linked_profiles_or_offers_instagram(): void
    {
        $this->fakeDiscovery();
        Http::fake([self::GRAPH.'me/accounts*' => Http::response(['data' => [self::PAGE]])]);
        $this->assertSame(['facebook'], array_column($this->consent(['facebook']), 'channel'));
        Http::assertSent(fn (Request $request) => str_contains($request->url(), '/me/accounts')
            && ! str_contains($request['fields'], 'instagram'));
    }

    public function test_an_instagram_only_request_never_offers_facebook_and_skips_unlinked_pages(): void
    {
        $this->fakeDiscovery(['pages_show_list', 'pages_read_engagement', 'instagram_basic', 'instagram_content_publish']);
        Http::fake([self::GRAPH.'me/accounts*' => Http::response(['data' => [
            self::PAGE, ['id' => '999', 'instagram_business_account' => null] + self::PAGE,
        ]])]);
        $this->assertSame(['instagram'], array_column($this->consent(['instagram']), 'channel'));
    }

    #[TestWith(['facebook', ['pages_manage_posts']])]
    #[TestWith(['instagram', ['instagram_basic', 'instagram_content_publish']])]
    public function test_portfolio_discovery_requests_only_the_selected_channel_and_discards_the_user_token(string $channel, array $extra): void
    {
        $required = ['pages_show_list', 'pages_read_engagement', ...$extra, 'business_management'];
        $url = $this->provider->authorizeUrl(self::CALLBACK, 'state', [$channel], self::VERIFIER, true);
        parse_str(parse_url($url, PHP_URL_QUERY), $params);
        $this->assertSame($required, explode(',', $params['scope']));
        $this->fakeDiscovery($required);
        Http::fake([self::GRAPH.'me/accounts*' => Http::response(['data' => [
            ['is_published' => false] + self::PAGE, ['tasks' => ['ADVERTISE']] + self::PAGE, self::PAGE,
        ]])]);
        $options = $this->provider->choices(self::CALLBACK, 'code-private', [$channel], self::VERIFIER, true);
        $this->assertSame([$channel], array_column($options, 'channel'));
        $this->assertSame('page-private', $options[0]['binding']['page_token']);
        $this->assertStringNotContainsString('long-private', json_encode($options));
        Http::assertSentCount(4);
        Http::assertSent(fn (Request $r) => $r->method() === 'GET' && str_starts_with($r->url(), self::GRAPH.'me/accounts?'));
    }

    #[TestWith([true, []])]
    #[TestWith([false, ['business_management']])]
    #[TestWith([true, ['business_management', 'ads_read']])]
    #[TestWith([true, ['business_management', 'ads_management']])]
    public function test_portfolio_permission_must_match_intent_and_cannot_include_ad_access(bool $portfolio, array $granted): void
    {
        $this->fakeDiscovery([...self::PERMISSIONS, ...$granted]);
        $this->assertThrows(fn () => $this->provider->choices(self::CALLBACK, 'code-private', ['facebook'], self::VERIFIER, $portfolio), ExecutionBlocked::class);
        Http::assertSentCount(3);
    }

    public function test_empty_page_list_suggests_an_explicit_portfolio_retry(): void
    {
        $this->fakeDiscovery();
        Http::fake([self::GRAPH.'me/accounts*' => Http::response(['data' => []])]);
        $this->expectException(ExecutionBlocked::class);
        $this->expectExceptionMessage('business portfolio');
        $this->consent(['facebook']);
    }

    public function test_declined_permissions_prevent_account_discovery(): void
    {
        $this->fakeDiscovery(['pages_show_list', 'pages_read_engagement', 'instagram_basic']);
        $this->assertThrows(fn () => $this->consent(['instagram']), ExecutionBlocked::class);
        Http::assertSentCount(3);
    }

    public function test_a_grant_including_advertising_access_cannot_be_saved_as_an_organic_connection(): void
    {
        $this->fakeDiscovery([...self::PERMISSIONS, 'ads_management']);
        $this->assertThrows(fn () => $this->consent(), ExecutionBlocked::class);
        Http::assertSentCount(3);
    }

    public function test_unavailable_or_invalid_channels_cannot_start_a_flow_or_exchange_a_code(): void
    {
        $this->assertTrue($this->provider->ready());
        $this->assertThrows(fn () => $this->provider->authorizeUrl(self::CALLBACK, '', self::BOTH, self::VERIFIER), ExecutionBlocked::class);
        $this->assertThrows(fn () => $this->provider->choices(self::CALLBACK, '', self::BOTH, self::VERIFIER), ExecutionBlocked::class);
        $this->assertThrows(fn () => $this->provider->choices(self::CALLBACK, 'code', self::BOTH, 'invalid'), ExecutionBlocked::class);
        $this->assertThrows(fn () => $this->consent(['ads_management']), ExecutionBlocked::class);
        $this->assertThrows(fn () => $this->consent([]), ExecutionBlocked::class);
        config(['services.agent_meta_publish.client_secret' => '']);
        $this->assertFalse($this->provider->ready());
        $this->assertThrows(fn () => $this->consent(), ExecutionBlocked::class);
        Http::assertNothingSent();
    }

    public function test_exchange_errors_do_not_leak_tokens_or_follow_redirects(): void
    {
        Http::fake([self::GRAPH.'oauth/access_token' => Http::response(['error' => ['message' => 'provider-private']], 302, ['Location' => 'https://other.invalid/'])]);
        try {
            $this->consent();
            $this->fail('A redirect cannot supply a token.');
        } catch (ExecutionBlocked $e) {
            $this->assertStringNotContainsString('private', $e->getMessage());
            $this->assertNull($e->getPrevious());
        }
        Http::assertSentCount(1);
    }

    public function test_owner_token_is_used_for_preview_publish_and_readback_even_when_system_access_exists(): void
    {
        Http::fake([
            self::GRAPH.'123?*' => Http::response(['access_token' => 'ignore-me'] + self::PAGE),
            self::GRAPH.'me?*' => Http::response(['id' => '123']),
            self::GRAPH.'123/feed' => Http::response(['id' => '123_999']),
            self::GRAPH.'123_999?*' => Http::response(['id' => '123_999', 'is_published' => true, 'from' => ['id' => '123'], 'message' => 'Open today']),
        ]);
        $business = (new Customer)->forceFill(['id' => 5]);
        $channel = new FacebookPagePost;
        $binding = ['page_id' => '123', 'page_token' => 'owner-private'];
        $plan = $channel->prepare($business, $binding, ['message' => 'Open today']);
        $this->assertStringNotContainsString('private', json_encode($plan));
        $this->assertSame('123_999', $channel->execute($business, $binding, $plan['payload'], static fn () => null)['reference']);
        Http::assertSentCount(6);
        foreach (Http::recorded()->pluck(0) as $request) {
            $this->assertTrue($request->hasHeader('Authorization', 'Bearer owner-private'));
            $this->assertStringNotContainsString('access_token', $request->url());
        }
    }

    public function test_instagram_checks_linked_handle_and_owner_token_independently_of_ads(): void
    {
        config(['services.facebook.system_user_token' => null]);
        Http::fake([
            self::GRAPH.'123?*' => Http::response(self::PAGE),
            self::GRAPH.'me?*' => Http::response(['id' => '123']),
        ]);
        $photo = ['uuid' => '01a2a03c-30b7-7350-a05b-fb8f4020e7ea', 'digest' => 'approved', 'width' => 800, 'height' => 1000];
        $images = $this->createMock(PostImages::class);
        $images->method('snapshot')->willReturn($photo);
        $this->instance(PostImages::class, $images);
        $business = (new Customer)->forceFill(['id' => 5]);
        $binding = ['page_id' => '123', 'page_token' => 'owner-private', 'instagram_id' => '456'];
        $channel = new InstagramPost;
        $input = ['message' => 'Open today', 'asset_uuid' => $photo['uuid']];
        $plan = $channel->prepare($business, $binding, $input);
        $this->assertSame('@local.shop (#456)', $plan['preview']['Instagram account']);
        $this->assertStringNotContainsString('private', json_encode($plan));
        $binding['instagram_id'] = '999';
        $this->assertThrows(fn () => $channel->prepare($business, $binding, $input), ExecutionBlocked::class);
        foreach (Http::recorded()->pluck(0) as $request) {
            $this->assertTrue($request->hasHeader('Authorization', 'Bearer owner-private'));
        }
    }

    #[TestWith([null])]
    #[TestWith([''])]
    #[TestWith(['revoked'])]
    #[TestWith(["broken\nheader"])]
    public function test_invalid_or_revoked_owner_token_never_falls_back_to_a_platform_credential(?string $token): void
    {
        Http::fake([self::GRAPH.'123?*' => Http::response(['error' => 'private'], 401)]);
        $binding = ['page_id' => '123', 'page_token' => $token];
        $this->assertThrows(fn () => (new FacebookPagePost)->prepare(new Customer, $binding, ['message' => 'Open today']), ExecutionBlocked::class);
        Http::assertNotSent(fn (Request $request) => $request->hasHeader('Authorization', 'Bearer managed-private'));
    }
}
