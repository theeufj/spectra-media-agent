<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Services\AgentWork\Execution\ExecutionBlocked;
use App\Services\AgentWork\Execution\FacebookPagePost;
use App\Services\AgentWork\Execution\PostImages;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Tests\TestCase;

final class FacebookPageExecutionTest extends TestCase
{
    use DatabaseTransactions;

    private const URL = 'https://graph.facebook.com/v27.0/';

    private const PAGE = ['page_id' => '12345'];

    private const INPUT = ['message' => "Now open!\nCome see us today."];

    private const IMAGE = ['uuid' => '01a2a03c-30b7-7350-a05b-fb8f4020e7ea', 'digest' => 'approved', 'width' => 1000, 'height' => 750];

    private const LINK = 'https://images.example.org/asset?signature=secret';

    private array $photo = ['id' => '8899', 'from' => ['id' => '12345'], 'name' => self::INPUT['message'], 'page_story_id' => '12345_998'];

    private Customer $business;

    private FacebookPagePost $channel;

    private array $page = ['id' => '12345', 'name' => 'Local Store', 'access_token' => 'page-secret', 'is_published' => true];

    private array $identity = ['id' => '12345'];

    private array $post = ['id' => '12345_998', 'from' => ['id' => '12345'], 'message' => self::INPUT['message'], 'is_published' => true];

