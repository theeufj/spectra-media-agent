<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Services\AgentWork\Execution\BusinessProfilePost;
use App\Services\AgentWork\Execution\ExecutionBlocked;
use App\Services\AgentWork\Execution\PostImages;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Tests\TestCase;

final class BusinessProfilePostTest extends TestCase
{
    use DatabaseTransactions;

    private const TOKEN = 'https://oauth2.googleapis.com/token';

    private const ACCOUNT = 'https://mybusinessaccountmanagement.googleapis.com/v1/accounts/111';

    private const LOCATION = 'https://mybusinessbusinessinformation.googleapis.com/v1/locations/222';

    private const PARENT = 'accounts/111/locations/222/localPosts';

    private const POSTS = 'https://mybusiness.googleapis.com/v4/'.self::PARENT;

    private const BINDING = ['account_id' => '111', 'location_id' => '222', 'refresh_token' => 'private-refresh'];

    private const MESSAGE = 'Meet our team this Saturday.';

    private const TEXT = ['message' => self::MESSAGE];

    private const IMAGE = ['uuid' => '019b9ef8-3a01-7256-9189-aba421fc420b', 'digest' => 'v1', 'width' => 1200, 'height' => 900];

    private const CTA = 'https://store.example/book';

    private const TEMP = 'https://sitetospend.com/photo?claim=private-photo';

    private Customer $business;

    private BusinessProfilePost $channel;

    private array $token = ['access_token' => 'private-google', 'token_type' => 'Bearer', 'scope' => 'https://www.googleapis.com/auth/business.manage'];

    private array $account = ['name' => 'accounts/111', 'role' => 'MANAGER'];

    private array $profile = [
        'name' => 'locations/222', 'title' => 'private-profile-title', 'websiteUri' => 'https://store.example/',
        'metadata' => ['hasVoiceOfMerchant' => true, 'placeId' => 'private-place'], 'openInfo' => ['status' => 'OPEN'],
    ];

    private array $created = ['name' => self::PARENT.'/333'];

    private array $saved = ['name' => self::PARENT.'/333', 'summary' => self::MESSAGE, 'topicType' => 'STANDARD', 'state' => 'LIVE'];

    private int $postsAccess = 200;

