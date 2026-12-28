<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Services\AgentWork\Execution\ExecutionBlocked;
use App\Services\AgentWork\Execution\MailchimpCampaign;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Tests\TestCase;

final class MailchimpExecutionTest extends TestCase
{
    use DatabaseTransactions;

    private const URL = 'https://us18.api.mailchimp.com/3.0/';

    private const INPUT = ['campaign_id' => 'c123'];

    private const BINDING = ['api_key' => 'privatekey-us18', 'list_id' => 'a123', 'max_recipients' => 3];

    private MailchimpCampaign $channel;

    private Customer $business;

    private array $draft = [
        'id' => 'c123', 'status' => 'save', 'type' => 'regular', 'emails_sent' => 0,
        'recipients' => ['list_id' => 'a123', 'list_name' => 'Monthly updates', 'recipient_count' => 2],
        'settings' => ['subject_line' => 'Our December news', 'reply_to' => 'news@example.org', 'from_name' => 'Local Store', 'preview_text' => 'What’s new?'],
    ];

    private array $content = ['html' => '<p>Come see us.</p>', 'plain_text' => 'Come see us.'];

    private array $subscribers = [
        'list_id' => 'a123', 'total_items' => 2,
        'members' => [
            ['list_id' => 'a123', 'id' => 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa', 'status' => 'subscribed', 'last_changed' => '2025-01-10T02:12:19Z'],
            ['list_id' => 'a123', 'id' => 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb', 'status' => 'subscribed', 'last_changed' => '2025-02-11T03:12:19Z'],
        ],
    ];

    private bool $ready = true;

    private bool $requested = false;

    private int $writeStatus = 204;

    private array $after = ['status' => 'sending'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->business = (new Customer)->forceFill(['id' => 5]);
        $this->channel = new MailchimpCampaign;
        Http::fake(function (Request $request) {
            if ($request->url() === self::URL.'campaigns/c123/actions/send' && $request->method() === 'POST') {
                $this->requested = true;

                return Http::response($this->writeStatus === 204 ? '' : 'private response', $this->writeStatus);
            }

            return Http::response(match ([$request->method(), explode('?', $request->url())[0]]) {
                ['GET', self::URL.'campaigns/c123'] => $this->requested ? array_replace_recursive($this->draft, $this->after) : $this->draft,
                ['GET', self::URL.'campaigns/c123/content'] => $this->content,
                ['GET', self::URL.'campaigns/c123/send-checklist'] => ['is_ready' => $this->ready],
                ['GET', self::URL.'lists/a123/members'] => $this->subscribers,
                default => throw new \LogicException('Unexpected provider request.'),
            });
        });
    }

    #[TestWith(['sending', 0])]
    #[TestWith(['sent', 2])]
    public function test_frozen_draft_and_approved_audience_are_sent_once_and_status_verified(string $status, int $sent): void
    {
        $plan = $this->plan();
        $this->assertSame('Our December news', $plan['preview']['Subject']);
        $this->assertSame($this->content['plain_text'], $plan['preview']['Plain text']);
        $this->assertSame($this->content['html'], $plan['preview']['HTML source']);
        $this->assertStringContainsString('Monthly updates (#a123)', $plan['preview']['Audience']);
        $this->assertStringContainsString('2 subscribed contacts', $plan['preview']['Recipients']);
        $this->assertStringNotContainsString('privatekey', json_encode($plan));
        $this->assertStringNotContainsString('aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa', json_encode($plan));
        $this->assertStringNotContainsString('news@example.org', json_encode($plan['payload']));
        Http::assertNotSent(fn (Request $request) => $request->method() === 'POST');

        $this->after = ['status' => $status, 'emails_sent' => $sent];
        $this->subscribers['members'] = array_reverse($this->subscribers['members']);
        $checkedAfterReads = [];
        $result = $this->channel->execute($this->business, self::BINDING, $plan['payload'], static function () use (&$checkedAfterReads) {
            $checkedAfterReads[] = Http::recorded()->count();
        });
        self::assertSame([8], $checkedAfterReads);
        $this->assertSame('c123', $result['reference']);
        $this->assertStringContainsString($status, $result['summary']);
        $this->assertStringNotContainsString('privatekey', json_encode($result));
        Http::assertSentCount(10);
        $this->assertCount(1, Http::recorded(fn (Request $request) => $request->method() === 'POST'));
        foreach (Http::recorded() as [$request]) {
            $this->assertStringNotContainsString('privatekey', $request->url());
            $this->assertTrue($request->hasHeader('Authorization', 'Bearer privatekey-us18'));
        }
        Http::assertSent(fn (Request $request) => $request->method() === 'POST'
            && $request->url() === self::URL.'campaigns/c123/actions/send' && $request->body() === '');
        Http::assertSent(fn (Request $request) => str_starts_with($request->url(), self::URL.'lists/a123/members?')
            && $request['status'] === 'subscribed' && (int) $request['count'] === 3 && ! str_contains($request['fields'], 'email_address'));
    }

    #[TestWith(['api_key', 'key-us18.example.com'])]
    #[TestWith(['max_recipients', 501])]
    #[TestWith(['max_recipients', 0])]
    #[TestWith(['list_id', '../other'])]
    #[TestWith(['campaign_id', '../other'])]
    #[TestWith(['extra_field', 'ignore'])]
    public function test_only_a_bounded_destination_and_single_draft_id_are_accepted(string $key, mixed $value): void
    {
        $this->expectException(ExecutionBlocked::class);
        $binding = self::BINDING;
        $input = self::INPUT;
        if (array_key_exists($key, $binding)) {
            $binding[$key] = $value;
        } else {
            $input[$key] = $value;
        }
        try {
            $this->channel->prepare($this->business, $binding, $input);
        } finally {
            Http::assertNothingSent();
        }
    }

    #[TestWith(['status', 'sent'])]
    #[TestWith(['status', 'schedule'])]
    #[TestWith(['type', 'variate'])]
    #[TestWith(['emails_sent', 1])]
    #[TestWith(['needs_block_refresh', true])]
    #[TestWith(['id', 'another'])]
    #[TestWith(['settings.auto_tweet', true])]
    #[TestWith(['settings.auto_fb_post', ['page']])]
    #[TestWith(['recipients.list_id', 'another'])]
    #[TestWith(['recipients.recipient_count', 0])]
    #[TestWith(['recipients.recipient_count', 4])]
    #[TestWith(['recipients.segment_opts', ['saved_segment_id' => 7]])]
    #[TestWith(['recipients.segment_opts', ['conditions' => [['condition_type' => 'Date']]]])]
    #[TestWith(['recipients.segment_text', 'Members'])]
    public function test_unsafe_drafts_cannot_be_previewed(string $path, mixed $value): void
    {
        data_set($this->draft, $path, $value);
        $this->expectException(ExecutionBlocked::class);
        try {
            $this->plan();
        } finally {
            Http::assertSentCount(1);
            $this->assertFalse($this->requested);
        }
    }

    #[TestWith(['business'])]
    #[TestWith(['tampered'])]
    #[TestWith(['cap'])]
    #[TestWith(['html'])]
    #[TestWith(['text'])]
    #[TestWith(['oversized'])]
    #[TestWith(['subject'])]
    #[TestWith(['sender'])]
    #[TestWith(['tracking'])]
    #[TestWith(['segment'])]
    #[TestWith(['unready'])]
    #[TestWith(['unsubscribed'])]
    #[TestWith(['other_list'])]
    #[TestWith(['substituted'])]
    #[TestWith(['duplicate'])]
    #[TestWith(['changed'])]
    #[TestWith(['extra'])]
    #[TestWith(['partial'])]
    public function test_any_material_change_or_incomplete_verification_blocks_sending(string $change): void
    {
        $payload = $this->plan()['payload'];
        $binding = self::BINDING;
        match ($change) {
            'business' => $this->business->id = 6,
            'tampered' => $payload['count'] = 3,
            'cap' => $binding['max_recipients'] = 2,
            'html' => $this->content['html'] = '<p>Changed</p>',
            'text' => $this->content['plain_text'] = 'Changed',
            'oversized' => $this->content['html'] = str_repeat('a', 120000),
            'subject' => $this->draft['settings']['subject_line'] = 'Changed',
            'sender' => $this->draft['settings']['reply_to'] = 'other@example.org',
            'tracking' => $this->draft['tracking']['opens'] = true,
            'segment' => $this->draft['recipients']['segment_opts'] = ['match' => 'all'],
            'unready' => $this->ready = false,
            'unsubscribed' => $this->subscribers['members'][0]['status'] = 'unsubscribed',
            'other_list' => $this->subscribers['members'][0]['list_id'] = 'another',
            'substituted' => $this->subscribers['members'][0]['id'] = str_repeat('c', 32),
            'duplicate' => $this->subscribers['members'][0]['id'] = str_repeat('b', 32),
            'changed' => $this->subscribers['members'][0]['last_changed'] = '2025-03-11T03:12:19Z',
            'extra' => $this->subscribers['total_items'] = 501,
            'partial' => array_pop($this->subscribers['members']),
            default => throw new \LogicException('Unknown test case.'),
        };
        $this->expectException(ExecutionBlocked::class);
        try {
            $this->channel->execute($this->business, $binding, $payload, static fn () => null);
        } finally {
            Http::assertNotSent(fn (Request $request) => $request->method() === 'POST');
        }
    }

    #[TestWith([503, []])]
    #[TestWith([302, []])]
    #[TestWith([204, ['status' => 'save']])]
    #[TestWith([204, ['status' => 'sent', 'emails_sent' => 1]])]
    #[TestWith([204, ['status' => 'sending', 'recipients' => ['recipient_count' => 3]]])]
    #[TestWith([204, ['status' => 'sending', 'settings' => ['subject_line' => 'Changed']]])]
    public function test_ambiguous_send_is_not_retried_and_requires_reconciliation(int $code, array $after): void
    {
        $this->writeStatus = $code;
        $this->after = $after;
        $payload = $this->plan()['payload'];
        try {
            $this->channel->execute($this->business, self::BINDING, $payload, static fn () => null);
            $this->fail('Expected an unconfirmed send.');
        } catch (RuntimeException $e) {
            $this->assertNotInstanceOf(ExecutionBlocked::class, $e);
            $this->assertStringNotContainsString('private', $e->getMessage());
            $this->assertNull($e->getPrevious());
        }
        $this->assertCount(1, Http::recorded(fn (Request $request) => $request->method() === 'POST'));
    }

    private function plan(): array
    {
        return $this->channel->prepare($this->business, self::BINDING, self::INPUT);
    }
}
