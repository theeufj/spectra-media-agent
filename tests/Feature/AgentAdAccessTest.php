<?php

namespace Tests\Feature;

use App\Jobs\RunAgentWork;
use App\Models\AgentToolGrant;
use App\Models\Customer;
use App\Models\EnabledPlatform;
use App\Models\User;
use App\Services\AgentWork\AgentCatalogue;
use App\Services\AgentWork\AgentTools;
use App\Services\AgentWork\AgentWork;
use App\Services\AgentWork\DirectAdAccess;
use App\Services\AgentWork\Mcp\AgentReader;
use App\Services\AgentWork\WorkspaceInvitations;
use App\Services\AgentWork\WorkUnavailable;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;
use ZipArchive;

final class AgentAdAccessTest extends TestCase
{
    use DatabaseTransactions;

    private const GOOGLE = 'https://www.googleapis.com/auth/adwords';

    private const GOOGLE_TOKEN = 'https://oauth2.googleapis.com/token';

    private const GOOGLE_API = 'https://googleads.googleapis.com/v26/customers';

    private const MS = 'https://ads.microsoft.com/msads.manage';

    private const MS_TOKEN = 'https://login.microsoftonline.com/common/oauth2/v2.0/token';

    private const MS_API = 'https://clientcenter.api.bingads.microsoft.com/CustomerManagement/v13/';

    private const MS_REPORT = 'https://reporting.api.bingads.microsoft.com/Reporting/v13/GenerateReport/';

    private User $owner;

