<?php

namespace Tests\Feature;

use App\Jobs\RunAgentWork;
use App\Models\AgentHire;
use App\Models\AgentWorkItem;
use App\Models\Customer;
use App\Models\Role;
use App\Models\User;
use App\Services\AgentWork\AgentCatalogue;
use App\Services\AgentWork\AgentHires;
use App\Services\AgentWork\AgentWork;
use App\Services\AgentWork\Pages\PublicPage;
use App\Services\AgentWork\WorkUnavailable;
use App\Services\Crawling\PublicWebsiteFetcher;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class AgentPageReportsTest extends TestCase
{
    use DatabaseTransactions;

    private const PAGE = 'https://1.1.1.1/repairs';

    private const RIVAL = 'https://8.8.8.8/bikes';

    private Customer $business;

    private User $operator;

    protected function setUp(): void
    {
        parent::setUp();
        config(['agent_work.enabled' => true]);
        $this->operator = User::factory()->create();
        $this->operator->roles()->attach(Role::unguarded(fn () => Role::firstOrCreate(['name' => 'admin'])));
        $this->business = Customer::factory()->create(['advertising_enabled' => false, 'website' => 'https://1.1.1.1']);
        Queue::fake();
    }

    public function test_a_fresh_seo_recheck_compares_the_last_success_and_preserves_it_if_a_fetch_fails(): void
    {
        Http::fake([self::PAGE => Http::sequence()
            ->push('<html><head></head><body><p>Local repairs</p><img src="/bike.png"></body></html>', 200, ['X-Robots-Tag' => 'noindex'])
            ->push('', 503)
            ->push('<html><head><title>Mobile bicycle repairs in Melbourne</title></head><body><h1>Local repairs</h1><img alt="Bicycle" src="/bike.png"></body></html>')]);
        $hire = $this->assign('seo_auditor');
        $first = $this->execute($hire, 'audit');
        $report = $this->report($first);
        $titles = array_column($report['findings'], 'title');
        $this->assertContains('Indexing restriction found', $titles);
        $this->assertContains('Main heading', $titles);
        $this->assertContains('Image descriptions', $titles);
        $failed = $this->execute($hire, 'recheck');
        $this->assertSame('failed', $failed->status);
        $this->assertSame('page_unavailable', $failed->failure['code']);
        $this->assertFalse($failed->events()->where('event', 'completed')->exists());
        $this->assertSame($report, $this->report($first));
        $fresh = $this->report($this->execute($hire, 'recheck'));
        $this->assertStringContainsString('previous check', $fresh['summary']);
        $this->assertStringContainsString('indexing remains unverified', $fresh['summary']);
        $this->assertNotContains('Main heading', array_column($fresh['findings'], 'title'));
        $this->assertNotContains('Image descriptions', array_column($fresh['findings'], 'title'));
        $this->assertSame('2', collect($fresh['metrics'])->firstWhere('label', 'Critical findings')['value']);
        $this->assertDatabaseMissing('seo_audits', ['customer_id' => $this->business->id]);
        Http::assertSentCount(3);
        Queue::assertNothingPushed();
    }

    public function test_tag_inspection_recognises_standard_loader_duplicate_and_fallback_without_changing_installation_flags(): void
    {
        $initial = $this->business->fresh()->getAttributes();
        Http::fake([self::PAGE => Http::response(<<<'HTML'
            <html><head>
            <script>(function(w,d,s,l,i){j.src='https://www.googletagmanager.com/gtm.js?id='+i+dl;})(window,document,'script','dataLayer','GTM-BIKES');</script>
            <script src="https://www.googletagmanager.com/gtm.js?id=GTM-BIKES"></script>
            <script src="https://www.googletagmanager.com/gtag/js?id=G-123456"></script>
            <script type="application/ld+json">{"example":"https://www.googletagmanager.com/gtm.js?id=GTM-FAKE"}</script>
            </head><body>Store hours
            <noscript><iframe src="https://www.googletagmanager.com/ns.html?id=GTM-OTHER"></iframe></noscript>
            <p>https://www.googletagmanager.com/gtm.js?id=GTM-FAKE</p></body></html>
        HTML)]);
        $hire = $this->assign('tag_manager', ['container_id' => 'gtm-bikes']);
        $report = $this->report($this->execute($hire, 'inspect'));
        $titles = array_column($report['findings'], 'title');
        $this->assertContains('Tag script found', $titles);
        $this->assertContains('Repeated tag scripts', $titles);
        $this->assertContains('Fallback without a matching script', $titles);
        $this->assertStringContainsString('G-123456', json_encode($report));
        $this->assertStringNotContainsString('GTM-FAKE', json_encode($report));
        $this->assertSame($initial, $this->business->fresh()->getAttributes());
        Http::assertSentCount(1);
        Queue::assertNothingPushed();
    }

    public function test_a_noscript_fallback_is_not_proof_that_a_script_runs(): void
    {
        Http::fake([self::PAGE => Http::response('<body>Repairs<noscript><iframe src="https://www.googletagmanager.com/ns.html?id=GTM-BIKES"></iframe></noscript></body>')]);
        $hire = $this->assign('tag_manager', ['container_id' => 'GTM-BIKES']);
        $report = $this->report($this->execute($hire, 'inspect'));
        $this->assertSame('Tag script not found', $report['findings'][0]['title']);
    }

    public function test_a_page_without_tag_scripts_and_an_empty_script_shell_have_different_outcomes(): void
    {
        Http::fake([self::PAGE => Http::sequence()
            ->push('<body>Shop for cycling gear</body>')
            ->push('<body><script>launch()</script><div id="app"></div></body>')]);
        $hire = $this->assign('tag_manager');
        $report = $this->report($this->execute($hire, 'inspect'));
        $this->assertSame('Tag script not found', $report['findings'][0]['title']);
        $this->assertSame('page_unreadable', $this->execute($hire, 'inspect')->failure['code']);
    }

    public function test_competitor_brief_distinguishes_page_evidence_and_changes_from_previous_checks(): void
    {
        Http::fake([
            self::PAGE => Http::response('<body><h1>City Cycles</h1><a href="/visit">Enquire</a></body>'),
            self::RIVAL => Http::sequence()
                ->push('<body><h1>Road Bikes</h1><p>Free servicing</p><button>Book today</button><script>secret</script></body>')
                ->push('<body><h1>Road Bikes</h1><p>20% off servicing</p><button>Book today</button></body>')
                ->push('<body><script>launch()</script><div id="app"></div></body>'),
        ]);
        $hire = $this->assign('competitor_analyst', ['competitor_url' => self::RIVAL]);
        $first = $this->report($this->execute($hire, 'compare'));
        $this->assertStringContainsString('City Cycles', json_encode($first));
        $this->assertStringContainsString('Book today', json_encode($first));
        $this->assertStringNotContainsString('secret', json_encode($first));
        $offer = collect($first['findings'])->firstWhere('title', 'Offer wording');
        $this->assertSame('warning', $offer['severity']);
        $second = $this->report($this->execute($hire, 'compare'));
        $this->assertStringContainsString('changed its offer wording', $second['summary']);
        $this->assertStringContainsString('Free servicing', json_encode($second));
        $this->assertStringContainsString('20% off servicing', json_encode($second));
        $this->assertSame('page_unreadable', $this->execute($hire, 'compare')->failure['code']);
        Http::assertSentCount(6);
        Queue::assertNothingPushed();
    }

    #[TestWith(['https://127.0.0.1/repairs'])]
    #[TestWith(['https://8.8.8.8/repairs'])]
    #[TestWith(['http://1.1.1.1/repairs'])]
    #[TestWith(['/other'])]
    #[TestWith(['?discount=yes'])]
    public function test_redirects_cannot_expand_the_approved_page(string $location): void
    {
        Http::fake([self::PAGE => Http::response('', 302, ['Location' => $location])]);
        $item = $this->execute($this->assign('seo_auditor'), 'audit');
        $this->assertSame('page_scope', $item->failure['code']);
        Http::assertSentCount(1);
    }

    public function test_the_page_can_upgrade_to_https_with_a_canonical_trailing_slash(): void
    {
        Http::fake([
            'http://1.1.1.1/repairs' => Http::response('', 301, ['Location' => self::PAGE.'/']),
            self::PAGE.'/' => Http::response('<h1>Repairs</h1>'),
        ]);
        $page = PublicPage::fetch('http://1.1.1.1/repairs');
        $this->assertSame('<h1>Repairs</h1>', $page->html);
        Http::assertSentCount(2);
    }

    public function test_stale_private_addresses_are_refused_at_execution_even_if_settings_are_already_saved(): void
    {
        Http::fake();
        try {
            PublicPage::fetch('https://127.0.0.1/admin');
            $this->fail('Private URL accepted');
        } catch (WorkUnavailable $e) {
            $this->assertSame('page_scope', $e->issueCode);
        }
        Http::assertNothingSent();
    }

    public function test_blocked_oversized_and_non_html_pages_do_not_produce_scores(): void
    {
        Http::fake([self::PAGE => Http::sequence()
            ->push('<body>Checking your browser before accessing</body>')
            ->push('<body>'.str_repeat('x', PublicWebsiteFetcher::AGENT_PAGE_LIMIT).'</body>')
            ->push('<body>Document</body>', 200, ['Content-Type' => 'application/pdf'])]);
        $hire = $this->assign('seo_auditor');
        foreach (range(1, 3) as $_) {
            $item = $this->execute($hire, 'audit');
            $this->assertSame('page_unreadable', $item->failure['code']);
            $this->assertFalse($item->events()->where('event', 'completed')->exists());
        }
    }

    public function test_connection_details_are_not_disclosed_when_the_fetch_fails(): void
    {
        Http::fake(fn () => throw new ConnectionException('Internal connection details'));
        $item = $this->execute($this->assign('seo_auditor'), 'audit');
        $this->assertSame('page_unavailable', $item->failure['code']);
        $this->assertStringNotContainsString('Internal connection details', $item->failure['message']);
    }

    #[TestWith(['tag_manager', ['container_id' => 'X-123']])]
    #[TestWith(['competitor_analyst', ['competitor_url' => 'https://127.0.0.1/']])]
    #[TestWith(['competitor_analyst', ['competitor_url' => self::PAGE.'/#pricing']])]
    public function test_invalid_role_settings_are_rejected(string $role, array $settings): void
    {
        $this->expectException(ValidationException::class);
        $this->assign($role, $settings);
    }

    private function assign(string $key, array $extra = []): AgentHire
    {
        $actions = app(AgentCatalogue::class)->role($key)->actions();

        return app(AgentHires::class)->assign($this->operator, $this->business, $key, ['url' => self::PAGE] + $extra,
            array_fill_keys($actions, 'automatic'), false, null, null);
    }

    private function execute(AgentHire $hire, string $action): AgentWorkItem
    {
        $work = app(AgentWork::class);
        $item = $work->request($this->operator, $this->business, $hire, $action, (string) Str::uuid());
        (new RunAgentWork($this->business->id, $hire->id, $item->id))->handle($work, app(AgentCatalogue::class));

        return $item->refresh();
    }

    private function report(AgentWorkItem $item): array
    {
        $this->assertSame('completed', $item->status, json_encode($item->failure));

        return $item->events()->where('event', 'completed')->sole()->evidence;
    }
}