    private bool $writeFails = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->business = (new Customer)->forceFill(['id' => 5]);
        $this->channel = new FacebookPagePost;
        config(['services.facebook.system_user_token' => 'system-secret', 'services.facebook.graph_version' => 'v27.0']);
        Http::fake(fn (Request $request) => match ([$request->method(), explode('?', $request->url())[0]]) {
            ['GET', self::URL.'12345'] => Http::response($this->page),
            ['GET', self::URL.'me'] => Http::response($this->identity),
            ['POST', self::URL.'12345/feed'] => $this->writeFails ? Http::response('secret from provider', 503) : Http::response(['id' => '12345_998']),
            ['POST', self::URL.'12345/photos'] => Http::response(['id' => '8899', 'post_id' => '12345_998']),
            ['GET', self::URL.'8899'] => Http::response($this->photo),
            ['GET', self::URL.'12345_998'] => Http::response($this->post),
            default => throw new \LogicException('Unexpected provider request.'),
        });
    }

    public function test_preview_has_exact_text_and_no_credentials_then_one_page_post_is_read_back(): void
    {
        $plan = $this->channel->prepare($this->business, self::PAGE, self::INPUT);
        $this->assertSame(self::INPUT['message'], $plan['preview']['Post text']);
        $this->assertStringContainsString('Local Store (#12345)', $plan['preview']['Facebook Page']);
        $this->assertStringNotContainsString('secret', json_encode($plan));
        Http::assertNotSent(fn (Request $request) => $request->method() === 'POST');

        $checkedAfterReads = [];
        $result = $this->channel->execute($this->business, self::PAGE, $plan['payload'], static function () use (&$checkedAfterReads) {
            $checkedAfterReads[] = Http::recorded()->count();
        });
        self::assertSame([4], $checkedAfterReads);
        $this->assertSame('12345_998', $result['reference']);
        Http::assertSentCount(6);
        foreach (Http::recorded() as [$request]) {
            $this->assertStringNotContainsString('secret', $request->url());
            $this->assertTrue($request->hasHeader('Authorization', 'Bearer '.(str_starts_with($request->url(), self::URL.'12345?') ? 'system-secret' : 'page-secret')));
        }
        Http::assertSent(fn (Request $request) => $request->method() === 'POST'
            && $request->url() === self::URL.'12345/feed' && $request->data() === self::INPUT + ['published' => 'true']);
        Http::assertSent(fn (Request $request) => str_starts_with($request->url(), self::URL.'12345_998?'));
    }

    public function test_photo_is_frozen_without_minting_a_link_then_published_once_with_the_caption(): void
    {
        $images = $this->createMock(PostImages::class);
        $this->instance(PostImages::class, $images);
        $images->expects($this->exactly(2))->method('snapshot')->with($this->business, self::IMAGE['uuid'])->willReturn(self::IMAGE);
        $plan = $this->channel->prepare($this->business, self::PAGE, self::INPUT + ['asset_uuid' => self::IMAGE['uuid']]);
        $this->assertSame(self::IMAGE, $plan['payload']['image']);
        $this->assertStringContainsString(self::IMAGE['uuid'], $plan['preview']['Creative Studio photo']);
        $this->assertStringNotContainsString('secret', json_encode($plan));
        Http::assertNotSent(fn (Request $request) => $request->method() === 'POST');

        $images->expects($this->once())->method('url')->with($this->business, self::IMAGE)->willReturn(self::LINK);
        $result = $this->channel->execute($this->business, self::PAGE, $plan['payload'], static fn () => null);
        $this->assertSame('12345_998', $result['reference']);
        $this->assertStringNotContainsString('secret', json_encode($result));
        $this->assertCount(1, Http::recorded(fn (Request $request) => $request->method() === 'POST'));
        Http::assertSent(fn (Request $request) => $request->url() === self::URL.'12345/photos'
            && $request->hasHeader('Authorization', 'Bearer page-secret')
            && $request->data() === ['url' => self::LINK, 'caption' => self::INPUT['message'], 'published' => 'true']);
        Http::assertSent(fn (Request $request) => str_starts_with($request->url(), self::URL.'8899?'));
        Http::assertSent(fn (Request $request) => str_starts_with($request->url(), self::URL.'12345_998?'));
    }

    #[TestWith(['changed'])]
    #[TestWith(['removed'])]
    #[TestWith(['added'])]
    public function test_changed_photo_approval_cannot_create_a_link_or_publish(string $change): void
    {
        $images = $this->createMock(PostImages::class);
        $this->instance(PostImages::class, $images);
        $images->method('snapshot')->willReturn(self::IMAGE, ['digest' => 'changed'] + self::IMAGE);
        $images->expects($this->never())->method('url');
        $input = self::INPUT + ($change === 'added' ? [] : ['asset_uuid' => self::IMAGE['uuid']]);
        $payload = $this->channel->prepare($this->business, self::PAGE, $input)['payload'];
        if ($change === 'removed') {
            unset($payload['image']);
        } elseif ($change === 'added') {
            $payload['image'] = self::IMAGE;
        }
        $this->expectException(ExecutionBlocked::class);
        try {
            $this->channel->execute($this->business, self::PAGE, $payload, static fn () => null);
        } finally {
            Http::assertNotSent(fn (Request $request) => $request->method() === 'POST');
        }
    }

    #[TestWith(['from', ['id' => '222']])]
    #[TestWith(['page_story_id', '12345_123'])]
    #[TestWith(['name', 'different'])]
    public function test_missing_photo_confirmation_is_an_uncertain_write(string $key, mixed $value): void
    {
        $images = $this->createMock(PostImages::class);
        $this->instance(PostImages::class, $images);
        $images->method('snapshot')->willReturn(self::IMAGE);
        $images->method('url')->willReturn(self::LINK);
        $this->photo[$key] = $value;
        $plan = $this->channel->prepare($this->business, self::PAGE, self::INPUT + ['asset_uuid' => self::IMAGE['uuid']]);
        try {
            $this->channel->execute($this->business, self::PAGE, $plan['payload'], static fn () => null);
            $this->fail('Expected an unconfirmed publication.');
        } catch (RuntimeException $e) {
            $this->assertNotInstanceOf(ExecutionBlocked::class, $e);
            $this->assertStringNotContainsString('secret', $e->getMessage());
        }
        $this->assertCount(1, Http::recorded(fn (Request $request) => $request->method() === 'POST'));
    }

    #[TestWith([['message' => 'Hello', 'asset_uuid' => 'https://example.com/a.jpg']])]
    #[TestWith([['message' => '']])]
    #[TestWith([['message' => 'See https://example.com']])]
    #[TestWith([['message' => 'Visit example.com']])]
    #[TestWith([['message' => '<img src="x">']])]
    #[TestWith([['message' => 'Hello', 'page_id' => '12345']])]
    #[TestWith([['message' => 'Hello', 'link' => 'https://example.com']])]
    public function test_only_plain_text_is_accepted(array $input): void
    {
        $this->expectException(ExecutionBlocked::class);
        try {
            $this->channel->prepare($this->business, self::PAGE, $input);
        } finally {
            Http::assertNothingSent();
        }
    }

    #[TestWith(['business'])]
    #[TestWith(['binding'])]
    #[TestWith(['identity'])]
    #[TestWith(['page'])]
    #[TestWith(['name'])]
    #[TestWith(['message'])]
    #[TestWith(['missing_token'])]
    #[TestWith(['unpublished'])]
    public function test_changed_or_unavailable_target_blocks_publication(string $change): void
    {
        $payload = $this->channel->prepare($this->business, self::PAGE, self::INPUT)['payload'];
        match ($change) {
            'business' => $this->business->id = 99,
            'binding' => $this->business->facebook_page_id = '12344',
            'identity' => $this->identity['id'] = '12344',
            'page' => $this->page['id'] = '12344',
            'name' => $this->page['name'] = 'New owner',
            'message' => $payload['message'] = 'Changed',
            'missing_token' => $this->page['access_token'] = '',
            'unpublished' => $this->page['is_published'] = false,
            default => throw new \LogicException('Unknown test case.'),
        };
        $this->expectException(ExecutionBlocked::class);
        try {
            $this->channel->execute($this->business, self::PAGE, $payload, static fn () => null);
        } finally {
            Http::assertNotSent(fn (Request $request) => $request->method() === 'POST');
        }
    }

    #[TestWith(['request'])]
    #[TestWith(['page'])]
    #[TestWith(['unpublished'])]
    #[TestWith(['text'])]
    public function test_uncertain_writes_are_not_retried_or_marked_safe(string $change): void
    {
        $payload = $this->channel->prepare($this->business, self::PAGE, self::INPUT)['payload'];
        match ($change) {
            'request' => $this->writeFails = true,
            'page' => $this->post['from']['id'] = '12344',
            'unpublished' => $this->post['is_published'] = false,
            'text' => $this->post['message'] = 'Changed',
            default => throw new \LogicException('Unknown test case.'),
        };
        try {
            $this->channel->execute($this->business, self::PAGE, $payload, static fn () => null);
            $this->fail('Expected unconfirmed publication.');
        } catch (RuntimeException $e) {
            $this->assertNotInstanceOf(ExecutionBlocked::class, $e);
            $this->assertStringNotContainsString('secret', $e->getMessage());
            $this->assertNull($e->getPrevious());
        }
        $this->assertCount(1, Http::recorded(fn (Request $request) => $request->method() === 'POST'));
    }
}
