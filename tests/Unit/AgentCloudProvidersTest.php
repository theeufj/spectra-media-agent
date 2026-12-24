<?php

namespace Tests\Unit;

use App\Services\AgentWork\Knowledge\Cloud\CloudFailure;
use App\Services\AgentWork\Knowledge\Cloud\Notion;
use App\Services\AgentWork\Knowledge\Cloud\OneDrive;
use App\Services\AgentWork\Knowledge\Cloud\ProviderHttp;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class AgentCloudProvidersTest extends TestCase
{
    private const GRAPH = 'https://graph.microsoft.com/v1.0/me/drive/';

    private const NOTION = 'https://api.notion.com/v1/';

    private const PAGE = 'c16855c2-3367-48fc-984f-035877b02925';

    private const CURSOR = '2d2359ed-3334-4f92-adcc-cdccccfb722d';

    private const CREDENTIALS = ['access_token' => 'secret-token'];

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['onedrive', 'notion'] as $key) {
            config(['knowledge_cloud.'.$key => [
                'client_id' => 'client-id', 'client_secret' => 'secret-value',
                'redirect_uri' => "https://sitetospend.com/auth/knowledge/{$key}/callback",
            ]]);
        }
    }

    public function test_onedrive_requests_only_delegated_read_with_pkce_and_rotates_refresh_token(): void
    {
        $provider = new OneDrive;
        $verifier = str_repeat('a', 50);
        $authorization = $provider->authorize('test-state', $verifier);
        parse_str(parse_url($authorization, PHP_URL_QUERY), $params);
        $this->assertSame('https://graph.microsoft.com/Files.Read offline_access', $params['scope']);
        $this->assertSame('test-state', $params['state']);
        $this->assertSame('S256', $params['code_challenge_method']);
        $this->assertSame(rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='), $params['code_challenge']);
        $this->assertStringNotContainsString($verifier, $authorization);
        $this->assertStringNotContainsString('secret-value', $authorization);

        $grant = ['token_type' => 'Bearer', 'scope' => 'Files.Read', 'expires_in' => 3600, 'access_token' => 'secret'];
        Http::fake(['https://login.microsoftonline.com/common/oauth2/v2.0/token' => Http::sequence()
            ->push($grant + ['refresh_token' => 'original'])
            ->push($grant + ['refresh_token' => 'rotated'])]);
        $credentials = $provider->exchange('test-code', $verifier);
        $this->assertSame($credentials, $provider->renew($credentials));
        $this->travel(60)->minutes();
        $this->assertSame('rotated', $provider->renew($credentials)['refresh_token']);
        Http::assertSentCount(2);
        Http::assertSent(fn (Request $r) => $r->isForm() && $r['grant_type'] === 'authorization_code' && $r['code_verifier'] === $verifier && $r['code'] === 'test-code'
            && $r['scope'] === $params['scope'] && $r['redirect_uri'] === $params['redirect_uri']);
        Http::assertSent(fn (Request $r) => $r['grant_type'] === 'refresh_token' && $r['refresh_token'] === 'original');
    }

    public function test_unexpected_scopes_are_rejected_without_leaking_the_token(): void
    {
        Http::fake(['*' => Http::response([
            'token_type' => 'bearer', 'access_token' => 'secret', 'refresh_token' => 'secret',
            'expires_in' => 3600, 'scope' => 'Files.Read Files.ReadWrite', 'bot_id' => self::PAGE, 'workspace_id' => self::CURSOR,
        ])]);
        foreach ([new OneDrive, new Notion] as $provider) {
            try {
                $provider->exchange('private-code', 'verifier');
                $this->fail('A write scope was accepted.');
            } catch (CloudFailure $failure) {
                $this->assertTrue($failure->revoked);
                $this->assertStringNotContainsString('secret', $failure->getMessage());
            }
        }
    }

    public function test_onedrive_picker_exposes_only_supported_items_and_does_not_follow_next_links(): void
    {
        Http::fake(['*' => Http::sequence()
            ->push(['value' => [
                ['id' => 'folder1', 'name' => 'Assets', 'folder' => []],
                ['id' => '123!DOC', 'name' => 'Budget.XLSX', 'file' => [], '@microsoft.graph.downloadUrl' => 'https://secret'],
                ['id' => 'not-supported', 'name' => 'Poster.jpg', 'file' => []],
                ['id' => 'remote', 'name' => 'Unlinked.txt', 'file' => [], 'remoteItem' => []],
            ], '@odata.nextLink' => 'https://untrusted.invalid/path?$skipToken=opaque-private-value'])
            ->push(['value' => []])]);
        $provider = new OneDrive;
        $page = $provider->browse(self::CREDENTIALS, '', 'folder2', null);
        $this->assertSame([
            ['id' => 'folder1', 'title' => 'Assets', 'folder' => true],
            ['id' => '123!DOC', 'title' => 'Budget.XLSX', 'folder' => false],
        ], $page['items']);
        $this->assertStringNotContainsString('secret', json_encode($page));
        $this->assertSame('opaque-private-value', $page['cursor']);
        $provider->browse(self::CREDENTIALS, '', 'folder2', $page['cursor']);
        Http::assertSent(function (Request $request) {
            parse_str(parse_url($request->url(), PHP_URL_QUERY), $params);

            return $request->method() === 'GET' && str_starts_with($request->url(), self::GRAPH.'items/folder2/children?')
                && ($params['$skiptoken'] ?? '') === 'opaque-private-value';
        });
        Http::assertSentCount(2);
    }

    public function test_onedrive_converts_word_to_pdf_without_forwarding_authorization(): void
    {
        $location = 'https://example-my.sharepoint.com/personal/download?signature=private';
        Http::fake(['*' => Http::sequence()
            ->push(['id' => 'document', 'file' => [], 'name' => 'Handbook.docx'])
            ->push('', 302, ['Location' => $location])
            ->push('%PDF-1.7 test')]);
        $file = (new OneDrive)->download(self::CREDENTIALS, 'document');
        $this->assertSame(['filename' => 'Handbook.pdf', 'bytes' => '%PDF-1.7 test'], $file);
        Http::assertSent(fn (Request $r) => $r->url() === self::GRAPH.'items/document/content?format=pdf'
            && $r->hasHeader('Authorization', 'Bearer secret-token'));
        Http::assertSent(fn (Request $r) => $r->url() === $location && ! $r->hasHeader('Authorization'));
        Http::assertNotSent(fn (Request $r) => $r->method() !== 'GET');
    }

    public function test_onedrive_reads_personal_files_without_sending_graph_credentials_to_the_download_host(): void
    {
        $location = 'https://my.microsoftpersonalcontent.com/download?signature=private';
        Http::fake(['*' => Http::sequence()
            ->push(['id' => 'document', 'file' => [], 'name' => 'Handbook.txt'])
            ->push('', 302, ['Location' => $location])
            ->push('Sample guidance')]);

        $file = (new OneDrive)->download(self::CREDENTIALS, 'document');

        $this->assertSame(['filename' => 'Handbook.txt', 'bytes' => 'Sample guidance'], $file);
        Http::assertSent(fn (Request $r) => $r->url() === $location && $r->method() === 'GET' && ! $r->hasHeader('Authorization'));
        Http::assertSentCount(3);
    }

    public function test_onedrive_search_keeps_the_filter_inside_the_query_and_accepts_only_graph_continuations(): void
    {
        Http::fake(['*' => Http::response(['value' => [],
            '@odata.nextLink' => self::GRAPH."root/search(query='price')&skipToken=test%2B1",
        ])]);
        $page = (new OneDrive)->browse(self::CREDENTIALS, "Eve's price", null, null);
        $this->assertSame('test+1', $page['cursor']);
        Http::assertSent(fn (Request $request) => str_starts_with(rawurldecode($request->url()),
            self::GRAPH."root/search(q='Eve''s price')?"));
    }

    public function test_onedrive_never_follows_a_second_download_redirect(): void
    {
        Http::fake(['*' => Http::sequence()
            ->push(['id' => 'doc', 'file' => [], 'name' => 'Handbook.md'])
            ->push('', 302, ['Location' => 'https://example.files.1drv.com/attachment'])
            ->push('', 302, ['Location' => 'https://elsewhere.invalid/collection'])]);
        try {
            (new OneDrive)->download(self::CREDENTIALS, 'doc');
            $this->fail('A second download redirect was accepted.');
        } catch (CloudFailure $failure) {
            $this->assertFalse($failure->revoked);
            Http::assertSentCount(3);
        }
    }

    public static function redirectCases(): array
    {
        return [
            ['https://site.sharepoint.com.elsewhere.invalid/path'],
            ['https://my.microsoftpersonalcontent.com.elsewhere.invalid/path'],
            ['https://other.my.microsoftpersonalcontent.com/path'],
            ['https://my.microsoftpersonalcontent.com@elsewhere.invalid/path'],
            ['http://my.microsoftpersonalcontent.com/path'],
            ['https://site.sharepoint.com:8888/path'],
            ['https://site.sharepoint.com@elsewhere.invalid/path'],
            ['http://site.sharepoint.com/path'],
            ['https://127.0.0.1/secret'],
        ];
    }

    #[DataProvider('redirectCases')]
    public function test_download_rejects_untrusted_destinations(string $location): void
    {
        Http::fake(['*' => Http::sequence()
            ->push(['id' => 'document', 'file' => [], 'name' => 'Handbook.pdf'])
            ->push('', 302, ['Location' => $location])]);
        try {
            (new OneDrive)->download(self::CREDENTIALS, 'document');
            $this->fail('An invalid destination was followed.');
        } catch (CloudFailure $failure) {
            $this->assertStringNotContainsString($location, $failure->getMessage());
            Http::assertSentCount(2);
        }
    }

    public function test_notion_uses_http_basic_and_limits_rotations_to_the_original_workspace_and_bot(): void
    {
        $notion = new Notion;
        $authorization = $notion->authorize('nonce', 'not-sent');
        parse_str(parse_url($authorization, PHP_URL_QUERY), $params);
        $this->assertSame('user', $params['owner']);
        $this->assertSame('nonce', $params['state']);
        $this->assertStringNotContainsString('secret-value', $authorization);
        $grant = ['access_token' => 'access', 'refresh_token' => 'refresh', 'expires_in' => 1800, 'bot_id' => self::PAGE,
            'workspace_id' => self::CURSOR, 'owner' => ['name' => 'private']];
        Http::fake([self::NOTION.'oauth/token' => Http::sequence()->push($grant)->push(['workspace_id' => self::PAGE] + $grant)]);
        $credentials = $notion->exchange('code', '');
        $this->assertArrayNotHasKey('owner', $credentials);
        $this->assertSame($credentials, $notion->renew($credentials));
        Http::assertSent(fn (Request $r) => $r->method() === 'POST' && $r->isJson() && $r['code'] === 'code'
            && $r->hasHeader('Authorization', 'Basic '.base64_encode('client-id:secret-value')));
        $this->travel(31)->minutes();
        $this->expectException(CloudFailure::class);
        $notion->renew($credentials);
    }

    public function test_notion_lists_only_accessible_pages_reads_the_selected_page_and_removes_signed_urls(): void
    {
        $page = ['object' => 'page', 'id' => self::PAGE, 'in_trash' => false, 'properties' => [
            'Product' => ['type' => 'title', 'title' => [['plain_text' => 'Pricing'], ['plain_text' => ' guide']]],
        ]];
        Http::fake(['*' => Http::sequence()
            ->push(['results' => [$page, ['object' => 'data_source'] + $page, ['in_trash' => true] + $page],
                'next_cursor' => self::CURSOR, 'has_more' => true])
            ->push($page)
            ->push(['id' => self::PAGE, 'markdown' => "# Prices\n![plan](https://store.example.com/x?X-Amz-Signature=private)\nText.", 'truncated' => false])]);
        $notion = new Notion;
        $result = $notion->browse(self::CREDENTIALS, 'Price', null, null);
        $this->assertSame([['id' => self::PAGE, 'title' => 'Pricing guide', 'folder' => false]], $result['items']);
        $this->assertSame(self::CURSOR, $result['cursor']);
        $file = $notion->download(self::CREDENTIALS, self::PAGE);
        $this->assertSame('Pricing guide.md', $file['filename']);
        $this->assertStringContainsString('Text.', $file['bytes']);
        $this->assertStringNotContainsString('private', $file['bytes']);
        Http::assertSent(fn (Request $r) => $r->method() === 'POST' && $r->url() === self::NOTION.'search'
            && $r['query'] === 'Price' && $r['filter'] === ['property' => 'object', 'value' => 'page']);
        Http::assertSent(fn (Request $r) => $r->method() === 'GET' && $r->url() === self::NOTION.'pages/'.self::PAGE.'/markdown'
            && $r->hasHeader('Authorization', 'Bearer secret-token') && $r->hasHeader('Notion-Version'));
        Http::assertSentCount(3);
    }

    public function test_notion_refuses_partial_markdown_and_stops_before_reading_a_trashed_page(): void
    {
        $page = ['object' => 'page', 'id' => self::PAGE];
        Http::fake(['*' => Http::sequence()
            ->push($page)
            ->push(['id' => self::PAGE, 'markdown' => 'Private partial data', 'unknown_block_ids' => [self::CURSOR], 'truncated' => true])
            ->push(['in_trash' => true] + $page)]);
        $notion = new Notion;
        foreach ([false, true] as $revoked) {
            try {
                $notion->download(self::CREDENTIALS, self::PAGE);
                $this->fail('Incomplete or deleted page accepted.');
            } catch (CloudFailure $failure) {
                $this->assertSame($revoked, $failure->revoked);
                $this->assertStringNotContainsString('Private', $failure->getMessage());
            }
        }
        Http::assertSentCount(3);
    }

    public function test_cloud_transport_is_bounded_and_refuses_redirects_truncated_bodies_and_provider_errors(): void
    {
        Http::fake(['*' => Http::sequence()
            ->push('private', 404)
            ->push('private', 429)
            ->push('', 302, ['Location' => 'https://untrusted.invalid/'])
            ->push('partial', 200, ['Content-Length' => '8'])
            ->push(str_repeat('a', 5 * 1024 * 1024 + 1))]);
        foreach ([true, false, false, false, false] as $revoked) {
            try {
                ProviderHttp::bytes(ProviderHttp::get(self::GRAPH.'private'));
                $this->fail('Unsafe response accepted.');
            } catch (CloudFailure $failure) {
                $this->assertSame($revoked, $failure->revoked);
                $this->assertStringNotContainsString('private', $failure->getMessage());
            }
        }
        Http::assertSentCount(5);
    }
}
