<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Services\AgentWork\Execution\ExecutionBlocked;
use App\Services\AgentWork\Execution\InstagramPost;
use App\Services\AgentWork\Execution\PostImages;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\MockObject\MockObject;
use RuntimeException;
use Tests\TestCase;

final class InstagramPostTest extends TestCase
{
    use DatabaseTransactions;

    private const URL = 'https://graph.facebook.com/v27.0/';

    private const BINDING = ['page_id' => '12345', 'instagram_id' => '78901'];

    private const INPUT = ['message' => "Come by @local.shop today! ☕\n#coffee", 'asset_uuid' => '01a2a03c-30b7-7350-a05b-fb8f4020e7ea'];

    private const IMAGE = ['uuid' => self::INPUT['asset_uuid'], 'digest' => 'approved', 'width' => 800, 'height' => 1000];

    private const LINK = 'https://images.example.org/asset?signature=secret';

    private Customer $business;

    private InstagramPost $channel;

    private PostImages&MockObject $images;

    private array $page = [
        'id' => '12345', 'name' => 'Local Store', 'access_token' => 'page-secret', 'is_published' => true,
        'instagram_business_account' => ['id' => '78901', 'username' => 'local.shop'],
    ];

    private string $identity = '12345';

    private array $status = ['id' => '234', 'status_code' => 'FINISHED'];

    private array $published = ['id' => '345'];

    private array $media = [
        'id' => '345', 'owner' => ['id' => '78901'], 'caption' => self::INPUT['message'],
        'media_type' => 'IMAGE', 'media_product_type' => 'FEED',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        Sleep::fake();
        $this->business = (new Customer)->forceFill(['id' => 5]);
        $this->channel = new InstagramPost;
        $this->images = $this->createMock(PostImages::class);
        $this->instance(PostImages::class, $this->images);
        config(['services.facebook.system_user_token' => 'system-secret', 'services.facebook.graph_version' => 'v27.0']);
        Http::fake(fn (Request $request) => match ([$request->method(), explode('?', $request->url())[0]]) {
            ['GET', self::URL.'12345'] => Http::response($this->page),
            ['GET', self::URL.'me'] => Http::response(['id' => $this->identity]),
            ['POST', self::URL.'78901/media'] => Http::response(['id' => '234']),
            ['GET', self::URL.'234'] => Http::response($this->status),
            ['POST', self::URL.'78901/media_publish'] => $this->published
                ? Http::response($this->published) : Http::response('provider secret', 503),
            ['GET', self::URL.'345'] => Http::response($this->media),
            default => throw new \LogicException('Unexpected provider request.'),
        });
    }

    protected function tearDown(): void
    {
        Sleep::fake(false);
        parent::tearDown();
    }

    public function test_review_only_reads_the_linked_account_then_one_photo_is_published_and_verified(): void
    {
        $this->images->expects($this->exactly(2))->method('snapshot')->with($this->business, self::INPUT['asset_uuid'])->willReturn(self::IMAGE);
        $plan = $this->channel->prepare($this->business, self::BINDING, self::INPUT);
        $this->assertSame('@local.shop (#78901)', $plan['preview']['Instagram account']);
        $this->assertSame(self::INPUT['message'], $plan['preview']['Caption']);
        $this->assertSame(self::IMAGE, $plan['payload']['image']);
        $this->assertStringNotContainsString('secret', json_encode($plan));
        Http::assertNotSent(fn (Request $request) => $request->method() === 'POST');

        $this->images->expects($this->once())->method('url')->with($this->business, self::IMAGE)->willReturn(self::LINK);
        $checkedAfterReads = [];
        $receipt = $this->channel->execute($this->business, self::BINDING, $plan['payload'], static function () use (&$checkedAfterReads) {
            $checkedAfterReads[] = Http::recorded()->count();
        });
        self::assertSame([4, 6], $checkedAfterReads);
        $this->assertSame('345', $receipt['reference']);
        $this->assertStringNotContainsString('secret', json_encode($receipt));
        $requests = Http::recorded()->pluck(0);
        $this->assertSame([
            '12345', 'me', '12345', 'me', '78901/media', '234', '78901/media_publish', '345',
        ], $requests->map(fn (Request $request) => explode('?', substr($request->url(), strlen(self::URL)))[0])->all());
        $this->assertSame(['image_url' => self::LINK, 'caption' => self::INPUT['message']], $requests[4]->data());
        $this->assertSame(['creation_id' => '234'], $requests[6]->data());
        foreach ($requests as $request) {
            $this->assertStringNotContainsString('secret', $request->url());
            $source = str_starts_with($request->url(), self::URL.'12345?');
            $this->assertTrue($request->hasHeader('Authorization', 'Bearer '.($source ? 'system-secret' : 'page-secret')));
            if ($source) {
                $this->assertStringContainsString('instagram_business_account', $request['fields']);
            }
        }
    }

    public function test_caption_accepts_at_most_2200_characters(): void
    {
        $this->images->method('snapshot')->willReturn(self::IMAGE);
        $this->images->expects($this->never())->method('url');
        $input = ['message' => str_repeat('a', 2200)] + self::INPUT;
        $plan = $this->channel->prepare($this->business, self::BINDING, $input);
        $this->assertSame($input['message'], $plan['preview']['Caption']);
        $this->expectException(ExecutionBlocked::class);
        $input['message'] .= 'b';
        $this->channel->prepare($this->business, self::BINDING, $input);
    }

