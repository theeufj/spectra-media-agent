<?php

namespace Tests\Unit;

use App\Services\AgentWork\Knowledge\Cloud\CloudFailure;
use App\Services\AgentWork\Knowledge\Cloud\GoogleDrive;
use Google\Auth\FetchAuthTokenInterface;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class AgentDriveProviderTest extends TestCase
{
    private const CUSTOMER = '00000000-0000-4000-a000-000000000001';

    private const OTHER = '00000000-0000-4000-a000-000000000002';

    private const VIEWER = 'agent-viewer@sample-agents.iam.gserviceaccount.com';

    private const DRIVE = 'https://www.googleapis.com/drive/v3/files';

    protected function setUp(): void
    {
        parent::setUp();
        config(['knowledge_cloud.google.viewers' => [self::CUSTOMER => self::VIEWER]]);
    }

    private function credentials(): array
    {
        return ['viewer' => self::VIEWER, 'access_token' => 'drive-only', 'expires_at' => time() + 3500];
    }

    private function file(): array
    {
        return [
            'id' => 'google_42', 'name' => 'Our rates', 'mimeType' => 'application/vnd.google-apps.spreadsheet',
            'sharedWithMeTime' => '2026-11-23T16:10:15.000Z', 'trashed' => false,
            'capabilities' => ['canDownload' => true, 'canComment' => false, 'canEdit' => false],
        ];
    }

    public function test_only_dedicated_service_accounts_are_accepted_and_removed_mappings_invalidate_cached_grants(): void
    {
        $drive = app(GoogleDrive::class);
        $this->assertTrue($drive->configured());
        $this->assertSame(self::VIEWER, $drive->viewer(self::CUSTOMER));
        $this->assertNull($drive->viewer(self::OTHER));
        config(['knowledge_cloud.google.viewers' => [self::CUSTOMER => self::VIEWER, self::OTHER => strtoupper(self::VIEWER)]]);
        $this->assertFalse($drive->configured());
        config(['knowledge_cloud.google.viewers' => ['*' => self::VIEWER, self::CUSTOMER => 'someone@gmail.com']]);
        $this->assertFalse($drive->configured());
        try {
            $drive->browse($this->credentials(), '', null, null);
            $this->fail('Removed viewer should be rejected.');
        } catch (CloudFailure $error) {
            $this->assertTrue($error->revoked);
        }
        Http::assertNothingSent();
    }

    public function test_iam_mints_only_a_drive_readonly_token_and_only_that_token_reaches_drive(): void
    {
        $iam = 'https://iamcredentials.googleapis.com/v1/projects/-/serviceAccounts/'.self::VIEWER.':generateAccessToken';
        $runtime = $this->createMock(FetchAuthTokenInterface::class);
        $runtime->expects($this->once())->method('fetchAuthToken')->willReturn(['access_token' => 'iam-only']);
        $drive = new GoogleDrive($runtime);
        Http::fake([
            $iam => Http::response(['accessToken' => 'new-drive-token', 'expireTime' => gmdate('c', time() + 3600)]),
            self::DRIVE.'*' => Http::response(['files' => [$this->file()]]),
        ]);
        $credentials = $drive->renew(array_replace($this->credentials(), ['expires_at' => time() + 15]));
        $this->assertSame(self::VIEWER, $credentials['viewer']);
        $this->assertSame('new-drive-token', $credentials['access_token']);
        $this->assertSame($credentials, $drive->renew($credentials));
        $drive->browse($credentials, '', null, null);
        Http::assertSentCount(2);
        Http::assertSent(fn (Request $r) => $r->method() === 'POST' && $r->url() === $iam
            && $r->hasHeader('Authorization', 'Bearer iam-only') && $r->data() === [
                'scope' => ['https://www.googleapis.com/auth/drive.readonly'], 'lifetime' => '3600s',
            ]);
        Http::assertSent(fn (Request $r) => $r->method() === 'GET' && str_starts_with($r->url(), self::DRIVE)
            && $r->hasHeader('Authorization', 'Bearer new-drive-token'));
    }

    public function test_rejects_missing_and_malformed_iam_tokens_without_calling_drive(): void
    {
        $runtime = $this->createMock(FetchAuthTokenInterface::class);
        $runtime->method('fetchAuthToken')->willReturn(['access_token' => 'iam-only']);
        Http::fakeSequence('https://iamcredentials.googleapis.com/*')
            ->push(['accessToken' => 'bad-token', 'expireTime' => gmdate('c', time() - 60)])
            ->push(['accessToken' => "invalid\ntoken", 'expireTime' => gmdate('c', time() + 3600)])
            ->push(['accessToken' => 'bad-token'])
            ->push(['error' => 'sensitive'], 403);
        foreach ([false, false, false, true] as $revoked) {
            try {
                (new GoogleDrive($runtime))->browse(['viewer' => self::VIEWER], '', null, null);
                $this->fail('Expected an IAM error.');
            } catch (CloudFailure $error) {
                $this->assertSame($revoked, $error->revoked);
                $this->assertStringNotContainsString('sensitive', $error->getMessage());
            }
        }
        Http::assertSentCount(4);
        Http::assertNotSent(fn (Request $r) => str_starts_with($r->url(), self::DRIVE));
    }

    public function test_runtime_auth_errors_are_sanitised_before_reporting(): void
    {
        $runtime = $this->createMock(FetchAuthTokenInterface::class);
        $runtime->method('fetchAuthToken')->willThrowException(new \RuntimeException('sensitive account info'));
        try {
            (new GoogleDrive($runtime))->renew(['viewer' => self::VIEWER]);
            $this->fail('Expected an unavailable authentication error.');
        } catch (CloudFailure $error) {
            $this->assertStringNotContainsString('sensitive', $error->getMessage());
            $this->assertNull($error->getPrevious());
        }
        Http::assertNothingSent();
    }

    public function test_browse_filters_unsafe_entries_and_escapes_search_without_exposing_raw_metadata(): void
    {
        $file = $this->file();
        $files = [$file];
        foreach (self::denied() as [$patch]) {
            $files[] = array_replace_recursive($file, $patch);
        }
        Http::fake([self::DRIVE.'*' => Http::response(['nextPageToken' => 'next', 'files' => $files])]);
        $result = (new GoogleDrive)->browse($this->credentials(), "Sam's \\ rates", null, 'page2');
        $this->assertSame(['items' => [['id' => 'google_42', 'title' => 'Our rates', 'folder' => false]], 'cursor' => 'next'], $result);
        Http::assertSent(function (Request $r) {
            parse_str(parse_url($r->url(), PHP_URL_QUERY), $q);

            return $q['q'] === "sharedWithMe = true and trashed = false and name contains 'Sam\\'s \\\\ rates'"
                && $q['pageToken'] === 'page2' && $q['supportsAllDrives'] === 'true';
        });
    }

    public function test_empty_and_filtered_pages_preserve_continuation(): void
    {
        Http::fakeSequence(self::DRIVE.'*')->push(['nextPageToken' => 'more'])->push(['files' => []]);
        $drive = new GoogleDrive;
        $this->assertSame(['items' => [], 'cursor' => 'more'], $drive->browse($this->credentials(), '', null, null));
        $this->assertSame(['items' => [], 'cursor' => null], $drive->browse($this->credentials(), '', null, 'more'));
    }

    public static function denied(): iterable
    {
        yield 'public only' => [['sharedWithMeTime' => null]];
        yield 'trashed' => [['trashed' => true]];
        yield 'editable' => [['capabilities' => ['canEdit' => true]]];
        yield 'commenter' => [['capabilities' => ['canComment' => true]]];
        yield 'unverified' => [['capabilities' => ['canEdit' => null]]];
        yield 'restricted' => [['capabilities' => ['canDownload' => false]]];
        yield 'shortcut' => [['mimeType' => 'application/vnd.google-apps.shortcut']];
        yield 'folder' => [['mimeType' => 'application/vnd.google-apps.folder']];
        yield 'oversized' => [['mimeType' => 'text/plain', 'size' => '5242881']];
    }

    #[DataProvider('denied')]
    public function test_rechecks_access_before_downloading(array $patch): void
    {
        Http::fake([self::DRIVE.'*' => Http::response(array_replace_recursive($this->file(), $patch))]);
        try {
            (new GoogleDrive)->download($this->credentials(), 'google_42');
            $this->fail('An ineligible file reached download.');
        } catch (CloudFailure $error) {
            $this->assertTrue($error->revoked);
        }
        Http::assertSentCount(1);
    }

    public function test_export_uses_pdf_for_native_files_and_media_for_uploads(): void
    {
        $url = self::DRIVE.'/google_42';
        $sequence = Http::fakeSequence($url.'*');
        $drive = new GoogleDrive;
        foreach (['document', 'spreadsheet', 'presentation'] as $type) {
            $sequence->push(['mimeType' => 'application/vnd.google-apps.'.$type] + $this->file())->push('%PDF-data');
            $this->assertSame(['filename' => 'Our rates.pdf', 'bytes' => '%PDF-data'], $drive->download($this->credentials(), 'google_42'));
        }
        $sequence->push(['mimeType' => 'text/markdown', 'name' => 'Guide.md'] + $this->file())->push('# Guide');
        $this->assertSame(['filename' => 'Guide.md', 'bytes' => '# Guide'], $drive->download($this->credentials(), 'google_42'));
        Http::assertSentCount(8);
        $this->assertCount(3, Http::recorded(fn (Request $r) => $r->url() === $url.'/export?mimeType=application%2Fpdf'));
        Http::assertSent(fn (Request $r) => $r->url() === $url.'?alt=media&supportsAllDrives=true');
        Http::assertNotSent(fn (Request $r) => $r->method() !== 'GET' || ! $r->hasHeader('Authorization', 'Bearer drive-only'));
    }

    public function test_rejects_unsafe_ids_without_requests(): void
    {
        try {
            (new GoogleDrive)->download($this->credentials(), '../another?alt=media');
            $this->fail('Invalid ID.');
        } catch (CloudFailure) {
            Http::assertNothingSent();
        }
    }

    public function test_refuses_excessive_exports_and_redirects(): void
    {
        Http::fakeSequence(self::DRIVE.'*')
            ->push($this->file())->push(str_repeat('x', 5242881))
            ->push($this->file())->push('', 302, ['Location' => 'https://example.org']);
        foreach (range(1, 2) as $_) {
            try {
                (new GoogleDrive)->download($this->credentials(), 'google_42');
                $this->fail('Expected a bounded response.');
            } catch (CloudFailure $error) {
                $this->assertFalse($error->revoked);
            }
        }
        Http::assertSentCount(4);
    }

    public function test_distinguishes_usage_limits_from_lost_access(): void
    {
        Http::fakeSequence(self::DRIVE.'*')
            ->push(['error' => ['errors' => [['reason' => 'rateLimitExceeded']]]], 403)
            ->push(['error' => 'sensitive data'], 403)
            ->push([], 404);
        foreach ([false, true, true] as $revoked) {
            try {
                (new GoogleDrive)->download($this->credentials(), 'google_42');
                $this->fail('Expected a failure.');
            } catch (CloudFailure $error) {
                $this->assertSame($revoked, $error->revoked);
                $this->assertStringNotContainsString('sensitive data', $error->getMessage());
            }
        }
    }
}
