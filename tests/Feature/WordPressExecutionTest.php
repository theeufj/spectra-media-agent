<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Services\AgentWork\Execution\ExecutionBlocked;
use App\Services\AgentWork\Execution\WordPressPage;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Tests\TestCase;

final class WordPressExecutionTest extends TestCase
{
    private const ENDPOINT = 'https://1.1.1.1/wp-json/wp/v2/pages/42';

    private const BINDING = ['host' => '1.1.1.1', 'page_id' => 42, 'username' => 'limited-editor', 'application_password' => 'fake-application-secret'];

    private const PAGE = [
        'id' => 42, 'type' => 'page', 'status' => 'publish', 'link' => 'https://1.1.1.1/services/', 'password' => '',
        'modified_gmt' => '2026-10-23T12:34:56', 'title' => ['raw' => 'Services'], 'excerpt' => ['raw' => 'Browse our services.'],
        'content' => ['raw' => 'do-not-store'], 'private_field' => 'do-not-store',
    ];

    private Customer $business;

    private WordPressPage $wordpress;

    protected function setUp(): void
    {
        parent::setUp();
        $this->business = (new Customer)->forceFill(['id' => 14, 'website' => 'https://1.1.1.1/']);
        $this->wordpress = app(WordPressPage::class);
    }

    private function prepare(array $input = ['title' => 'Bike repairs']): array
    {
        return $this->wordpress->prepare($this->business, self::BINDING, $input);
    }

