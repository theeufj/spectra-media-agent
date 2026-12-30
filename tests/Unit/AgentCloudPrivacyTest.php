<?php

namespace Tests\Unit;

use App\Services\AgentWork\Knowledge\Cloud\CloudPrivacy;
use Illuminate\Http\Request as HttpRequest;
use Laravel\Nightwatch\Records\Request;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AgentCloudPrivacyTest extends TestCase
{
    public static function sensitivePaths(): array
    {
        return [
            ['/book-a-consultation?service=paid-advertising', '/book-a-consultation'],
            ['/book-a-consultation/', '/book-a-consultation'],
            ['/admin/agents/consultations?status=pending', '/admin/agents/consultations'],
            ['/admin/agents/consultations/15/contacted', '/admin/agents/consultations'],
            ['/auth/agents/ads/microsoft_ads/callback?code=secret&state=private', '/auth/agents/ads/[redacted]/callback'],
            ['/auth/agents/ads/google_ads/callback?code=secret', '/auth/agents/ads/[redacted]/callback'],
            ['/businesses/acme/agents/ads/microsoft_ads/select', '/businesses/[redacted]/agents/ads'],
            ['/auth/google/callback?code=secret&state=private', '/auth/google/callback'],
            ['/businesses/acme/agents/google/ga4/select', '/businesses/[redacted]/agents/google'],
            ['/auth/knowledge/onedrive/callback?code=secret&state=private', '/auth/knowledge/[redacted]/callback'],
            ['/auth/knowledge/notion/callback?code=secret', '/auth/knowledge/[redacted]/callback'],
            ['/businesses/acme/agents/knowledge', '/businesses/[redacted]/agents/knowledge'],
            ['/businesses/acme/agents/knowledge/cloud/item/browse?query=secret', '/businesses/[redacted]/agents/knowledge'],
        ];
    }

    #[DataProvider('sensitivePaths')]
    public function test_callback_and_search_data_is_removed_from_diagnostics_and_referrers(string $path, string $safe): void
    {
        $url = 'https://sitetospend.com'.$path;
        $this->assertSame($safe, CloudPrivacy::redactedPath($path));
        $record = $this->record($url, 'https://sitetospend.com/home');
        CloudPrivacy::redactRequest($record);
        $this->assertSame($safe, $record->url);
        $this->assertSame([], $record->payload->all());
        $this->assertFalse($record->headers->has('referer'));

        $next = $this->record('https://sitetospend.com/home', $url);
        CloudPrivacy::redactRequest($next);
        $this->assertFalse($next->headers->has('referer'));
        $this->assertSame('https://sitetospend.com/home', $next->url);
        $this->assertSame(['field' => 'value'], $next->payload->all());
    }

    private function record(string $url, string $referer): Request
    {
        $incoming = HttpRequest::create($url, 'POST', ['field' => 'value'], server: ['HTTP_REFERER' => $referer]);

        return new Request('POST', $url, '', [], '', '', '', '', 1, 500, 1, 1,
            clone $incoming->headers, clone $incoming->request, clone $incoming->files);
    }
}
