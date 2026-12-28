<?php

namespace App\Services\AgentWork\Pages;

use App\Jobs\RunAgentWork;
use App\Models\AgentHire;
use App\Models\AgentWorkItem;
use App\Services\AgentWork\AgentCatalogue;
use App\Services\AgentWork\AgentWork;
use App\Services\AgentWork\Knowledge\BusinessKnowledge;
use App\Services\AgentWork\Knowledge\ReportKnowledge;
use App\Services\AgentWork\RunnableAgent;
use App\Services\AgentWork\ToolReport;
use App\Services\AgentWork\WorkUnavailable;

/** An inspection and a publication are separate queue deliveries of the same request. */
final readonly class SiteMonitor
{
    public function __construct(private SiteCapture $capture, private SiteIssues $issues) {}

    public function advance(AgentHire $hire, AgentWorkItem $item, AgentWork $work): void
    {
        $settings = $hire->settings;
        $limit = $settings['page_limit'];
        $state = $item->scan_state;
        if ($state === null) {
            $urls = array_unique([...MonitorSettings::seeds($settings), ...$this->issues->retestUrls($hire)]);
            $state = ['pending' => array_slice($urls, 0, $limit), 'pages' => [], 'limited' => count($urls) > $limit, 'referrers' => []];
        }

        if ($state['pending']) {
            $url = array_shift($state['pending']);
            $page = $this->capture->inspect($hire, $url);
            // After an HTTPS upgrade the original seed and the secure link
            // refer to the same approved path. Keep its first URL for retests.
            $known = [];
            foreach ([...array_column($state['pages'], 'url'), $url, ...$state['pending']] as $seen) {
                $known[parse_url($seen, PHP_URL_PATH)] = $seen;
            }
            foreach ($page['links'] as $link) {
                $path = parse_url($link, PHP_URL_PATH);
                if (! isset($known[$path])) {
                    if (count($known) >= $limit) {
                        $state['limited'] = true;

                        continue;
                    }
                    $known[$path] = $link;
                    $state['pending'][] = $link;
                }
                $link = $known[$path];
                if ($link !== $url && count($state['referrers'][$link] ?? []) < 3) {
                    $state['referrers'][$link][] = $url;
                }
            }
            unset($page['links']);
            $state['pages'][] = $page;
            if ($next = $work->checkpoint($item, $state)) {
                RunAgentWork::enqueue($next);
            }

            return;
        }

        $review = ($settings['managed_gtm'] ?? false) ? app(ManagedTags::class)->inspect($hire) : null;
        $pages = $state['pages'];
        if ($review) {
            // A valid managed container alone does not establish that this
            // journey uses it. Require the assigned loader on the start page.
            if ($review['proposal'] && ! in_array($settings['container_id'], $pages[0]['scripts'] ?? [], true)) {
                $review['proposal'] = null;
                foreach ($review['issues'] as $key => $issue) {
                    if ($issue['code'] === 'gtm_duplicate') {
                        $review['issues'][$key]['recommendation'] = 'Confirm the assigned container on the starting page and inspect again before proposing a pause.';
                    }
                }
            }
            array_push($pages[0]['checks'], ...$review['checks']);
            array_push($pages[0]['issues'], ...$review['issues']);
        }
        foreach ($pages as $i => $page) {
            $pages[$i]['referrers'] = $state['referrers'][$page['url']] ?? [];
            if (! $page['available'] && $pages[$i]['referrers']) {
                $pages[$i]['issues'][0]['detail'] .= ' Linked from '.implode(', ', $pages[$i]['referrers']).'.';
            }
        }

        $signals = null;
        if ($hire->usesOwnerSetup()) {
            $role = app(AgentCatalogue::class)->role($hire->role);
            if (! $role instanceof RunnableAgent) {
                throw new WorkUnavailable('unavailable', 'This role cannot run yet.');
            }
            $signals = app(ToolReport::class)->run($role, $hire, $item);
            $signals = app(ReportKnowledge::class)->apply($hire, $signals, ['scripts' => $pages[0]['scripts'] ?? []]);
        }

        $work->complete($item, function (AgentWorkItem $locked) use ($hire, $state, $pages, $review, $signals, $item) {
            $locked->setAttribute('input_coverage', $item->getAttribute('input_coverage'));
            if (! empty($signals['knowledge_sources']) && ! app(BusinessKnowledge::class)->current($hire, $signals['knowledge_sources'])) {
                throw new WorkUnavailable('knowledge_changed', 'A source changed during this run. Review your business knowledge and retry.');
            }
            $delivery = TagReceipt::retest($hire, $locked, $pages[0]);
            [$open, $fixed] = $this->issues->reconcile($hire, $pages, $delivery);
            if ($delivery) {
                $delivery['issues'] = array_column(array_filter($open, fn ($ticket) => in_array($ticket['code'], TagReceipt::EVENT_CODES, true)
                    && isset($ticket['affected'][$delivery['url']])), 'id');
                $delivery['verified'] = $delivery['browser'] === 'passed' && ! $delivery['issues']
                    && (bool) array_intersect($delivery['receipt']['issues'] ?? [], array_column($fixed, 'id'));
            }
            $locked->scan_state = ['complete' => true];
            $locked->change_plan = $review['proposal'] ?? null;
            if ($review) {
                $this->retireSupersededPause($hire, $locked);
            }
            $locked->record('verified', null, ['pages' => count($pages), 'resolved' => count($fixed), 'open' => count($open)]);

            $report = $this->report($hire, $pages, $open, $fixed, $state['limited'], $review, $delivery);
            if ($signals) {
                $report['summary'] .= $signals['summary'];
                array_push($report['metrics'], ...$signals['metrics']);
                array_push($report['findings'], ...$signals['findings']);
                $report += $signals;
            }

            return $report;
        });
    }

    /** This inspection and the pending decision are serialised by the hire lock. */
    private function retireSupersededPause(AgentHire $hire, AgentWorkItem $inspection): void
    {
        $pending = $hire->workItems()->where('action', 'publish_tag')->where('status', 'awaiting_approval')
            ->where('scope_version', $hire->scope_version)->lockForUpdate()->first();
        if (! $pending || ($pending->change_plan['kind'] ?? null) !== 'pause_duplicate'
            || ($pending->change_plan['digest'] ?? null) === ($inspection->change_plan['digest'] ?? null)) {
            return;
        }
        $pending->status = 'cancelled';
        $pending->finished_at = now();
        $pending->save();
        $pending->record('cancelled', null, ['reason' => 'superseded_by_inspection', 'review' => $inspection->uuid]);
    }

    private function report(AgentHire $hire, array $pages, array $open, array $fixed, bool $limited, ?array $review, ?array $delivery): array
    {
        $seo = $hire->role === 'seo_auditor';
        $total = count($pages);
        $readable = count(array_filter(array_column($pages, 'available')));
        $metrics = [
            ['label' => 'Pages assessed', 'value' => "{$readable} of {$total}"],
            ['label' => 'Open issues', 'value' => (string) count($open)],
            ['label' => 'Verified fixes', 'value' => (string) count($fixed)],
            ['label' => 'Reopened', 'value' => (string) count(array_filter($open, fn ($issue) => $issue['status'] === 'reopened'))],
        ];
        if ($seo) {
            $scores = array_column($pages, 'score');
            $known = count(array_intersect(array_column($pages, 'indexing'), ['Indexed', 'Not indexed']));
            $metrics[] = ['label' => 'Average SEO score', 'value' => $scores ? round(array_sum($scores) / count($scores)).'/100' : 'Unknown'];
            $metrics[] = ['label' => 'Index status known', 'value' => "{$known} of {$total}"];
            $summary = 'Issues are grouped by URL path and check. Priority reflects severity, then available Search Console clicks and affected pages. An unknown index status requires separate verification.';
        } else {
            $summary = $pages[0]['runtime'] ?? 'The event journey could not be verified because the starting page was unavailable.';
            if ($delivery['verified'] ?? false) {
                $summary = str_replace('Destination receipt remains unverified.', 'The owner verified a separate test event in GA4 and the browser retest passed.', $summary);
            }
            $metrics[] = ['label' => 'Journey tests', 'value' => ($pages[0]['runtime_tested'] ?? false) ? '4 completed' : 'Unverified'];
            if ($review) {
                $metrics[] = ['label' => 'Live GTM version', 'value' => (string) $review['version']];
            }
        }
        if ($limited) {
            $summary .= ' The page limit was reached. Some destinations were not checked.';
        }
        $findings = [];
        foreach ([...$open, ...$fixed] as $ticket) {
            $count = count($ticket['affected']);
            $state = match ($ticket['status']) {
                'resolved' => 'Verified fix', 'reopened' => 'Reopened', 'partially_fixed' => 'Partially fixed', 'opened' => 'New', default => 'Open',
            };
            $detail = ['Issue '.substr($ticket['id'], -12).' · First seen '.$ticket['since']
                .($ticket['reopened'] ? ' · Reopened '.$ticket['reopened'].($ticket['reopened'] === 1 ? ' time' : ' times') : '')];
            foreach ($ticket['affected'] as $url => $evidence) {
                $detail[] = $url.' — '.(in_array($url, $ticket['unverified'], true) ? 'Not verified this run. Previously observed — ' : '').$evidence['detail'];
            }
            if ($ticket['verified']) {
                $detail[] = 'Passed retest on '.implode(', ', $ticket['verified']).'.';
            }
            if (in_array($ticket['id'], $delivery['issues'] ?? [], true) && $delivery['browser'] === 'passed') {
                $ticket['recommendation'] = 'Browser checks passed. Confirm a separate test event arrived once in GA4, record the receipt and retest.';
            }
            $findings[] = [
                'title' => $state.' · '.$ticket['title'].' · '.$ticket['template'].($count ? " ({$count})" : ''),
                'detail' => implode("\n", $detail), 'severity' => $count ? $ticket['severity'] : 'good',
                'recommendation' => $count ? $ticket['recommendation'] : '',
            ];
        }
        $evidence = [];
        foreach ($pages as $page) {
            $result = $page['mode'];
            if ($page['status']) {
                $result .= ' · HTTP '.$page['status'];
            }
            if ($seo && isset($page['score'])) {
                $result .= ' · Score '.$page['score'].'/100 · Google indexing '.strtolower($page['indexing']);
                if (isset($page['clicks'])) {
                    $result .= ' · '.$page['clicks'].' clicks in 28 days';
                }
            } elseif (isset($page['scripts'])) {
                $result .= ' · '.(implode(', ', $page['scripts']) ?: 'No script IDs found');
            }
            $evidence[] = ['url' => $page['url'], 'result' => $result, 'checked_at' => $page['checked_at']];
        }

        return [
            'title' => $seo ? 'Technical SEO audit' : 'Tag and event review',
            'summary' => $summary, 'metrics' => $metrics, 'findings' => $findings, 'pages' => $evidence,
            'tickets' => array_map(fn ($t) => array_intersect_key($t, array_flip(['id', 'code', 'template', 'status', 'since', 'reopened', 'verified', 'unverified'])), [...$open, ...$fixed]),
            ...($delivery ? ['delivery' => $delivery] : []),
        ];
    }
}