    private int $postStatus = 200;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.agent_google_business.client_id' => 'publishing-client',
            'services.agent_google_business.client_secret' => 'private-publishing',
            'services.agent_google.client_id' => 'reporting-client',
            'services.agent_google.client_secret' => 'private-reporting',
        ]);
        $this->business = Customer::factory()->make(['website' => 'https://store.example/']);
        $this->business->id = 5;
        $this->channel = new BusinessProfilePost;
        Http::fake(fn (Request $request) => match ([$request->method(), explode('?', $request->url())[0]]) {
            ['POST', self::TOKEN] => Http::response($this->token),
            ['GET', self::ACCOUNT] => Http::response($this->account),
            ['GET', self::LOCATION] => Http::response($this->profile),
            ['GET', self::POSTS] => Http::response(['localPosts' => [['name' => self::PARENT.'/000']]], $this->postsAccess),
            ['POST', self::POSTS] => Http::response($this->created, $this->postStatus),
            ['GET', self::POSTS.'/333'] => Http::response($this->saved),
            default => throw new RuntimeException('Unexpected provider request.'),
        });
    }

    private function publications(): array
    {
        return Http::recorded(fn (Request $request) => $request->method() === 'POST' && $request->url() === self::POSTS)
            ->map(fn ($exchange) => $exchange[0]->data())->values()->all();
    }

    private function blocked(callable $operation): void
    {
        try {
            $operation();
            self::fail('This must be blocked before publication.');
        } catch (ExecutionBlocked $e) {
            self::assertStringNotContainsString('private-', $e->getMessage());
        }
        self::assertSame([], $this->publications());
    }

    public function test_text_update_rechecks_access_using_only_the_dedicated_client_and_confirms_live_state(): void
    {
        $plan = $this->channel->prepare($this->business, self::BINDING, self::TEXT);
        self::assertSame(self::MESSAGE, $plan['preview']['Update']);
        self::assertStringContainsString('Location #222', $plan['preview']['Google Business Profile']);
        self::assertStringNotContainsString('private-', json_encode($plan));
        self::assertSame([], $this->publications());
        $checkedAfterReads = [];
        $result = $this->channel->execute($this->business, self::BINDING, $plan['payload'], static function () use (&$checkedAfterReads) {
            $checkedAfterReads[] = Http::recorded()->count();
        });
        self::assertSame([8], $checkedAfterReads);
        self::assertStringContainsString('is live', $result['summary']);
        self::assertStringNotContainsString('private-', json_encode($result));
        self::assertSame([['languageCode' => 'en', 'summary' => self::MESSAGE, 'topicType' => 'STANDARD']], $this->publications());
        Http::assertSentCount(10);
        foreach (Http::recorded() as [$request]) {
            self::assertStringNotContainsString('private-', $request->url());
            if ($request->url() === self::TOKEN) {
                self::assertSame([
                    'client_id' => 'publishing-client', 'client_secret' => 'private-publishing',
                    'refresh_token' => 'private-refresh', 'grant_type' => 'refresh_token',
                ], $request->data());
            } else {
                self::assertTrue($request->hasHeader('Authorization', 'Bearer private-google'));
            }
        }
    }

    public function test_one_photo_and_verified_button_preserve_the_exact_update_and_report_processing(): void
    {
        $images = $this->createMock(PostImages::class);
        $images->expects(self::exactly(2))->method('snapshot')->with($this->business, self::IMAGE['uuid'])->willReturn(self::IMAGE);
        $images->expects(self::once())->method('url')->with($this->business, self::IMAGE)->willReturn(self::TEMP);
        $this->app->instance(PostImages::class, $images);
        $plan = $this->channel->prepare($this->business, self::BINDING, self::TEXT + ['asset_uuid' => self::IMAGE['uuid'], 'cta_url' => self::CTA]);
        self::assertSame(self::IMAGE, $plan['payload']['image']);
        self::assertStringNotContainsString('private-', json_encode($plan));
        $this->saved['state'] = 'PROCESSING';
        $this->saved['media'] = $this->created['media'] = [['mediaFormat' => 'PHOTO', 'name' => 'private-media']];
        $this->saved['callToAction'] = ['actionType' => 'LEARN_MORE', 'url' => self::CTA];
        $result = $this->channel->execute($this->business, self::BINDING, $plan['payload'], static fn () => null);
        self::assertStringContainsString('not live', $result['summary']);
        self::assertStringNotContainsString('private-', json_encode($result));
        self::assertSame([[
            'languageCode' => 'en', 'summary' => self::MESSAGE, 'topicType' => 'STANDARD',
            'callToAction' => ['actionType' => 'LEARN_MORE', 'url' => self::CTA],
            'media' => [['mediaFormat' => 'PHOTO', 'sourceUrl' => self::TEMP]],
        ]], $this->publications());
    }

    public function test_photo_replacement_never_generates_a_public_link(): void
    {
        $images = $this->createMock(PostImages::class);
        $images->method('snapshot')->willReturn(self::IMAGE, ['digest' => 'changed'] + self::IMAGE);
        $images->expects(self::never())->method('url');
        $this->app->instance(PostImages::class, $images);
        $plan = $this->channel->prepare($this->business, self::BINDING, self::TEXT + ['asset_uuid' => self::IMAGE['uuid']]);
        $this->blocked(fn () => $this->channel->execute($this->business, self::BINDING, $plan['payload'], static fn () => null));
    }

    public function test_direct_links_cross_site_buttons_and_owner_supplied_routing_are_blocked_locally(): void
    {
        foreach ([
            ['message' => 'Visit www.other.example'], ['message' => 'Call 0400 000 000'], ['message' => '<b>Update</b>'],
            ['message' => str_repeat('x', 1501)], ['location_id' => '999'], ['scheduledTime' => 'tomorrow'],
            ['cta_url' => 'http://store.example/'], ['cta_url' => 'https://store.example.other.test/book'],
            ['cta_url' => 'https://store.example@other.example/'], ['cta_url' => 'https://store.example/path?secret=value'],
            ['cta_url' => 'https://store.example//another.example'], ['cta_url' => 'https://store.example:8443/'],
        ] as $input) {
            $this->blocked(fn () => $this->channel->prepare($this->business, self::BINDING, $input + self::TEXT));
        }
        Http::assertNothingSent();
    }

    public function test_publishing_cannot_fall_back_to_reporting_or_use_a_mixed_grant(): void
    {
        foreach (['reporting-client', null] as $id) {
            config(['services.agent_google_business.client_id' => $id]);
            $this->blocked(fn () => $this->channel->prepare($this->business, self::BINDING, self::TEXT));
        }
        Http::assertNothingSent();
        config(['services.agent_google_business.client_id' => 'publishing-client']);
        $this->token['scope'] .= ' https://www.googleapis.com/auth/adwords';
        $this->blocked(fn () => $this->channel->prepare($this->business, self::BINDING, self::TEXT));
        Http::assertSentCount(1);
    }

    #[TestWith(['role'])]
    #[TestWith(['account'])]
    #[TestWith(['location'])]
    #[TestWith(['verified'])]
    #[TestWith(['website'])]
    #[TestWith(['renamed'])]
    #[TestWith(['permission'])]
    #[TestWith(['content'])]
    public function test_post_is_blocked_before_a_write_when_approval_conditions_change(string $change): void
    {
        $plan = $this->channel->prepare($this->business, self::BINDING, self::TEXT + ['cta_url' => self::CTA]);
        match ($change) {
            'role' => $this->account['role'] = 'SITE_MANAGER',
            'account' => $this->account['name'] = 'accounts/998',
            'location' => $this->profile['name'] = 'locations/998',
            'verified' => $this->profile['metadata']['hasVoiceOfMerchant'] = false,
            'website' => $this->profile['websiteUri'] = 'https://other.example/',
            'renamed' => $this->profile['title'] = 'Different store',
            'permission' => $this->postsAccess = 403,
            'content' => $plan['payload']['message'] = 'Another update',
            default => throw new \LogicException('Unknown preflight test.'),
        };
        $this->blocked(fn () => $this->channel->execute($this->business, self::BINDING, $plan['payload'], static fn () => null));
    }

    #[TestWith(['server'])]
    #[TestWith(['wrong-location'])]
    #[TestWith(['mismatch'])]
    #[TestWith(['rejected'])]
    #[TestWith(['cta'])]
    #[TestWith(['photo'])]
    public function test_an_unverified_publication_never_triggers_a_second_write(string $change): void
    {
        $plan = $this->channel->prepare($this->business, self::BINDING, self::TEXT);
        match ($change) {
            'server' => $this->postStatus = 503,
            'wrong-location' => $this->created['name'] = 'accounts/111/locations/999/localPosts/333',
            'mismatch' => $this->saved['summary'] = 'private-mismatch',
            'rejected' => $this->saved['state'] = 'REJECTED',
            'cta' => $this->saved['callToAction'] = ['actionType' => 'CALL'],
            'photo' => $this->saved['media'] = [['mediaFormat' => 'PHOTO']],
            default => throw new \LogicException('Unknown readback test.'),
        };
        try {
            $this->channel->execute($this->business, self::BINDING, $plan['payload'], static fn () => null);
            self::fail('Expected the operator to check the remote outcome.');
        } catch (RuntimeException $e) {
            self::assertNotInstanceOf(ExecutionBlocked::class, $e);
            self::assertStringNotContainsString('private-', $e->getMessage());
        }
        self::assertCount(1, $this->publications());
    }
}