    public function test_one_pinned_update_after_exact_review_and_a_fresh_authenticated_readback(): void
    {
        $calls = [];
        $changes = ['title' => 'Bike repairs', 'excerpt' => 'Book a bicycle repair.'];
        Http::fake(function (Request $request, array $options) use (&$calls) {
            $calls[] = [$request, $options];
            $page = count($calls) === 4 ? [
                'title' => ['raw' => 'Bike repairs'], 'excerpt' => ['raw' => 'Book a bicycle repair.'],
                'modified_gmt' => '2026-10-23T12:36:00',
            ] + self::PAGE : self::PAGE;

            return Http::response($request->method() === 'GET' ? $page : ['id' => 42]);
        });
        $review = $this->prepare($changes);
        Http::assertSentCount(1);
        $this->assertSame('Services', $review['preview']['Current title']);
        $this->assertSame('Browse our services.', $review['preview']['Current excerpt']);
        $this->assertSame($changes['title'], $review['preview']['New title']);
        $this->assertSame($changes['excerpt'], $review['preview']['New excerpt']);
        $this->assertStringContainsString('https://1.1.1.1/services/', $review['preview']['Published WordPress page']);
        $this->assertArrayHasKey('Undo', $review['preview']);
        $payload = json_decode(json_encode($review['payload'], JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);
        $checkedAfterReads = [];
        $result = $this->wordpress->execute($this->business, self::BINDING, $payload, static function () use (&$checkedAfterReads) {
            $checkedAfterReads[] = Http::recorded()->count();
        });
        self::assertSame([2], $checkedAfterReads);
        $this->assertStringContainsString('#42', $result['reference']);
        $this->assertStringContainsString('12:36:00', $result['reference']);
        foreach (['limited-editor', 'fake-application-secret', 'do-not-store'] as $private) {
            $this->assertStringNotContainsString($private, json_encode([$review, $result], JSON_THROW_ON_ERROR));
        }
        $this->assertCount(4, $calls);
        foreach ($calls as $i => [$request, $options]) {
            $this->assertSame(self::ENDPOINT, explode('?', $request->url())[0]);
            $this->assertSame($i === 2 ? 'POST' : 'GET', $request->method());
            $this->assertTrue($request->hasHeader('Authorization', 'Basic '.base64_encode('limited-editor:fake-application-secret')));
            $this->assertFalse($options['allow_redirects']);
            $this->assertTrue($options['verify']);
            $this->assertSame('', $options['proxy']);
            $this->assertSame(['1.1.1.1:443:1.1.1.1'], $options['curl'][CURLOPT_RESOLVE]);
            $this->assertTrue($options['curl'][CURLOPT_FRESH_CONNECT]);
            $this->assertTrue($options['curl'][CURLOPT_FORBID_REUSE]);
            if ($request->method() === 'POST') {
                $this->assertTrue($request->hasHeader('If-Unmodified-Since', 'Fri, 23 Oct 2026 12:34:56 GMT'));
                $this->assertSame($changes, $request->data());
            } else {
                $this->assertStringContainsString('context=edit', $request->url());
            }
        }
    }

    public function test_title_only_updates_do_not_require_or_send_an_excerpt(): void
    {
        $page = self::PAGE;
        unset($page['excerpt']);
        Http::fake([self::ENDPOINT.'*' => Http::sequence()->push($page)->push($page)
            ->push(['id' => 42])->push(['title' => ['raw' => 'Bike repairs']] + $page)->push($page)]);
        $review = $this->prepare();
        $this->assertArrayNotHasKey('Current excerpt', $review['preview']);
        $this->wordpress->execute($this->business, self::BINDING, $review['payload'], static fn () => null);
        Http::assertSent(fn (Request $request) => $request->method() === 'POST' && $request->data() === ['title' => 'Bike repairs']);
        $this->assertThrows(fn () => $this->prepare(['excerpt' => 'Book now']), ExecutionBlocked::class);
    }

    public function test_excerpt_only_update_keeps_the_original_title_and_can_replace_an_empty_excerpt(): void
    {
        $before = ['excerpt' => ['raw' => '']] + self::PAGE;
        Http::fake([self::ENDPOINT.'*' => Http::sequence()->push($before)->push($before)
            ->push(['id' => 42])->push(self::PAGE)]);
        $review = $this->prepare(['excerpt' => 'Browse our services.']);
        $this->assertSame('(empty)', $review['preview']['Current excerpt']);
        $this->assertArrayNotHasKey('Current title', $review['preview']);
        $this->wordpress->execute($this->business, self::BINDING, $review['payload'], static fn () => null);
        Http::assertSent(fn (Request $request) => $request->method() === 'POST' && $request->data() === ['excerpt' => 'Browse our services.']);
        Http::assertSentCount(4);
    }

    public function test_only_the_bound_https_business_host_can_receive_authentication(): void
    {
        Http::fake();
        foreach ([
            ['1.1.1.1', 'https://8.8.8.8'], ['1.1.1.1', 'https://1.1.1.1:4443'],
            ['1.1.1.1', 'https://name:pass@1.1.1.1'], ['1.1.1.1', 'http://1.1.1.1'],
            ['127.0.0.1', 'https://127.0.0.1'], ['169.254.169.254', 'https://169.254.169.254'],
            ['1.1.1.1/path', 'https://1.1.1.1'], ['1.1.1.1@8.8.8.8', 'https://8.8.8.8'],
        ] as [$host, $website]) {
            $this->business->setRawAttributes(['website' => $website]);
            $this->assertThrows(fn () => $this->wordpress->prepare($this->business, ['host' => $host] + self::BINDING, ['title' => 'New']), ExecutionBlocked::class);
        }
        Http::assertNothingSent();
    }

    public function test_rejects_unapproved_fields_markup_empty_or_oversized_copy_before_any_requests(): void
    {
        Http::fake();
        foreach ([[], ['url' => 'https://8.8.8.8'], ['page_id' => 43], ['status' => 'draft'], ['content' => 'Text'],
            ['title' => ''], ['title' => null], ['title' => ['raw' => 'New']], ['title' => str_repeat('x', 161)],
            ['excerpt' => str_repeat('x', 501)], ['title' => '[shortcode]'], ['excerpt' => '<b>Test</b>'],
            ['title' => '&lt;script&gt;'], ['title' => "Test\r\nheader"], ['title' => 'New', 'slug' => 'no']] as $input) {
            $this->assertThrows(fn () => $this->prepare($input), ExecutionBlocked::class);
        }
        Http::assertNothingSent();
    }

    public function test_redirects_and_provider_errors_are_blocked_without_exposing_credentials(): void
    {
        Http::fake([self::ENDPOINT.'*' => Http::sequence()
            ->push('', 302, ['Location' => 'https://8.8.8.8/'])
            ->push(['message' => 'fake-application-secret'], 403)
            ->pushFailedConnection('fake-application-secret')]);
        for ($i = 0; $i < 3; $i++) {
            try {
                $this->prepare();
                $this->fail('Expected preflight to fail.');
            } catch (ExecutionBlocked $exception) {
                $this->assertNull($exception->getPrevious());
                $this->assertStringNotContainsString('fake-application-secret', $exception->getMessage());
            }
        }
        Http::assertNotSent(fn (Request $request) => ! str_starts_with($request->url(), self::ENDPOINT));
    }

    #[TestWith([['status' => 'draft']])]
    #[TestWith([['status' => 'private']])]
    #[TestWith([['password' => 'hidden-password']])]
    #[TestWith([['id' => 43]])]
    #[TestWith([['type' => 'post']])]
    #[TestWith([['link' => 'https://8.8.8.8/']])]
    #[TestWith([['link' => 'https://1.1.1.1/moved/']])]
    #[TestWith([['modified_gmt' => '2026-10-23T12:34:57']])]
    #[TestWith([['modified_gmt' => '2026-02-31T12:34:57']])]
    #[TestWith([['title' => ['raw' => 'Changed in the same second']]])]
    #[TestWith([['excerpt' => ['raw' => 'Edited separately']]])]
    public function test_changed_or_ineligible_page_is_blocked_without_a_write(array $changed): void
    {
        Http::fake([self::ENDPOINT.'*' => Http::sequence()->push(self::PAGE)->push($changed + self::PAGE)]);
        $review = $this->prepare();
        $this->assertThrows(fn () => $this->wordpress->execute($this->business, self::BINDING, $review['payload'], static fn () => null), ExecutionBlocked::class);
        Http::assertSentCount(2);
        Http::assertNotSent(fn (Request $request) => $request->method() === 'POST');
    }

    public function test_another_destination_or_edited_payload_cannot_reuse_a_preview(): void
    {
        Http::fake([self::ENDPOINT.'*' => Http::response(self::PAGE)]);
        $payload = $this->prepare()['payload'];
        $this->assertThrows(fn () => $this->wordpress->execute($this->business, ['page_id' => 43] + self::BINDING, $payload, static fn () => null), ExecutionBlocked::class);
        Http::assertSentCount(1);
        $payload['changes']['title'] = 'Another title';
        $this->assertThrows(fn () => $this->wordpress->execute($this->business, self::BINDING, $payload, static fn () => null), ExecutionBlocked::class);
        Http::assertNotSent(fn (Request $request) => $request->method() === 'POST');
    }

    #[TestWith(['timeout'])]
    #[TestWith(['mismatch'])]
    #[TestWith(['redirect'])]
    public function test_unverified_write_requires_inspection_and_is_never_retried(string $problem): void
    {
        $sequence = Http::sequence()->push(self::PAGE)->push(self::PAGE);
        match ($problem) {
            'timeout' => $sequence->pushFailedConnection('fake-application-secret'),
            'redirect' => $sequence->push('', 307, ['Location' => 'https://8.8.8.8/']),
            'mismatch' => $sequence->push(['id' => 42])->push(self::PAGE),
            default => throw new \LogicException('Unknown simulated failure.'),
        };
        Http::fake([self::ENDPOINT.'*' => $sequence]);
        $review = $this->prepare();
        try {
            $this->wordpress->execute($this->business, self::BINDING, $review['payload'], static fn () => null);
            $this->fail('Expected an ambiguous update.');
        } catch (RuntimeException $exception) {
            $this->assertNotInstanceOf(ExecutionBlocked::class, $exception);
            $this->assertNull($exception->getPrevious());
            $this->assertStringNotContainsString('fake-application-secret', $exception->getMessage());
        }
        $this->assertCount(1, Http::recorded(fn (Request $request) => $request->method() === 'POST'));
        Http::assertNotSent(fn (Request $request) => ! str_starts_with($request->url(), self::ENDPOINT));
    }
}