    #[TestWith([['message' => 'Missing image']])]
    #[TestWith([['message' => 'Hello', 'asset_uuid' => 'https://example.org/file.jpg']])]
    #[TestWith([['instagram_id' => '77'] + self::INPUT])]
    #[TestWith([['publish_at' => 'later'] + self::INPUT])]
    #[TestWith([['message' => '###############################'] + self::INPUT])]
    #[TestWith([['message' => '@@@@@@@@@@@@@@@@@@@@@'] + self::INPUT])]
    public function test_only_one_studio_image_and_a_valid_caption_are_accepted(array $input): void
    {
        $this->images->expects($this->never())->method('snapshot');
        $this->images->expects($this->never())->method('url');
        $this->expectException(ExecutionBlocked::class);
        try {
            $this->channel->prepare($this->business, self::BINDING, $input);
        } finally {
            Http::assertNothingSent();
        }
    }

    #[TestWith([799])]
    #[TestWith([1911])]
    public function test_unsupported_aspect_ratio_fails_before_provider_access(int $width): void
    {
        $this->images->method('snapshot')->willReturn(['width' => $width] + self::IMAGE);
        $this->images->expects($this->never())->method('url');
        $this->expectException(ExecutionBlocked::class);
        try {
            $this->channel->prepare($this->business, self::BINDING, self::INPUT);
        } finally {
            Http::assertNothingSent();
        }
    }

    #[TestWith(['owner'])]
    #[TestWith(['identity'])]
    #[TestWith(['unlinked'])]
    #[TestWith(['other_account'])]
    #[TestWith(['renamed'])]
    #[TestWith(['caption'])]
    #[TestWith(['photo'])]
    #[TestWith(['tampered'])]
    public function test_stale_or_tampered_approval_blocks_link_and_container_creation(string $change): void
    {
        $next = $change === 'photo' ? ['digest' => 'updated'] + self::IMAGE : self::IMAGE;
        $this->images->method('snapshot')->willReturn(self::IMAGE, $next);
        $this->images->expects($this->never())->method('url');
        $payload = $this->channel->prepare($this->business, self::BINDING, self::INPUT)['payload'];
        match ($change) {
            'owner' => $this->business->id = 3,
            'identity' => $this->identity = '999',
            'unlinked' => $this->page['instagram_business_account'] = null,
            'other_account' => $this->page['instagram_business_account']['id'] = '999',
            'renamed' => $this->page['instagram_business_account']['username'] = 'other',
            'caption' => $payload['message'] = 'Changed',
            'tampered' => $payload['image']['digest'] = 'tampered',
            'photo' => null,
            default => throw new \LogicException('Unknown test case.'),
        };
        $this->expectException(ExecutionBlocked::class);
        try {
            $this->channel->execute($this->business, self::BINDING, $payload, static fn () => null);
        } finally {
            Http::assertNotSent(fn (Request $request) => $request->method() === 'POST');
        }
    }

    #[TestWith(['IN_PROGRESS'])]
    #[TestWith(['ERROR'])]
    #[TestWith(['EXPIRED'])]
    #[TestWith(['FINISHED', '999'])]
    public function test_only_the_finished_container_can_be_published(string $status, string $id = '234'): void
    {
        $this->status = ['id' => $id, 'status_code' => $status];
        $this->expectException(ExecutionBlocked::class);
        try {
            $this->publish();
        } finally {
            Http::assertSent(fn (Request $request) => $request->url() === self::URL.'78901/media');
            Http::assertNotSent(fn (Request $request) => $request->url() === self::URL.'78901/media_publish');
        }
    }

    #[TestWith(['timeout'])]
    #[TestWith(['caption'])]
    #[TestWith(['owner'])]
    #[TestWith(['id'])]
    #[TestWith(['surface'])]
    #[TestWith(['type'])]
    #[TestWith(['issue'])]
    public function test_unverified_result_is_never_retried_or_marked_as_unpublished(string $change): void
    {
        match ($change) {
            'timeout' => $this->published = [],
            'caption' => $this->media['caption'] = 'Changed',
            'owner' => $this->media['owner']['id'] = '999',
            'id' => $this->media['id'] = '999',
            'surface' => $this->media['media_product_type'] = 'STORY',
            'type' => $this->media['media_type'] = 'VIDEO',
            'issue' => $this->published['config_issue'] = 'CAPTION_NOT_ATTACHED',
            default => throw new \LogicException('Unknown test case.'),
        };
        try {
            $this->publish();
            $this->fail('Expected an unconfirmed publication.');
        } catch (RuntimeException $e) {
            $this->assertNotInstanceOf(ExecutionBlocked::class, $e);
            $this->assertStringNotContainsString('secret', $e->getMessage());
            $this->assertNull($e->getPrevious());
        }
        $this->assertCount(1, Http::recorded(fn (Request $request) => $request->url() === self::URL.'78901/media_publish'));
    }

    private function publish(): void
    {
        $this->images->method('snapshot')->willReturn(self::IMAGE);
        $this->images->method('url')->willReturn(self::LINK);
        $plan = $this->channel->prepare($this->business, self::BINDING, self::INPUT);
        $this->channel->execute($this->business, self::BINDING, $plan['payload'], static fn () => null);
    }
}