    private Customer $business;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-23 06:00 UTC'));
        $this->withoutVite();
        Mail::fake();
        config([
            'agent_work.enabled' => true,
            'services.agent_ads.google_ads' => ['client_id' => 'google-client', 'client_secret' => 'google-secret'],
            'services.agent_ads.microsoft_ads' => ['client_id' => 'ms-client', 'client_secret' => 'ms-secret'],
            'services.google.ads_api_version' => 'V26',
            'googleads.path' => null,
            'googleads.mcc_customer_id' => null, 'googleads.mcc_refresh_token' => null,
            'microsoftads.environment' => 'production', 'microsoftads.developer_token' => 'ms-developer',
            'microsoftads.manager_account_id' => null, 'microsoftads.refresh_token' => null,
        ]);
        $this->owner = User::factory()->create();
        $this->business = app(WorkspaceInvitations::class)->create($this->owner->email, ['paid_media_manager']);
        $this->business->users()->attach($this->owner, ['role' => 'owner']);
        $this->actingAs($this->owner);
        $this->post(route('agents.setup', $this->business), ['website' => '1.1.1.1', 'timezone' => 'UTC'])->assertSessionHasNoErrors();
        $this->business->refresh()->forceFill(['currency_code' => 'AUD'])->saveQuietly();
    }

    private function start(string $tool, array $access = []): array
    {
        $params = $access ?: ['recipientIds' => app(AgentTools::class)->recipientIds($this->business, $tool)];
        $response = $this->post(route('agents.ads.start', [$this->business, $tool]), ['consent' => true] + $params)
            ->assertSessionHasNoErrors()->assertRedirect();
        $url = $response->headers->get('Location');
        parse_str(parse_url($url, PHP_URL_QUERY), $auth);
        $google = $tool === 'google_ads';
        $this->assertSame($google ? 'accounts.google.com' : 'login.microsoftonline.com', parse_url($url, PHP_URL_HOST));
        $this->assertSame($google ? self::GOOGLE : self::MS.' offline_access', $auth['scope']);
        $this->assertSame($google ? 'google-client' : 'ms-client', $auth['client_id']);
        $this->assertSame(route('agents.ads.callback', $tool), $auth['redirect_uri']);
        $this->assertSame('S256', $auth['code_challenge_method']);
        $this->assertStringNotContainsString('secret', $url);

        return $auth;
    }

    private function providerCallback(string $tool, string $state)
    {
        return $this->get(route('agents.ads.callback', [$tool, 'state' => $state, 'code' => 'provider-code']));
    }

    private function page(): array
    {
        $page = $this->get(route('agents.workspace', $this->business))->assertOk()
            ->assertDontSee('private-refresh')->assertDontSee('private-access')->assertDontSee('ms-secret')
            ->assertDontSee('google-secret')->viewData('page');

        return $page['props'];
    }

    private function discover(string $tool, array $access = []): array
    {
        $auth = $this->start($tool, $access);
        $this->providerCallback($tool, $auth['state'])->assertRedirect(route('agents.workspace', $this->business))
            ->assertSessionHasNoErrors()->assertHeader('Referrer-Policy', 'no-referrer');
        Http::assertSent(fn (Request $request) => $request->url() === ($tool === 'google_ads' ? self::GOOGLE_TOKEN : self::MS_TOKEN)
            && $request['grant_type'] === 'authorization_code' && $request['code'] === 'provider-code'
            && $request['client_id'] === $auth['client_id'] && $request['redirect_uri'] === $auth['redirect_uri']
            && rtrim(strtr(base64_encode(hash('sha256', $request['code_verifier'], true)), '+/', '-_'), '=') === $auth['code_challenge']);
        $choices = $this->page()['choices'];
        $this->assertSame($tool, $choices['tool']);
        $this->assertArrayNotHasKey('credentials', $choices);
        $this->assertSame($access['insights'] ?? false, $choices['insights']);

        return ['selection' => $choices['selection'], 'resource_id' => $choices['resources'][0]['id']];
    }

    private function google(string $result = 'active'): array
    {
        $account = ['id' => '1234567890', 'manager' => false, 'testAccount' => false, 'status' => 'ENABLED', 'descriptiveName' => 'Example'];
        $token = ['scope' => self::GOOGLE, 'access_token' => 'private-access'];

        return [
            self::GOOGLE_TOKEN => Http::sequence()->push(['refresh_token' => 'private-refresh'] + $token)->push($token),
            self::GOOGLE_API.':listAccessibleCustomers' => Http::response(['resourceNames' => ['customers/1234567890']]),
            self::GOOGLE_API.'/1234567890/googleAds:search' => Http::sequence()
                ->push(['results' => [['customer' => $account]]])
                ->push(match ($result) {
                    'empty' => ['results' => []],
                    'denied' => ['error' => ['status' => 'PERMISSION_DENIED']],
                    'active' => ['results' => [[
                        'customer' => $account + ['currencyCode' => 'AUD', 'timeZone' => 'UTC'],
                        'segments' => ['date' => '2026-12-22'],
                        'metrics' => ['costMicros' => '9850000', 'clicks' => '31', 'conversions' => 2],
                    ]]],
                    default => throw new \InvalidArgumentException('Unknown Google Ads test response'),
                }, $result === 'denied' ? 403 : 200),
        ];
    }

    private function microsoft(string $status = 'Active'): array
    {
        $file = tmpfile();
        $zip = new ZipArchive;
        $zip->open(stream_get_meta_data($file)['uri'], ZipArchive::OVERWRITE);
        $zip->addFromString('day.csv', "TimePeriod,CustomerId,AccountId,CurrencyCode,Spend,Clicks,ConversionsQualified\n2026-12-22,1234,5678,AUD,8.75,12,1");
        $zip->close();
        $bytes = file_get_contents(stream_get_meta_data($file)['uri']);
        fclose($file);
        $token = ['scope' => self::MS, 'access_token' => 'private-access'];

        return [
            self::MS_TOKEN => Http::sequence()->push(['refresh_token' => 'private-refresh'] + $token)
                ->push(['refresh_token' => 'rotated-refresh'] + $token),
            self::MS_API.'User/Query' => Http::response(['User' => ['Id' => 7123]]),
            self::MS_API.'Accounts/Search' => Http::response(['Accounts' => [[
                'Id' => 5678, 'ParentCustomerId' => 1234, 'Name' => 'Bikes', 'AccountLifeCycleStatus' => $status,
            ]]]),
            self::MS_REPORT.'Submit' => Http::response(['ReportRequestId' => 'report']),
            self::MS_REPORT.'Poll' => Http::response(['ReportRequestStatus' => [
                'Status' => 'Success', 'ReportDownloadUrl' => 'https://8.8.8.8/report.zip',
            ]]),
            'https://8.8.8.8/report.zip' => Http::response($bytes, 200, ['Content-Type' => 'application/zip']),
        ];
    }

    #[TestWith(['google_ads', '1234567890', '9.85'])]
    #[TestWith(['microsoft_ads', '1234:5678', '8.75'])]
    public function test_owner_sign_in_to_paid_media_report_never_needs_manager_access(string $tool, string $id, string $spend): void
    {
        Http::fake($tool === 'google_ads' ? $this->google() : $this->microsoft());
        $source = collect($this->page()['tools'])->sole('key', $tool);
        $this->assertTrue($source['directAvailable']);
        $this->assertNull($source['account']);
        $selection = $this->discover($tool);
        $this->assertSame($id, $selection['resource_id']);
        $this->assertFalse(AgentToolGrant::exists());
        $select = route('agents.ads.select', [$this->business, $tool]);
        $this->post($select, ['resource_id' => '9876543210'] + $selection)->assertSessionHasErrors('resource_id');
        $this->post($select, ['write' => true] + $selection)->assertSessionHasErrors('write');
        $this->post($select, $selection + ['name' => 'spoofed', 'insights' => true])
            ->assertSessionHasNoErrors()->assertRedirect(route('agents.workspace', $this->business));
        $this->post($select, $selection)->assertSessionHasErrors('ads_access');
        $grant = AgentToolGrant::sole();
        $this->assertSame($id, $grant->resource_id);
        $this->assertSame($id, $grant->credentials['account']);
        $this->assertTrue($grant->credentials['direct']);
        $this->assertArrayNotHasKey('insights', $grant->credentials);
        $this->assertArrayNotHasKey('access_token', $grant->credentials);
        $this->assertStringNotContainsString('private-refresh', $grant->getRawOriginal('credentials'));
        $this->assertStringNotContainsString('spoofed', $grant->resource_name);
        $this->assertTrue(collect($this->page()['tools'])->sole('key', $tool)['direct']);
        $hire = $this->business->agentHires()->sole();
        $this->assertSame('active', $hire->status);
        $item = $hire->workItems()->where('status', 'queued')->sole();
        (new RunAgentWork($this->business->id, $hire->id, $item->id))->handle(app(AgentWork::class), app(AgentCatalogue::class));
        $this->assertSame('completed', $item->refresh()->status, json_encode($item->failure));
        $report = json_encode($item->events()->where('event', 'completed')->sole()->evidence);
        $this->assertStringContainsString($spend, $report);
        $this->assertStringNotContainsString('private-', $report.json_encode($hire->settings));
        $this->assertSame($tool === 'microsoft_ads' ? 'rotated-refresh' : 'private-refresh', $grant->refresh()->credentials['refresh_token']);
        Http::assertSent(fn (Request $request) => in_array($request->url(), [self::GOOGLE_TOKEN, self::MS_TOKEN], true) && $request['grant_type'] === 'refresh_token' && $request['refresh_token'] === 'private-refresh');
        Http::assertNotSent(fn (Request $request) => $request->hasHeader('login-customer-id') || str_contains($request->url(), 'mutate'));
        $this->assertNull(AgentTools::managedAccount($this->business->refresh()));
        $this->assertNull(AgentTools::managedMicrosoftAccount($this->business));
        $this->assertFalse($this->business->hasAdvertising());
        Http::assertNotSent(fn (Request $r) => str_contains($r['query'] ?? '', 'FROM campaign'));
        $this->delete(route('agents.tools.disconnect', [$this->business, $tool]))->assertSessionHasNoErrors();
        $this->expectException(WorkUnavailable::class);
        app(DirectAdAccess::class)->export($this->business, $hire, $grant, 'old');
    }

    #[TestWith(['Draft'])]
    #[TestWith(['Pending'])]
    public function test_microsoft_setup_accounts_can_only_be_read_while_the_workspace_is_enabled(string $status): void
    {
        $key = 'services.agent_ads.microsoft_ads.setup_workspace_uuid';
        config([$key => $this->business->uuid]);
        Http::fake($this->google('empty') + $this->microsoft($status));
        $hire = $this->business->agentHires()->sole();
        $sharing = ['insights' => true, 'insightIds' => [$hire->uuid]];
        $this->post(route('agents.ads.select', [$this->business, 'google_ads']), $this->discover('google_ads', $sharing))
            ->assertSessionHasNoErrors();
        $selection = $this->discover('microsoft_ads', $sharing);
        $this->assertStringContainsString($status, $this->page()['choices']['resources'][0]['name']);
        $select = route('agents.ads.select', [$this->business, 'microsoft_ads']);
        $this->post($select, ['write' => true] + $selection)->assertSessionHasErrors('write');
        $this->post($select, $selection + ['setup_status' => 'Active', 'name' => 'Spoofed'])->assertSessionHasNoErrors();
        $grant = AgentToolGrant::where('tool', 'microsoft_ads')->sole();
        $this->assertSame($status, $grant->credentials['setup_status']);
        $this->assertTrue($grant->credentials['direct']);
        $this->assertSame('1234:5678', $grant->resource_id);
        $this->assertStringContainsString($status, $grant->resource_name);

        $item = $hire->workItems()->where('status', 'queued')->sole();
        (new RunAgentWork($this->business->id, $hire->id, $item->id))->handle(app(AgentWork::class), app(AgentCatalogue::class));
        $this->assertSame('completed', $item->refresh()->status);
        $report = $item->events()->where('event', 'completed')->sole()->evidence;
        $metrics = array_column($report['metrics'], 'value', 'label');
        $this->assertSame('8.75', $metrics['Microsoft Advertising spend']);
        $this->assertSame('No recorded activity', $metrics['Google Ads activity']);
        Http::assertNotSent(fn (Request $request) => array_key_exists('setup_workspace_uuid', $request->data()));
        $this->assertFalse($this->business->refresh()->hasAdvertising());

        config([$key => null]);
        $this->assertSame(['google_ads'], array_keys(app(AgentTools::class)->forHire($hire, $this->business)));
        $this->expectException(WorkUnavailable::class);
        app(DirectAdAccess::class)->export($this->business, $hire, $grant->refresh(), 'current');
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function test_pending_microsoft_account_requires_a_successful_prior_window_before_claiming_inactivity(bool $priorWindowReady): void
    {
        config(['services.agent_ads.microsoft_ads.setup_workspace_uuid' => $this->business->uuid]);
        $responses = $this->microsoft('Pending');
        $unavailable = ['OperationErrors' => [['Code' => 2004, 'ErrorCode' => 'NoCompleteDataAvaliable']]];
        $responses[self::MS_REPORT.'Submit'] = Http::sequence()->push($unavailable, 400)
            ->push($priorWindowReady ? ['ReportRequestId' => 'previous'] : $unavailable, $priorWindowReady ? 200 : 400);
        $responses[self::MS_REPORT.'Poll'] = Http::response(['ReportRequestStatus' => [
            'Status' => 'Success', 'ReportDownloadUrl' => null,
        ]]);
        Http::fake($this->google('empty') + $responses);
        $hire = $this->business->agentHires()->sole();
        $sharing = ['insights' => true, 'insightIds' => [$hire->uuid]];
        foreach (['google_ads', 'microsoft_ads'] as $tool) {
            $this->post(route('agents.ads.select', [$this->business, $tool]), $this->discover($tool, $sharing))
                ->assertSessionHasNoErrors();
        }
        $item = $hire->workItems()->where('status', 'queued')->sole();
        (new RunAgentWork($this->business->id, $hire->id, $item->id))->handle(app(AgentWork::class), app(AgentCatalogue::class));

        $requests = Http::recorded(fn (Request $r) => $r->url() === self::MS_REPORT.'Submit')->values();
        $this->assertCount(2, $requests);
        foreach ([[9, 22], [8, 21]] as $index => [$start, $end]) {
            $request = $requests[$index][0]['ReportRequest'];
            $this->assertTrue($request['ReturnOnlyCompleteData']);
            $this->assertSame(['Year' => 2026, 'Month' => 12, 'Day' => $start], $request['Time']['CustomDateRangeStart']);
            $this->assertSame(['Year' => 2026, 'Month' => 12, 'Day' => $end], $request['Time']['CustomDateRangeEnd']);
        }
        Http::assertNotSent(fn (Request $r) => $r->url() === 'https://8.8.8.8/report.zip');
        if (! $priorWindowReady) {
            Http::assertNotSent(fn (Request $r) => $r->url() === self::MS_REPORT.'Poll');
            $this->assertSame('failed', $item->refresh()->status);
            $this->assertSame('missing_spend', $item->failure['code']);
            $this->assertFalse($item->events()->where('event', 'completed')->exists());

            return;
        }

        Http::assertSent(fn (Request $r) => $r->url() === self::MS_REPORT.'Poll' && $r['ReportRequestId'] === 'previous');
        $this->assertSame('completed', $item->refresh()->status);
        $report = $item->events()->where('event', 'completed')->sole()->evidence;
        $metrics = array_column($report['metrics'], 'value', 'label');
        $this->assertSame('No recorded activity', $metrics['Google Ads activity']);
        $this->assertSame('No recorded activity', $metrics['Microsoft Advertising activity']);
        $this->assertArrayNotHasKey('Microsoft Advertising spend', $metrics);
        $finding = collect($report['findings'])->sole('title', 'Microsoft Advertising · No recorded activity');
        foreach (['2026-12-08', '2026-12-21'] as $date) {
            $this->assertStringContainsString($date, $report['summary']);
            $this->assertStringContainsString($date, $finding['detail']);
        }
        $this->assertStringContainsString('2026-12-22', $report['summary']);
    }

    public function test_disabling_setup_reporting_invalidates_a_pending_microsoft_selection(): void
    {
        $key = 'services.agent_ads.microsoft_ads.setup_workspace_uuid';
        config([$key => $this->business->uuid]);
        Http::fake($this->microsoft('Draft'));
        $selection = $this->discover('microsoft_ads');
        config([$key => null]);
        $this->post(route('agents.ads.select', [$this->business, 'microsoft_ads']), $selection)->assertNotFound();
        $this->assertFalse(AgentToolGrant::exists());
        Queue::assertNothingPushed();
    }

    #[TestWith([null])]
    #[TestWith(['00000000-0000-4000-8000-000000000001'])]
    #[TestWith(['*'])]
    #[TestWith(['this-workspace'])]
    public function test_microsoft_setup_choices_require_an_exact_server_side_workspace_match(?string $configured): void
    {
        $enabled = $configured === 'this-workspace';
        config(['services.agent_ads.microsoft_ads.setup_workspace_uuid' => $enabled ? $this->business->uuid : $configured]);
        $responses = $this->microsoft();
        $accounts = [];
        foreach (['Active', 'Pause', 'Draft', 'Pending', 'Suspended', 'Inactive'] as $index => $status) {
            $accounts[] = ['Id' => 5678 + $index, 'ParentCustomerId' => 1234, 'Name' => 'Bikes', 'AccountLifeCycleStatus' => $status];
        }
        $responses[self::MS_API.'Accounts/Search'] = Http::response(['Accounts' => $accounts]);
        Http::fake($responses);
        $selection = $this->discover('microsoft_ads', [
            'recipientIds' => [$this->business->agentHires()->sole()->uuid],
            'setup_workspace_uuid' => $this->business->uuid,
        ]);
        $allowed = $enabled ? ['1234:5678', '1234:5679', '1234:5680', '1234:5681'] : ['1234:5678', '1234:5679'];
        $this->assertEqualsCanonicalizing($allowed, array_column($this->page()['choices']['resources'], 'id'));
        $this->post(route('agents.ads.select', [$this->business, 'microsoft_ads']), [
            'resource_id' => $enabled ? '1234:5682' : '1234:5680', 'status' => 'Active',
        ] + $selection)->assertSessionHasErrors('resource_id');
        $this->assertFalse(AgentToolGrant::exists());
        Queue::assertNothingPushed();
    }

    public function test_both_direct_providers_contribute_separate_totals_to_the_same_report(): void
    {
        Http::fake($this->google() + $this->microsoft());
        $hire = $this->business->agentHires()->sole();
        $sharing = ['insights' => true, 'insightIds' => [$hire->uuid]];
        foreach (['google_ads', 'microsoft_ads'] as $tool) {
            $this->post(route('agents.ads.select', [$this->business, $tool]), $this->discover($tool, $sharing))
                ->assertSessionHasNoErrors();
        }
        $item = $hire->workItems()->where('status', 'queued')->sole();
        (new RunAgentWork($this->business->id, $hire->id, $item->id))->handle(app(AgentWork::class), app(AgentCatalogue::class));
        $this->assertSame('completed', $item->refresh()->status, json_encode($item->failure));
        $report = json_encode($item->events()->where('event', 'completed')->sole()->evidence);
        $this->assertStringContainsString('Google Ads spend', $report);
        $this->assertStringContainsString('9.85', $report);
        $this->assertStringContainsString('Microsoft Advertising spend', $report);
        $this->assertStringContainsString('8.75', $report);
        $this->assertStringNotContainsString('18.60', $report);
        $this->assertStringNotContainsString('private-', $report);
    }

    #[TestWith([null])]
    #[TestWith(['active'])]
    #[TestWith(['empty'])]
    #[TestWith(['denied'])]
    public function test_empty_microsoft_report_preserves_other_ad_totals_and_does_not_hide_a_failed_read(?string $google): void
    {
        $responses = $this->microsoft();
        $responses[self::MS_REPORT.'Poll'] = Http::response(['ReportRequestStatus' => [
            'Status' => 'Success', 'ReportDownloadUrl' => null,
        ]]);
        $withGoogle = $google !== null;
        Http::fake($responses + ($withGoogle ? $this->google($google) : []));
        $hire = $this->business->agentHires()->sole();
        $tools = $withGoogle ? ['google_ads', 'microsoft_ads'] : ['microsoft_ads'];
        $sharing = $withGoogle ? ['insights' => true, 'insightIds' => [$hire->uuid]] : [];
        foreach ($tools as $tool) {
            $this->post(route('agents.ads.select', [$this->business, $tool]), $this->discover($tool, $sharing))
                ->assertSessionHasNoErrors();
        }
        $item = $hire->workItems()->where('status', 'queued')->sole();
        (new RunAgentWork($this->business->id, $hire->id, $item->id))->handle(app(AgentWork::class), app(AgentCatalogue::class));
        Http::assertNotSent(fn (Request $r) => $r->url() === 'https://8.8.8.8/report.zip');
        if ($google === 'denied') {
            $this->assertSame('failed', $item->refresh()->status);
            $this->assertSame('missing_spend', $item->failure['code']);

            return;
        }
        $this->assertSame('completed', $item->refresh()->status);
        $report = $item->events()->where('event', 'completed')->sole()->evidence;
        $text = json_encode($report, JSON_THROW_ON_ERROR);
        $this->assertStringContainsString('Microsoft Advertising', $text);
        $this->assertStringContainsStringIgnoringCase('No recorded activity', $text);
        $this->assertStringContainsString('14 completed days', $text);
        $this->assertStringNotContainsString('Could not read', $text);
        $metrics = array_column($report['metrics'], 'value', 'label');
        $this->assertArrayNotHasKey('Microsoft Advertising spend', $metrics);
        $this->assertArrayNotHasKey('Recorded spend', $metrics);
        $this->assertArrayNotHasKey('Budget used', $metrics);
        if ($google === 'active') {
            $this->assertSame('9.85', $metrics['Google Ads spend']);
        } elseif ($google === 'empty') {
            $this->assertSame('No recorded activity', $metrics['Google Ads activity']);
            $this->assertArrayNotHasKey('Google Ads spend', $metrics);
        }
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_only_the_approved_paid_hire_gets_anonymous_campaign_findings_in_work_and_mcp(bool $partial): void
    {
        app(WorkspaceInvitations::class)->addAgent($this->business, 'reporting_analyst');
        $mocks = $this->google();
        $mocks[self::GOOGLE_TOKEN]->push(['access_token' => 'private-access', 'scope' => self::GOOGLE]);
        $campaign = [
            'customer' => ['id' => '1234567890', 'manager' => false, 'testAccount' => false, 'status' => 'ENABLED', 'currencyCode' => 'AUD', 'timeZone' => 'UTC'],
            'campaign' => ['id' => '7531598765', 'name' => 'private-campaign', 'status' => 'ENABLED'],
            'metrics' => ['costMicros' => '7205000', 'clicks' => '20', 'conversions' => 0],
        ];
        $mocks[self::GOOGLE_API.'/1234567890/googleAds:search']->push(['results' => [$campaign]]
            + ($partial ? ['nextPageToken' => 'private-next'] : []));
        Http::fake($mocks);
        $paid = $this->business->agentHires()->where('role', 'paid_media_manager')->sole();
        $analyst = $this->business->agentHires()->where('role', 'reporting_analyst')->sole();
        $access = ['insights' => true, 'insightIds' => [$paid->uuid, $analyst->uuid]];
        $selection = $this->discover('google_ads', $access);
        $this->post(route('agents.ads.select', [$this->business, 'google_ads']), $selection)->assertSessionHasNoErrors();
        $source = collect($this->page()['tools'])->sole('key', 'google_ads');
        $this->assertSame($paid->uuid, $source['campaignReviewer']);
        $this->assertFalse($source['campaignReview']);
        $authorize = route('agents.tools.authorize', [$this->business, 'google_ads']);
        $share = $access + ['connection' => $source['connection'], 'consent' => true];
        $this->post($authorize, $share + ['campaignReviewFor' => $analyst->uuid])->assertSessionHasErrors('campaignReviewFor');
        $this->post($authorize, $share + ['campaignReviewFor' => $paid->uuid])->assertSessionHasNoErrors();
        $approved = collect($this->page()['tools'])->sole('key', 'google_ads');
        $this->assertTrue($approved['campaignReview']);

        foreach ([$paid, $analyst] as $hire) {
            $hire->refresh();
            $item = $hire->workItems()->where('status', 'queued')->where('scope_version', $hire->scope_version)->sole();
            (new RunAgentWork($this->business->id, $hire->id, $item->id))->handle(app(AgentWork::class), app(AgentCatalogue::class));
            $this->assertSame('completed', $item->refresh()->status, json_encode($item->failure));
            $work = $item->events()->where('event', 'completed')->sole()->evidence;
            $mcp = app(AgentReader::class)->report($hire)['report'];
            $next = collect($mcp['next_steps'] ?? [])->firstWhere('title', 'Check Google campaign attribution');
            $this->assertSame($hire === $paid && ! $partial, $next !== null);
            if ($next) {
                $this->assertSame('proposed', $next['status']);
                $this->assertTrue($next['manual']);
            }
            foreach ([$work, $mcp] as $report) {
                $text = json_encode($report);
                $this->assertStringContainsString('9.85', $text);
                foreach (['private-', '7531598765', '1234567890'] as $sensitive) {
                    $this->assertStringNotContainsString($sensitive, $text);
                }
                if ($hire === $paid && ! $partial) {
                    $this->assertStringContainsString('Spend rank 1', $text);
                    $this->assertStringContainsString('2026-12-16 to 2026-12-22 (UTC)', $text);
                    $this->assertStringContainsString('Currently enabled', $text);
                    $this->assertStringContainsString('AUD 7.21, clicks 20, attributed conversions 0', $text);
                    $this->assertStringContainsString('Verify the conversion tag', $text);
                } else {
                    $this->assertStringNotContainsString('Spend rank', $text);
                    $this->assertSame($hire === $paid, str_contains($text, 'campaign review unavailable'));
                }
            }
        }
        $queries = Http::recorded(fn (Request $r) => str_contains($r['query'] ?? '', 'FROM campaign'));
        $this->assertCount(1, $queries);
        $query = $queries->first()[0]['query'];
        $this->assertStringContainsString('LAST_7_DAYS ORDER BY metrics.cost_micros DESC, campaign.id ASC LIMIT 5', $query);
        $this->assertStringNotContainsString('campaign.name', $query);
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'mutate'));
        $this->post($authorize, ['connection' => $approved['connection']] + $share)->assertSessionHasNoErrors();
        $this->assertFalse(collect($this->page()['tools'])->sole('key', 'google_ads')['campaignReview']);
        $this->post($authorize, $share + ['campaignReviewFor' => $paid->uuid])->assertSessionHasErrors('connection');
    }

    public function test_campaign_review_defers_when_time_is_short_and_stale_approval_cannot_be_reused(): void
    {
        $mocks = $this->google();
        $search = self::GOOGLE_API.'/1234567890/googleAds:search';
        $sequence = $mocks[$search];
        $mocks[$search] = function (Request $request) use ($sequence) {
            if (str_contains($request['query'], 'LAST_14_DAYS')) {
                $this->travel(51)->seconds();
            }

            return $sequence($request);
        };
        Http::fake($mocks);
        $selection = $this->discover('google_ads');
        $this->post(route('agents.ads.select', [$this->business, 'google_ads']), $selection)->assertSessionHasNoErrors();
        $source = collect($this->page()['tools'])->sole('key', 'google_ads');
        $this->post(route('agents.tools.authorize', [$this->business, 'google_ads']), [
            'connection' => $source['connection'], 'consent' => true,
            'recipientIds' => $source['recipientIds'], 'campaignReviewFor' => $source['campaignReviewer'],
        ])->assertSessionHasNoErrors();
        $approved = AgentToolGrant::sole();
        $hire = $this->business->agentHires()->sole();
        $item = $hire->workItems()->where('status', 'queued')->where('scope_version', $hire->scope_version)->sole();
        (new RunAgentWork($this->business->id, $hire->id, $item->id))->handle(app(AgentWork::class), app(AgentCatalogue::class));
        $this->assertSame('completed', $item->refresh()->status);
        $report = json_encode(app(AgentReader::class)->report($hire)['report']);
        $this->assertStringContainsString('9.85', $report);
        $this->assertStringContainsString('Earlier imports took longer than expected', $report);
        Http::assertSentCount(5);

        $this->delete(route('agents.tools.disconnect', [$this->business, 'google_ads']))->assertSessionHasNoErrors();
        $this->expectException(WorkUnavailable::class);
        app(DirectAdAccess::class)->campaignReview($this->business, $hire, $approved);
    }

    public function test_unassigned_workspace_can_save_then_explicitly_share_a_direct_connection(): void
    {
        $this->business->agentHires()->delete();
        Http::fake($this->google());
        $selection = $this->discover('google_ads');
        $this->post(route('agents.ads.select', [$this->business, 'google_ads']), $selection)->assertSessionHasNoErrors();
        $this->assertSame([], AgentToolGrant::sole()->hire_ids);
        app(WorkspaceInvitations::class)->addAgent($this->business, 'reporting_analyst');
        $hire = $this->business->agentHires()->sole();
        $this->assertSame([], app(AgentTools::class)->forHire($hire, $this->business));
        Queue::assertNothingPushed();
        $source = collect($this->page()['tools'])->sole('key', 'google_ads');
        $this->post(route('agents.tools.authorize', [$this->business, 'google_ads']), [
            'connection' => $source['connection'], 'recipientIds' => [$hire->uuid], 'consent' => true,
        ])->assertSessionHasNoErrors();
        $this->assertSame([$hire->id], AgentToolGrant::sole()->hire_ids);
        $this->assertSame('active', $hire->refresh()->status);
        Http::assertSentCount(3);
    }

    #[TestWith(['google_ads', 'google'])]
    #[TestWith(['microsoft_ads', 'microsoft'])]
    public function test_direct_reporting_can_be_switched_independently_of_campaigns(string $tool, string $platform): void
    {
        $campaigns = EnabledPlatform::updateOrCreate(['slug' => $platform], ['name' => ucfirst($platform), 'is_enabled' => false]);
        $this->assertFalse(DirectAdAccess::configured($tool));

        config(["services.agent_ads.$tool.reporting_enabled" => true]);
        Http::fake($tool === 'google_ads' ? $this->google() : $this->microsoft());
        $selection = $this->discover($tool);
        $this->post(route('agents.ads.select', [$this->business, $tool]), $selection)->assertSessionHasNoErrors();
        Http::assertNotSent(fn (Request $request) => array_key_exists('reporting_enabled', $request->data()));
        $this->assertFalse(EnabledPlatform::isEnabled($platform));

        $campaigns->update(['is_enabled' => true]);
        config(["services.agent_ads.$tool.reporting_enabled" => null]);
        $this->assertTrue(DirectAdAccess::configured($tool));
        config(["services.agent_ads.$tool.reporting_enabled" => false]);
        $this->assertFalse(DirectAdAccess::configured($tool));
        $this->assertTrue(EnabledPlatform::isEnabled($platform));
        $this->expectException(WorkUnavailable::class);
        app(DirectAdAccess::class)->export($this->business, $this->business->agentHires()->sole(), AgentToolGrant::sole(), 'current');
    }

    public function test_google_review_can_be_limited_to_a_single_owner_without_affecting_other_sources(): void
    {
        $key = 'services.agent_ads.google_ads.test_owner_id';
        config([$key => (string) ($this->owner->id + 1)]);
        $tools = collect($this->page()['tools'])->keyBy('key');
        $this->assertFalse($tools['google_ads']['directAvailable']);
        $this->assertTrue($tools['microsoft_ads']['directAvailable']);
        $this->post(route('agents.ads.start', [$this->business, 'google_ads']), [
            'consent' => true, 'recipientIds' => [$this->business->agentHires()->sole()->uuid],
        ])->assertSessionHasErrors('ads_access');
        Http::assertNothingSent();
        config([$key => (string) $this->owner->id]);
        Http::fake($this->google());
        $selection = $this->discover('google_ads');
        Http::assertNotSent(fn (Request $request) => array_key_exists('test_owner_id', $request->data()));
        $this->post(route('agents.ads.select', [$this->business, 'google_ads']), $selection)->assertSessionHasNoErrors();
        config([$key => 'another-owner']);
        $this->assertSame([], app(AgentTools::class)->forHire($this->business->agentHires()->sole(), $this->business));
    }

    public function test_a_direct_connection_cannot_use_a_reporting_client_shared_with_a_different_product(): void
    {
        config(['services.agent_google.client_id' => 'google-client', 'knowledge_cloud.onedrive.client_id' => 'MS-CLIENT']);
        $this->assertFalse(DirectAdAccess::configured('google_ads'));
        $this->assertFalse(DirectAdAccess::configured('microsoft_ads'));
        Http::assertNothingSent();
    }

    public function test_removal_during_a_microsoft_import_stops_polling_and_downloads(): void
    {
        $mocks = $this->microsoft();
        $mocks[self::MS_REPORT.'Submit'] = function () {
            app(AgentTools::class)->disconnect($this->owner, $this->business, 'microsoft_ads');

            return Http::response(['ReportRequestId' => 'old-report']);
        };
        Http::fake($mocks);
        $selection = $this->discover('microsoft_ads');
        $this->post(route('agents.ads.select', [$this->business, 'microsoft_ads']), $selection)->assertSessionHasNoErrors();
        $hire = $this->business->agentHires()->sole();
        $this->expectException(WorkUnavailable::class);
        try {
            app(DirectAdAccess::class)->export($this->business, $hire, AgentToolGrant::sole(), 'current');
        } finally {
            Http::assertSent(fn (Request $r) => $r->url() === self::MS_REPORT.'Submit');
            Http::assertNotSent(fn (Request $r) => $r->url() === self::MS_REPORT.'Poll' || str_contains($r->url(), 'report.zip'));
        }
    }

    public function test_expanded_reporting_reuses_totals_only_for_approved_hires_and_never_after_replacement(): void
    {
        app(WorkspaceInvitations::class)->addAgent($this->business, 'reporting_analyst');
        $hires = $this->business->agentHires()->orderBy('id')->get();
        $mocks = $this->google();
        $mocks[self::GOOGLE_TOKEN]->push(['access_token' => 'other-access', 'refresh_token' => 'other-refresh', 'scope' => self::GOOGLE]);
        $mocks[self::GOOGLE_API.':listAccessibleCustomers'] = Http::sequence()
            ->push(['resourceNames' => ['customers/1234567890']])->push(['resourceNames' => ['customers/9876543210']]);
        $mocks[self::GOOGLE_API.'/9876543210/googleAds:search'] = Http::response(['results' => [['customer' => [
            'id' => '9876543210', 'manager' => false, 'testAccount' => false, 'status' => 'ENABLED',
        ]]]]);
        Http::fake($mocks);
        $access = ['insights' => true, 'insightIds' => $hires->pluck('uuid')->all()];
        $url = route('agents.ads.select', [$this->business, 'google_ads']);
        $this->post($url, $this->discover('google_ads', $access))->assertSessionHasNoErrors();
        $old = AgentToolGrant::sole();
        $reader = app(DirectAdAccess::class);
        $csv = $reader->export($this->business, $hires[0], $old, 'same-window');
        $this->assertSame($csv, $reader->export($this->business, $hires[1], $old, 'same-window'));
        Http::assertSentCount(5);
        $this->post($url, $this->discover('google_ads', $access))->assertSessionHasNoErrors();
        $this->assertSame('9876543210', AgentToolGrant::sole()->resource_id);
        $this->expectException(WorkUnavailable::class);
        try {
            $reader->export($this->business, $hires[0], $old, 'same-window');
        } finally {
            Http::assertSentCount(8);
        }
    }

    public function test_consent_cannot_be_replayed_swapped_or_extended_to_a_new_hire(): void
    {
        Http::fake($this->microsoft());
        $auth = $this->start('microsoft_ads');
        $this->providerCallback('google_ads', $auth['state'])->assertForbidden();
        $this->providerCallback('microsoft_ads', 'invalid')->assertForbidden();
        Http::assertNothingSent();
        $this->providerCallback('microsoft_ads', $auth['state'])->assertSessionHasNoErrors();
        $this->providerCallback('microsoft_ads', $auth['state'])->assertForbidden();
        $choice = $this->page()['choices'];
        $data = ['selection' => $choice['selection'], 'resource_id' => '1234:5678'];
        $this->post(route('agents.ads.select', [$this->business, 'google_ads']), $data)->assertSessionHasErrors('ads_access');
        app(WorkspaceInvitations::class)->addAgent($this->business, 'reporting_analyst');
        $this->post(route('agents.ads.select', [$this->business, 'microsoft_ads']), $data)->assertSessionHasErrors('ads_access');
        $this->assertFalse(AgentToolGrant::exists());
        Queue::assertNothingPushed();
    }

    public function test_owner_consent_is_required_and_an_unconfigured_app_never_falls_back_to_manager_credentials(): void
    {
        $start = route('agents.ads.start', [$this->business, 'google_ads']);
        $data = ['recipientIds' => [$this->business->agentHires()->sole()->uuid]];
        $this->post($start, $data)->assertSessionHasErrors('consent');
        $this->post($start, $data + ['consent' => true, 'write' => true])->assertSessionHasErrors('write');
        $this->post(route('agents.ads.start', [$this->business, 'ga4']), $data)->assertNotFound();
        $member = User::factory()->create();
        $this->business->users()->attach($member, ['role' => 'member']);
        $this->actingAs($member)->post($start, $data + ['consent' => true])->assertNotFound();
        $this->actingAs($this->owner)->withSession(['impersonate_user_id' => 1])->post($start, $data + ['consent' => true])->assertForbidden();
        session()->forget('impersonate_user_id');
        config(['services.agent_ads.google_ads.client_secret' => null, 'googleads.mcc_refresh_token' => 'not-for-reporting']);
        $this->post($start, $data + ['consent' => true])->assertSessionHasErrors('ads_access');
        $this->assertFalse(collect($this->page()['tools'])->sole('key', 'google_ads')['directAvailable']);
        Http::assertNothingSent();
    }

    #[TestWith(['google_ads'])]
    #[TestWith(['microsoft_ads'])]
    public function test_extra_scopes_or_changed_client_reject_the_connection(string $tool): void
    {
        Http::fake([($tool === 'google_ads' ? self::GOOGLE_TOKEN : self::MS_TOKEN) => Http::response([
            'access_token' => 'private-access', 'refresh_token' => 'private-refresh',
            'scope' => ($tool === 'google_ads' ? self::GOOGLE : self::MS).' email',
        ])]);
        $this->providerCallback($tool, $this->start($tool)['state'])->assertSessionHasErrors('ads_access');
        $state = $this->start($tool)['state'];
        config(["services.agent_ads.$tool.client_id" => 'new-id']);
        $this->providerCallback($tool, $state)->assertSessionHasErrors('ads_access');
        Http::assertSentCount(1);
        $this->assertFalse(AgentToolGrant::exists());
    }
}
