<?php

namespace App\Services\AgentWork;

use App\Models\AgentHire;
use App\Models\AgentPilotBrief;
use App\Models\Customer;
use App\Models\User;
use App\Services\AgentWork\Connectors\ConnectorRegistry;
use App\Services\AgentWork\Connectors\SourceCoverage;
use App\Services\AgentWork\Outcomes\ActionPlan;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Sign-off is evidence of delivery only. It never grants an agent or an AI client new permissions. */
final readonly class PilotBaselines
{
    public function __construct(private AgentCatalogue $catalogue, private AgentTools $tools) {}

    private function reviewers(Customer $business)
    {
        return $business->users()->wherePivot('role', 'owner')->whereNotNull('email_verified_at')
            ->whereNull('banned_at')->get(['users.id', 'users.name', 'users.email']);
    }

    private function choices(Customer $business): array
    {
        $choices = [];
        foreach ($business->agentHires()->where('operator_managed', true)->where('status', 'active')->get() as $hire) {
            if (! $hire->usesOwnerSetup() || ! $this->tools->current($hire, $business, true)) {
                continue;
            }
            $tools = $this->tools->forHire($hire, $business);
            $sources = [];
            $feeds = isset($tools[ConnectorRegistry::FEEDS]) ? SourceCoverage::selection($tools[ConnectorRegistry::FEEDS]) : null;
            if (in_array($hire->role, ['seo_auditor', 'tag_manager', 'social_media_manager', 'content_marketing_manager'], true)) {
                $sources['website'] = $business->website;
            }
            foreach ($tools as $key => $grant) {
                if ($key === 'budget' || ($key === 'performance' && (isset($tools['google_ads']) || isset($tools['microsoft_ads'])))) {
                    continue;
                }
                if ($hire->role === 'paid_media_manager' && ! in_array($key, ['google_ads', 'microsoft_ads', 'performance', ConnectorRegistry::FEEDS], true)) {
                    continue;
                }
                $sources[$key] = $key === ConnectorRegistry::FEEDS
                    ? 'Business feeds · '.$feeds['label']
                    : ConnectorRegistry::TOOLS[$key][0].' · '.$grant->resource_name;
            }
            foreach ($sources as $key => $source) {
                // A changed permission must invalidate an operator's open form, even for the same tool.
                $currency = $key === ConnectorRegistry::FEEDS ? $feeds['currency'] : $business->billingCurrency();
                if (! $currency) {
                    continue;
                }
                $id = hash('sha256', implode('|', [$hire->uuid, $hire->scope_version, $key, $tools[$key]->id ?? '', $business->timezone, $currency]));
                $choices[$id] = [
                    'id' => $id, 'currency' => $currency, 'hire' => $hire->id, 'scope' => $hire->scope_version, 'tool' => $key,
                    'label' => $this->catalogue->name($hire->role).' · '.$source, 'grant' => $tools[$key]->id ?? null,
                    'daily' => in_array($key, ['ga4', 'hubspot', 'search_console', 'google_ads', 'microsoft_ads', 'performance', ConnectorRegistry::FEEDS], true),
                ];
            }
        }

        return $choices;
    }

    private function latest(Customer $business): ?AgentPilotBrief
    {
        return AgentPilotBrief::forCustomer($business)->latest('version')->first();
    }

    private function evidence(Customer $business, AgentPilotBrief $brief, bool $lock = false): array
    {
        $details = $brief->details;
        $hire = AgentHire::forCustomer($business)->whereKey($brief->agent_hire_id)->where('operator_managed', true)->first();
        if (! $hire || $hire->status !== 'active' || $hire->scope_version !== $brief->scope_version
            || ($details['tool'] !== ConnectorRegistry::FEEDS && $business->billingCurrency() !== $details['currency']) || $business->timezone !== $details['timezone']
            || ($hire->settings['tool_ids'][$details['tool']] ?? null) !== $details['grant']
            || ! $this->tools->current($hire, $business, true)
            || ! $this->reviewers($business)->contains('id', $brief->reviewer_id)) {
            return ['reason' => 'Review the agent, permissions and reviewer, then update the brief.'];
        }
        $role = $this->catalogue->role($hire->role);
        $query = $hire->workItems()->forCustomer($business)->where('scope_version', $hire->scope_version)
            ->where('action', $role->actions()[0])->where('target', $role->target($hire->settings))
            ->whereIn('status', ['completed', 'partial', 'failed']);
        if ($brief->accepted_at) {
            // A later week's report does not erase delivery of the agreed period.
            $query->whereKey($brief->agent_work_item_id);
        }
        $item = $query->when($lock, fn ($query) => $query->lockForUpdate())->latest('id')->first();
        if (! $item || $item->status !== 'completed' || ! $item->finished_at) {
            return ['reason' => 'Run the selected agent successfully to provide the baseline.'];
        }
        if ($item->needs_refresh || ($item->revision && ! $item->is_current)) {
            return ['reason' => 'Evidence changed. Run again and review a new brief version.'];
        }
        $coverage = $item->getAttribute('input_coverage')[$details['tool']] ?? null;
        if (($details['tool'] !== 'website' && empty($coverage['complete'])) || $item->hasIncompleteInputs()
            || ($details['tool'] === ConnectorRegistry::FEEDS && ($coverage['currency'] ?? null) !== $details['currency'])) {
            return ['reason' => 'Check missing source data and refresh the agent report.'];
        }
        $day = $item->getAttribute('finished_at')->setTimezone($details['timezone'])->toDateString();
        if (isset($coverage['start']) ? ($coverage['start'] !== $details['start'] || $coverage['end'] !== $details['end'])
                                    : ($day < $details['start'] || $day > $details['end'])) {
            return ['reason' => 'The latest report falls outside the agreed window. Check dates and run again.'];
        }
        $report = $item->events()->forCustomer($business)->where('event', 'completed')->first()?->evidence;
        if (empty($report['title']) || ActionPlan::hasMissingImports($report)) {
            return ['reason' => 'Repair missing evidence and run the agent again.'];
        }

        return ['item' => $item, 'report' => $report];
    }

    public function stage(Customer $business): string
    {
        $brief = $this->latest($business);
        if (! $brief) {
            return 'unbriefed';
        }
        if (isset($this->evidence($business, $brief)['reason'])) {
            return $brief->accepted_at ? 'recheck' : 'waiting';
        }

        return $brief->accepted_at ? 'accepted' : 'review';
    }

    public function page(Customer $business, User $viewer, bool $operator): ?array
    {
        if (! $business->getAttribute('agent_pilot_started_at') || ! $business->agent_invite_only || $business->hasAdvertising()) {
            return null;
        }
        $brief = $this->latest($business);
        if (! $operator && ! $brief) {
            return null;
        }
        $evidence = $brief ? $this->evidence($business, $brief) : [];
        $item = $evidence['item'] ?? null;
        $report = $evidence['report'] ?? null;
        $day = CarbonImmutable::today($business->timezone ?: 'UTC');

        return [
            'currency' => $business->billingCurrency(), 'timezone' => $business->timezone,
            'today' => $day->toDateString(), 'start' => $day->subWeek()->toDateString(), 'end' => $day->subDay()->toDateString(),
            'version' => $brief->version ?? 0, 'details' => $brief ? array_diff_key($brief->details, ['tool' => true, 'grant' => true]) : null,
            'reason' => $evidence['reason'] ?? null, 'accepted' => (bool) ($item && $brief->accepted_at),
            'canAccept' => $item && ! $operator && ! $brief->accepted_at && $brief->reviewer_id === $viewer->id,
            'report' => $item ? [
                'uuid' => $item->uuid, 'revision' => $item->revision, 'title' => $report['title'],
                'summary' => $report['summary'] ?? '', 'finished' => $item->getAttribute('finished_at')->toIso8601String(),
                'metrics' => $report['metrics'] ?? [],
                'pdf' => ($item->period_end || ($item->scan_state['complete'] ?? false))
                    ? route($operator ? 'admin.agents.pdf' : 'agents.pdf', [$business, $item]) : null,
            ] : null,
            'history' => AgentPilotBrief::forCustomer($business)->whereNotNull('accepted_at')->latest('version')->get()
                ->map(fn ($row) => ['version' => $row->version, 'accepted' => $row->accepted_at->toIso8601String(),
                    'reviewer' => $row->details['reviewer'], 'outcome' => $row->details['outcome']] + $row->decision)->values(),
            ...($operator ? [
                'choices' => collect($this->choices($business))->map(fn ($source) => array_intersect_key($source, array_flip(['id', 'label', 'daily', 'currency'])))->values(),
                'reviewers' => $this->reviewers($business)->map(fn ($user) => ['email' => $user->email, 'name' => $user->name])->values(),
            ] : []),
        ];
    }

    private function lock(Customer $business, int $version): array
    {
        $customer = Customer::agentBusinesses()->where('agent_invite_only', true)->whereNotNull('agent_pilot_started_at')
            ->lockForUpdate()->findOrFail($business->id);
        $brief = $this->latest($customer);
        if (($brief->version ?? 0) !== $version) {
            throw ValidationException::withMessages(['version' => 'The brief changed. Reload before continuing.']);
        }

        return [$customer, $brief];
    }

    public function record(Customer $business, User $operator, array $data): void
    {
        DB::transaction(function () use ($business, $operator, $data) {
            [$customer] = $this->lock($business, (int) $data['version']);
            $reviewer = $this->reviewers($customer)->firstWhere('email', $data['reviewer']);
            $choice = $this->choices($customer)[$data['source']] ?? null;
            if (! $reviewer || ! $choice || ! $customer->timezone) {
                throw ValidationException::withMessages(['source' => 'Select a current source and a verified business owner.']);
            }
            if ($choice['daily'] && CarbonImmutable::parse($data['start'])->addDays(6)->toDateString() !== $data['end']) {
                throw ValidationException::withMessages(['end' => 'Choose seven dates for this source, including the start and end.']);
            }

            AgentPilotBrief::create([
                'customer_id' => $customer->id, 'version' => (int) $data['version'] + 1,
                'agent_hire_id' => $choice['hire'], 'scope_version' => $choice['scope'],
                'reviewer_id' => $reviewer->id, 'created_by' => $operator->id,
                'details' => [
                    'outcome' => $data['outcome'], 'source' => $choice['label'], 'tool' => $choice['tool'],
                    'currency' => $choice['currency'], 'timezone' => $customer->timezone, 'grant' => $choice['grant'],
                    'start' => $data['start'], 'end' => $data['end'], 'due' => $data['due'],
                    'reviewer' => $reviewer->name ?: $reviewer->email,
                ],
            ]);
        });
    }

    public function accept(Customer $business, User $owner, array $data): void
    {
        DB::transaction(function () use ($business, $owner, $data) {
            [$customer, $brief] = $this->lock($business, (int) $data['version']);
            $this->tools->requireOwner($owner, $customer);
            abort_unless($brief && $brief->reviewer_id === $owner->id, 404);
            if ($brief->accepted_at && $brief->decision['work'] === $data['work']) {
                return;
            }
            $evidence = $this->evidence($customer, $brief, true);
            $item = $evidence['item'] ?? null;
            if ($brief->accepted_at || ! $item || $item->uuid !== $data['work']) {
                throw ValidationException::withMessages(['work' => 'The report changed. Reload and check the evidence before signing off.']);
            }
            $brief->update([
                'accepted_by' => $owner->id, 'accepted_at' => now(), 'agent_work_item_id' => $item->id,
                'decision' => [
                    'work' => $item->uuid, 'revision' => $item->revision, 'title' => $evidence['report']['title'],
                    'action' => $data['action'], 'assignee' => $data['assignee'], 'due' => $data['due'],
                ],
            ]);
        });
    }
}
