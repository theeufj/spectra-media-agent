<?php

namespace Tests\Unit;

use App\Services\AgentWork\Connectors\WebsiteMatch;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class WebsiteMatchTest extends TestCase
{
    public function test_only_http_websites_with_a_dns_name_can_be_compared(): void
    {
        $this->assertTrue(WebsiteMatch::canCompare('https://www.example.com/'));
        $this->assertTrue(WebsiteMatch::canCompare('http://EXAMPLE.COM./shop'));
        foreach (['', 'https://203.0.113.1', 'https://[2001:db8::1]/', 'https://localhost', 'file:///folder/a.html'] as $site) {
            $this->assertFalse(WebsiteMatch::canCompare($site));
            $this->assertSame('unverified', WebsiteMatch::ga4($site, ['https://example.com/'])['status']);
        }
    }

    public function test_ga4_compares_web_stream_hosts_without_claiming_exclusive_traffic(): void
    {
        $site = 'https://Example.com./shop';
        $stream = 'http://WWW.example.com/';
        $other = 'https://another.example.org/';
        $this->assertSame('matched', WebsiteMatch::ga4($site, [$stream, 'https://example.com/news'])['status']);
        $this->assertSame('mixed', WebsiteMatch::ga4($site, [$other, $stream])['status']);
        $this->assertSame('mismatch', WebsiteMatch::ga4($site, [$other, 'https://notexample.com/'])['status']);
        $this->assertSame('mismatch', WebsiteMatch::ga4($site, ['https://example.com.evil.org/'])['status']);
        $this->assertSame('mismatch', WebsiteMatch::ga4('https://brand.com.au', ['https://other.com.au/'])['status']);
        $this->assertSame('unverified', WebsiteMatch::ga4($site, ['https://app.example.com/'])['status']);
        $this->assertSame('unverified', WebsiteMatch::ga4('https://app.example.com', [$stream])['status']);
    }

    public function test_ga4_missing_or_incomplete_metadata_is_never_a_match_or_definite_mismatch(): void
    {
        foreach ([[], [''], [null], [123], [['defaultUri' => 'https://example.com']], ['https://example.com', null], [null, 'https://other.example']] as $uris) {
            $result = WebsiteMatch::ga4('https://example.com', $uris);
            $this->assertSame('unverified', $result['status']);
            $this->assertNotEmpty($result['recommendation']);
        }
    }

    public function test_search_console_domain_properties_cover_subdomains_on_label_boundaries(): void
    {
        $domain = 'sc-domain:ExAmPlE.com.';
        $this->assertSame('matched', WebsiteMatch::searchConsole('https://example.com/', $domain)['status']);
        $this->assertSame('matched', WebsiteMatch::searchConsole('http://store.au.example.com/shop', $domain)['status']);
        $this->assertSame('mismatch', WebsiteMatch::searchConsole('https://notexample.com/', $domain)['status']);
        $this->assertSame('mismatch', WebsiteMatch::searchConsole('https://example.com.unrelated.test/', $domain)['status']);
        $this->assertSame('mismatch', WebsiteMatch::searchConsole('https://example.com/', 'sc-domain:store.example.com')['status']);
        $this->assertSame('unverified', WebsiteMatch::searchConsole('https://example.com/', 'sc-domain:com')['status']);
    }

    public function test_url_prefix_properties_require_matching_origin_and_path(): void
    {
        $site = 'https://www.example.com/shop/cart?item=private';
        $this->assertSame('matched', WebsiteMatch::searchConsole($site, 'https://WWW.EXAMPLE.COM:443/shop/')['status']);
        $this->assertSame('matched', WebsiteMatch::searchConsole($site, 'https://www.example.com')['status']);
        foreach (['https://example.com/', 'http://www.example.com/', 'https://www.example.com:8080/',
            'https://www.example.com/Shop/', 'https://www.example.com/blog/'] as $prefix) {
            $this->assertSame('mismatch', WebsiteMatch::searchConsole($site, $prefix)['status']);
        }
        $this->assertSame('mismatch', WebsiteMatch::searchConsole('https://example.com/shopper', 'https://example.com/shop/')['status']);
        $this->assertSame('mismatch', WebsiteMatch::searchConsole('https://example.com/shop/../blog', 'https://example.com/shop/')['status']);
    }

    public function test_findings_show_only_the_hosts_needed_for_repair(): void
    {
        $site = 'https://sitetospend.com/private?key=private';
        $stream = 'https://www.papsnap.com/private?code=private#private';
        foreach ([WebsiteMatch::ga4($site, [$stream]), WebsiteMatch::searchConsole($site, 'https://www.papsnap.com/private/')] as $result) {
            $this->assertSame('mismatch', $result['status']);
            $this->assertStringContainsString('sitetospend.com', $result['message']);
            $this->assertStringContainsString('www.papsnap.com', $result['message']);
            $this->assertStringNotContainsString('private', implode(' ', $result));
            $this->assertNotEmpty($result['recommendation']);
        }
    }

    public static function malformed(): iterable
    {
        foreach (['ftp://private.example.com', 'https://private:abc@example.com', 'https://@private.example.com',
            'https://private.example.com:999999', "https://private.example.com\n", 'https://private..com',
            'https://private.example.com\\@example.com/', 'https://private%2eexample.com', 'https://127.0.0.1/private',
            'https://'.str_repeat('private.', 30).'example.com'] as $invalid) {
            yield [$invalid];
        }
    }

    #[DataProvider('malformed')]
    public function test_invalid_website_or_property_is_flagged_without_echoing_input(string $bad): void
    {
        $site = 'https://example.com';
        foreach ([WebsiteMatch::ga4($bad, [$site]), WebsiteMatch::ga4($site, [$bad]),
            WebsiteMatch::searchConsole($bad, 'sc-domain:example.com'), WebsiteMatch::searchConsole($site, $bad),
            WebsiteMatch::searchConsole($site, 'sc-domain:'.$bad)] as $result) {
            $this->assertSame('unverified', $result['status']);
            $this->assertStringNotContainsString('private', implode(' ', $result));
        }
    }
}
