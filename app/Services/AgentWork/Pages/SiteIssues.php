<?php

namespace App\Services\AgentWork\Pages;

use App\Models\AgentHire;
use App\Models\AgentSiteIssue;
use Illuminate\Database\Eloquent\Builder;

/** One durable ticket per check and URL family in the approved scope. */
final class SiteIssues
{
    private const SEVERITY = ['critical' => 3, 'warning' => 2, 'info' => 1];

    /** @return Builder<AgentSiteIssue> */
    private function query(AgentHire $hire): Builder
    {
        return AgentSiteIssue::forCustomer($hire->customer_id)->where('agent_hire_id', $hire->id)
            ->where('scope_key', MonitorSettings::scope($hire));
    }

    public function retestUrls(AgentHire $hire): array
    {
        $urls = [];
        foreach ($this->query($hire)->whereNull('resolved_at')->orderBy('last_seen_at')->get() as $issue) {
            foreach ($issue->affected as $url => $evidence) {
                $urls[$url] = true;
            }
        }

        return array_keys($urls);
    }

    /** Called only in the final publication transaction, under the assignment lock. */
    public function reconcile(AgentHire $hire, array $pages, ?array $delivery = null): array
    {
        $tickets = $this->query($hire)->lockForUpdate()->get()->keyBy('issue_key')->all();
        $failed = $checked = $changes = [];
        foreach ($pages as $page) {
            $url = $page['url'];
            $template = MonitorSettings::template($url);
            $checked[$url] = array_flip($page['checks']);
            foreach ($page['issues'] as $issue) {
                $code = $issue['code'];
                $key = hash('sha256', $template."\n".$code);
                $failed[$key][$url] = true;
                if (! isset($tickets[$key])) {
                    $ticket = new AgentSiteIssue;
                    $ticket->customer_id = $hire->customer_id;
                    $ticket->agent_hire_id = $hire->id;
                    $ticket->scope_key = MonitorSettings::scope($hire);
                    $ticket->issue_key = $key;
                    $ticket->code = $code;
                    $ticket->template = $template;
                    $changes[$key] = 'opened';
                    $tickets[$key] = $ticket;
                }
                $ticket = $tickets[$key];
                if ($ticket->resolved_at) {
                    $ticket->reopened++;
                    $ticket->resolved_at = null;
                    $changes[$key] = 'reopened';
                }
                $ticket->last_seen_at = now();
                $affected = $ticket->affected;
                $affected[$url] = [
                    'title' => $issue['title'], 'severity' => $issue['severity'], 'recommendation' => $issue['recommendation'],
                    'detail' => $issue['detail'], 'clicks' => $page['clicks'] ?? null,
                ];
                $ticket->affected = $affected;
            }
        }

        $open = $verified = [];
        foreach ($tickets as $key => $ticket) {
            if ($ticket->resolved_at) {
                continue;
            }
            $affected = $ticket->affected;
            $fixed = $unknown = [];
            foreach ($affected as $url => $evidence) {
                if (isset($failed[$key][$url])) {
                    continue;
                }
                $deliveryRequired = in_array($ticket->code, TagReceipt::EVENT_CODES, true);
                $confirmed = ($delivery['browser'] ?? null) === 'passed' && $delivery['url'] === $url
                    && in_array($ticket->uuid, $delivery['receipt']['issues'] ?? [], true);
                if (isset($checked[$url][$ticket->code]) && (! $deliveryRequired || $confirmed)) {
                    $fixed[] = $url;
                    unset($affected[$url]);
                } else {
                    $unknown[] = $url;
                }
            }
            $ticket->affected = $affected;
            if (! $affected) {
                $ticket->resolved_at = now();
            } else {
                // A later warning must not hide a more serious unresolved
                // failure from another URL in the same template.
                $worst = null;
                foreach ($affected as $entry) {
                    if (! $worst || (self::SEVERITY[$entry['severity']] ?? 0) > (self::SEVERITY[$worst['severity']] ?? 0)) {
                        $worst = $entry;
                    }
                }
                $ticket->title = $worst['title'];
                $ticket->severity = $worst['severity'];
                $ticket->recommendation = $worst['recommendation'];
            }
            if ($ticket->isDirty()) {
                $ticket->save();
            }
            $summary = [
                'id' => $ticket->uuid, 'title' => $ticket->title, 'code' => $ticket->code, 'severity' => $ticket->severity,
                'template' => $ticket->template, 'recommendation' => $ticket->recommendation,
                'verified' => $fixed, 'unverified' => $unknown, 'affected' => $affected,
                'status' => ! $affected ? 'resolved' : ($changes[$key] ?? ($fixed ? 'partially_fixed' : 'open')),
                'reopened' => $ticket->reopened, 'since' => $ticket->created_at?->toDateString(),
                'clicks' => array_sum(array_column($affected, 'clicks')),
            ];
            if ($affected) {
                $open[] = $summary;
            } else {
                $verified[] = $summary;
            }
        }
        $priority = static fn ($ticket) => [
            self::SEVERITY[$ticket['severity']] ?? 0,
            $ticket['clicks'], count($ticket['affected']),
        ];
        usort($open, static fn ($a, $b) => $priority($b) <=> $priority($a));

        return [$open, $verified];
    }
}
