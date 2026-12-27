<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Services\AgentWork\Execution\ExecutionBlocked;
use App\Services\AgentWork\Execution\FacebookPagePost;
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

        $result = $this->channel->execute($this->business, self::PAGE, $plan['payload']);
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
            $this->channel->execute($this->business, self::PAGE, $payload);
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
            $this->channel->execute($this->business, self::PAGE, $payload);
            $this->fail('Expected unconfirmed publication.');
        } catch (RuntimeException $e) {
            $this->assertNotInstanceOf(ExecutionBlocked::class, $e);
            $this->assertStringNotContainsString('secret', $e->getMessage());
            $this->assertNull($e->getPrevious());
        }
        $this->assertCount(1, Http::recorded(fn (Request $request) => $request->method() === 'POST'));
    }
}
