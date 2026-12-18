import { Link, router } from '@inertiajs/react';
import { useRef } from 'react';
import { ArrowPathIcon, ChevronRightIcon, ExclamationTriangleIcon } from '@heroicons/react/24/outline';
import AdminShell from './AdminShell';
import Card from '@/Components/Card';
import MetricCard from '@/Components/MetricCard';

const periods = [[1, '24 hours'], [7, '7 days'], [30, '30 days'], [90, '90 days']];
const views = [['all', 'All runs'], ['issues', 'Needs review'], ['writes', 'Platform changes'], ['outcomes', 'Outcomes'], ['legacy', 'Older summaries']];
const sources = { schedule: 'Scheduled', user: 'User', request: 'Web request', console: 'Console', unknown: 'Unknown source' };
const labels = {
    staged: 'For approval', historical: 'Historical', strength_follow_up: 'Google ad strength follow-up',
    sitelink_policy: 'Landing page verification', strategy_generation: 'Strategy generation',
    search_copy_suggestions: 'Additional ad copy', search_extension_suggestions: 'Text extensions',
    no_op: 'No change', completed: 'Action recorded', attention: 'Needs attention', finished: 'Job ended',
    decision: 'Decision', keyword_themes_researched: 'Keyword research', trial_outcome: 'New keyword performance',
    reach_recovery_verified: 'Delivery recovered', write_intent: 'Proposed change', platform_write: 'Platform readback',
    reach_repair_started: 'Keywords submitted', bounded_expansion_rolled_back: 'Test keywords paused',
    collecting_complete_hours: 'Waiting for complete reporting hours', repair_reach_unverified: 'Reach still unconfirmed',
    model_call: 'AI usage', campaign_lock_busy: 'Another check has the campaign lock',
};
export const label = value => labels[value] || String(value ?? '').replace(/([a-z])([A-Z])/g, '$1 $2').replaceAll('_', ' ').replace(/^./, c => c.toUpperCase());
const fmt = new Intl.DateTimeFormat('en-AU', { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit', second: '2-digit', hour12: false, timeZone: 'Australia/Sydney' });
const time = value => value ? fmt.format(new Date(value.replace(' ', 'T') + 'Z')) : '—';
const chip = 'rounded-full px-2 py-1 text-xs font-medium';
const input = 'min-w-0 w-full rounded-lg border-gray-300 bg-white text-sm focus:border-brand-primary focus:ring-brand-primary';
const rate = (part, total) => total ? Math.round(100 * part / total) + '%' : '—';
const link = 'text-sm font-semibold text-brand-dark hover:underline';
function Status({ status }) {
    const color = ['failed','unverified','rejected','unavailable'].includes(status) ? 'bg-red-50 text-red-800'
        : ['blocked','partial','degraded','attention','pending','needs_review'].includes(status) ? 'bg-amber-50 text-amber-900'
        : ['verified','passed','measured','recovered'].includes(status) ? 'bg-emerald-50 text-emerald-800'
        : 'bg-slate-100 text-slate-700';
    return <span className={chip + ' ' + color}>{label(status)}</span>;
}
export function summary(step) {
    const e = step.evidence || {};
    if (step.event === 'strategy_generation' && step.status === 'historical') return `This draft expired on ${e.until}. Campaign #${e.observed?.campaign_id} is serving. The failed draft remains in history and no longer blocks the account.`;
    if (step.event === 'account_readiness' && e.operation === 'strategy_failures') return `${e.historical} historical failures · ${e.outstanding} still need attention`;
    if (step.event === 'sitelink_policy' && step.status === 'verified') return 'Google confirmed the approved destination. URL expansion is off and sitelinks are excluded.';
    if (step.event === 'extension_review' && e.single_page_verified) return `${e.eligible_callouts} eligible callouts · ${e.eligible_snippets} eligible snippet headers at campaign level. ${e.proposed_callouts} callouts and ${e.proposed_snippets} snippets proposed.`;
    if (step.event === 'strength_review' && e.ad_strength) return `Google rated this ad ${e.ad_strength}. ${e.existing_headlines} headlines and ${e.existing_descriptions} descriptions were live at review. No copy was published.`;
    if (step.event === 'strength_follow_up') return `Google rating at review was ${e.before}. This check found ${e.observed}. ${label(e.reason)}. No change is attributed to the draft.`;
    if (step.event === 'search_copy_suggestions') return e.source === 'approved_description' ? 'These headline options reuse approved sentences. No new draft passed review.' : 'The agent selected additional text from a reviewed draft. The existing ad remains unchanged.';
    if (step.event === 'search_extension_suggestions') return 'These suggestions keep the approved destination. Nothing was published.';
    if (step.event === 'trial_outcome') {
        return step.status === 'measured'
            ? `${e.performance?.impressions ?? '—'} impressions · ${e.performance?.clicks ?? '—'} clicks on test keywords to date`
            : 'Keyword delivery has not been measured yet.';
    }
    if (step.event === 'keyword_themes_researched') return `${e.names?.length || 0} themes considered · ${e.selected?.length || 0} keyword${e.selected?.length === 1 ? '' : 's'} selected for evaluation`;
    if (step.event === 'platform_write') return [label(e.platform), label(e.action), label(e.reason)].filter(Boolean).join(' · ');
    if (step.event === 'model_call') return [e.model, label(e.task_type || e.operation), e.cost != null && 'US$' + e.cost].filter(Boolean).join(' · ');
    if (step.event === 'decision' && e.measurement) return [label(e.blocked_reason || e.delivery_status), e.measurement.impressions != null && e.measurement.impressions + ' impressions', e.measurement.clicks != null && e.measurement.clicks + ' clicks'].filter(Boolean).join(' · ');
    return label(e.blocked_reason || e.reason || e.action || e.error_type || e.agent || e.agent_type);
}
function Facts({ values }) {
    return <dl className="divide-y divide-slate-100 rounded-lg bg-slate-50 px-3 text-xs">
        {Object.entries(values).map(([key, value]) => <div key={key} className="grid grid-cols-[minmax(0,2fr)_minmax(0,3fr)] gap-2 py-2">
            <dt className="break-words text-slate-500">{label(key)}</dt>
            <dd className="whitespace-pre-wrap text-slate-800 [overflow-wrap:anywhere]">{typeof value === 'object' ? JSON.stringify(value, null, 2) : String(value)}</dd>
        </div>)}
    </dl>;
}
function RunDetails({ run, timeline, related, followUps, select, filterTrace }) {
    const writes = timeline.filter(s => s.event === 'platform_write');
    const hasIntent = timeline.some(s => s.event === 'write_intent' || s.event === 'deployment_submission');
    const observed = timeline.some(s => s.event === 'trial_outcome' && s.status === 'measured' || s.event === 'reach_recovery_verified');
    return <Card padding="p-5" className="min-w-0">
        <div className="flex flex-wrap items-center justify-between gap-2">
            <h2 className="text-lg font-bold text-slate-900 [overflow-wrap:anywhere]">{label(run.job)}</h2>
            <Status status={run.status} />
        </div>
        <p className="mt-2 text-sm text-slate-600">{sources[run.origin]}{run.actor_id && ' #' + run.actor_id} · Attempt {run.attempt} · {time(run.started_at)}</p>
        <p className="mt-1 text-xs text-slate-500">{run.campaign_id ? 'Campaign #' + run.campaign_id : run.customer_id ? 'Customer #' + run.customer_id : 'No single campaign'} · {run.finished_at ? 'Ended ' + time(run.finished_at) : 'No finish recorded'}</p>
        <details className="my-3 text-xs text-slate-600">
            <summary className="cursor-pointer font-medium">Trace and queue IDs</summary>
            <div className="mt-2"><Facts values={{ run: run.run_id, trace: run.trace_id, parent: run.parent_run_id || '—', queue: run.queue_id || '—' }} /></div>
        </details>
        { (hasIntent || writes.length > 0) && <div className="mb-5 rounded-lg border border-slate-200 p-3 text-sm text-slate-700">
            <p className="font-semibold">{writes.length ? `${writes.filter(s => s.status === 'verified').length} of ${writes.length} recorded changes verified` : 'No platform readback in this attempt'}</p>
            <p className="mt-1 text-xs">{observed ? 'Delivery evidence is available below.' : 'Business impact is unconfirmed in this attempt. Check later outcomes.'}</p>
        </div> }
        {timeline.length === 0 && <p className="my-5 text-sm text-slate-600">No decision evidence was recorded. The job status alone cannot verify a change.</p>}
        <ol className="ml-1 border-l border-slate-200">
            {timeline.map(step => <li key={step.id} className="relative pb-5 pl-5 last:pb-1">
                <div className="absolute -left-[5px] top-2 h-2.5 w-2.5 rounded-full border-2 border-white bg-slate-500 ring-1 ring-slate-200" />
                <div className="flex flex-wrap items-center gap-2">
                    <h3 className="text-sm font-semibold text-slate-900 [overflow-wrap:anywhere]">{label(step.event)}</h3>
                    <Status status={step.status} />
                </div>
                <p className="mt-1 text-xs text-slate-500">{time(step.created_at)}{step.campaign_id && ' · Campaign #' + step.campaign_id}</p>
                {summary(step) && <p className="mt-2 text-sm text-slate-700 [overflow-wrap:anywhere]">{summary(step)}</p>}
                {step.suggestions && <div className="mt-3 space-y-2 rounded-lg border border-slate-200 bg-slate-50 p-3 text-sm">
                    {Object.entries(step.suggestions).map(([group, items]) => <div key={group}>
                        <h4 className="text-xs font-semibold text-slate-600">{label(group)}</h4>
                        <ul className="mt-1 list-disc space-y-1 pl-4 text-slate-800 [overflow-wrap:anywhere]">
                            {items.map((text, i) => <li key={i}>{text}</li>)}
                        </ul>
                    </div>)}
                </div>}
                {step.evidence.review_run && <button className={link + ' mt-2'} onClick={() => select(step.evidence.review_run)}>Open original review</button>}
                {Object.keys(step.evidence).length > 0 && <details className="mt-2">
                    <summary className="mb-2 cursor-pointer text-xs font-medium text-brand-dark">View evidence</summary>
                    <Facts values={step.evidence} />
                </details>}
            </li>)}
        </ol>
        {followUps.length > 0 && <section className="mt-5 border-t border-slate-200 pt-4">
            <h3 className="font-semibold">Same keyword test</h3>
            <p className="mt-1 text-xs text-slate-600">The latest 24 checks show cumulative totals. Google reporting can lag.</p>
            {followUps.map((step,i) => <button key={step.run_id + i} className="mt-2 block text-left text-sm text-brand-dark hover:underline" onClick={() => select(step.run_id)}>
                {time(step.created_at)} · {step.status === 'measured' ? step.impressions + ' impressions · ' + step.clicks + ' clicks' : label(step.event) + ' · ' + label(step.status)}
            </button>)}
        </section>}
        {related.length > 0 && <section className="mt-5 border-t border-slate-200 pt-4">
            <div className="flex flex-wrap justify-between gap-2"><h3 className="font-semibold">Related attempts</h3><button onClick={filterTrace} className={link}>Show full trace</button></div>
            {related.slice(0, 5).map(item => <button className="mt-2 block text-left text-sm text-slate-700 hover:underline" key={item.run_id} onClick={() => select(item.run_id)}>{time(item.started_at)} · {label(item.job)} {item.campaign_id && ' #' + item.campaign_id} · {label(item.status)}</button>)}
        </section>}
    </Card>;
}

export default function AgentObservatory({ filters, metrics, jobs, runs, focus, related, timeline, more, period, followUps = [] }) {
    const panel = useRef(null);
    const { writes, statuses, trials, incidents, ai } = metrics;
    const page = Number(filters.page || 1);
    const flagged = ['failed', 'partial', 'attention'].reduce((n, status) => n + Number(statuses[status] || 0), 0);
    const legacy = filters.view === 'legacy';
    const navigate = (changes, options = {}) => {
        const params = { ...filters, run: null, page: null, ...changes };
        router.get(route('admin.agent-observatory'), Object.fromEntries(Object.entries(params).filter(([,v]) => v != null && v !== '')), { preserveScroll: true, ...options });
    };
    const select = id => navigate({ run: id, page }, { preserveState: true, onSuccess: () => { if (window.innerWidth < 1280) panel.current?.scrollIntoView({block: 'start'}); } });
    const focusTrace = () => navigate({ trace_id: focus.trace_id, run: focus.run_id, job: null, origin: null, campaign_id: null, days: 90, view: 'all' });
    return <AdminShell title="Agent Observatory">
        <div className="mx-auto max-w-[1540px] space-y-5">
            <div className="flex flex-wrap items-center justify-between gap-3">
                <div>
                    <h1 className="text-2xl font-bold text-slate-900">Agent Observatory</h1>
                    <p className="mt-1 text-sm text-slate-600">Sydney time · {filters.campaign_id ? 'Campaign #' + filters.campaign_id : 'All campaigns'} · Updated {new Date(period.until).toLocaleTimeString('en-AU', { timeZone: 'Australia/Sydney' })}</p>
                </div>
                <div className="flex flex-wrap items-center gap-3">
                    <Link href={route('admin.automation-health')} className={link}>Automation health</Link>
                    <button onClick={() => router.reload()} className="rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm font-semibold text-gray-700 hover:bg-gray-50"><ArrowPathIcon className="mr-2 inline h-4 w-4"/>Refresh</button>
                </div>
            </div>
            <div className="flex flex-wrap items-end justify-between gap-3">
                <div className="inline-flex flex-wrap rounded-lg border border-slate-200 bg-white p-1">
                    {periods.map(([d,title]) => <button key={d} aria-pressed={filters.days===d} onClick={() => navigate({days:d})} className={'rounded-md px-3 py-2 text-sm font-medium ' + (filters.days===d ? 'bg-slate-900 text-white' : 'text-slate-600 hover:bg-slate-100')}>{title}</button>)}
                </div>
                <form key={filters.campaign_id || 'all'} className="flex min-w-0 gap-2" onSubmit={e => { e.preventDefault(); navigate({ campaign_id:e.currentTarget.elements.campaign.value, trace_id:null,job:null }); }}>
                    <input type="number" min="1" max="2147483647" name="campaign" aria-label="Campaign ID" placeholder="Campaign ID" defaultValue={filters.campaign_id || ''} className={input + ' max-w-40'} />
                    <button type="submit" className="rounded-lg bg-brand-primary px-4 py-2 text-sm font-semibold text-white">Apply</button>
                    {filters.campaign_id && <button type="button" className={link} onClick={() => navigate({ campaign_id:null,job:null })}>Clear</button>}
                </form>
            </div>
            {metrics.coverage?.started_during_window && <p className="border-l-2 border-slate-400 pl-3 text-sm text-slate-600">Partial coverage. The first available trace is from {time(metrics.coverage.first_recorded_at)} Sydney time. Earlier runs may have summaries only.</p>}
            <div className="grid grid-cols-2 gap-3 xl:grid-cols-4">
                <MetricCard variant="compact" title="Traced attempts" value={metrics.runs.toLocaleString()} subtitle={`${flagged} flagged · ${metrics.without_steps} without steps`} />
                <MetricCard variant="compact" title="Verified changes" value={writes.recorded ? writes.verified + ' / ' + writes.recorded : '—'} subtitle={`${writes.scheduled_verified} scheduled · ${writes.unverified} unconfirmed · ${writes.rejected} rejected`} />
                <MetricCard variant="compact" title="Keyword test clicks" value={trials.clicks_to_date ?? '—'} subtitle={trials.measured ? `To date across ${trials.measured} measured tests` : 'No measured test in this period'} />
                <MetricCard variant="compact" title="Open incidents" value={incidents.active_in_window - incidents.resolved} subtitle={`${incidents.overdue} overdue · ${incidents.resolved} resolved in period`} />
            </div>
            {metrics.open.length>0 && <details className="rounded-lg border border-amber-200 bg-amber-50 p-4 text-sm text-amber-950">
                <summary className="cursor-pointer font-medium"><ExclamationTriangleIcon className="mx-1 inline h-5 w-5"/> Review outstanding issues</summary>
                {metrics.open.map((row,i) => <div key={i} className="mt-2">{label(row.job)} {row.campaign_id && '#' + row.campaign_id} · {label(row.reason)} · Since {time(row.first_seen_at)}</div>)}
            </details>}
            <details className="text-sm text-slate-600">
                <summary className="cursor-pointer font-medium">Agent performance and AI cost</summary>
                <p className="my-3">{ai.usd == null ? 'No recorded spend' : 'US$' + ai.usd} across {ai.calls} recorded calls · {ai.linked} linked to runs · {ai.scoped} linked to campaigns · {metrics.recoveries} confirmed Search recoveries · {metrics.rollbacks} rollbacks</p>
                <dl className="mb-4 grid grid-cols-2 gap-4 rounded-xl border border-gray-200 bg-white p-4 xl:grid-cols-4">
                    {[
                        ['Verified share of recorded changes', rate(writes.verified, writes.recorded)],
                        ['Scheduled share of verified changes', rate(writes.scheduled_verified, writes.verified)],
                        ['Tests with clicks', rate(trials.with_clicks, trials.measured)],
                        ['Incidents closed', rate(incidents.resolved, incidents.active_in_window)],
                        ['Mean time to escalation', incidents.mean_seconds_to_escalation != null ? Math.round(incidents.mean_seconds_to_escalation / 60) + ' min' : '—'],
                        ['Missing finish after 1 hour', metrics.coverage?.missing_finish ?? '—'],
                        ['AI cost per linked customer', ai.mean_usd_per_attributed_customer != null ? 'US$' + ai.mean_usd_per_attributed_customer : '—'],
                        ['AI calls without a linked run', ai.calls - ai.linked],
                    ].map(([name,value]) => <div key={name} className="min-w-0"><dt className="text-xs text-slate-500">{name}</dt><dd className="mt-1 break-words text-base font-bold text-slate-900">{value}</dd></div>)}
                </dl>
                <div className="overflow-auto"><table className="w-full text-left text-sm"><thead><tr><th>Job</th><th>Attempts</th><th>Flagged</th><th>No change</th></tr></thead><tbody>
                    {metrics.by_agent.map(row => <tr key={row.job} className="border-t border-slate-200"><td className="py-1.5 pr-2"><button className={link + ' text-left'} onClick={() => navigate({ job:row.job, view:'all', trace_id:null, origin:null })}>{label(row.job)}</button></td><td>{row.runs}</td><td>{row.flagged}</td><td>{row.no_op}</td></tr>)}
                </tbody></table></div>
            </details>
            <section className="space-y-3">
                <div className="flex flex-wrap gap-1 border-b border-slate-200">
                    {views.map(([v,t]) => <button key={v} aria-pressed={filters.view===v} onClick={() => navigate({view:v, job:null, trace_id:null, origin:null})} className={'border-b-2 px-3 py-2.5 text-sm font-semibold ' + (filters.view===v ? 'border-brand-primary text-brand-dark' : 'border-transparent text-gray-600 hover:text-gray-900')}>{t}</button>)}
                </div>
                <div className="flex flex-wrap items-center gap-2">
                    <select aria-label="Job" className={input + ' sm:max-w-80'} value={filters.job || ''} onChange={e => navigate({job:e.target.value})}><option value="">All jobs</option>{jobs.map(j => <option key={j} value={j}>{label(j)}</option>)}</select>
                    {!legacy && <select aria-label="Origin" className={input + ' sm:max-w-48'} value={filters.origin || ''} onChange={e => navigate({origin:e.target.value,job:null})}><option value="">All origins</option>{Object.entries(sources).map(([s,t]) => <option key={s} value={s}>{t}</option>)}</select>}
                    <button className={link} onClick={() => navigate({view:'all',trace_id:null,job:null,origin:null})}>{filters.trace_id ? 'Exit trace' : 'Reset list'}</button>
                </div>
                {legacy && <p className="text-sm text-gray-600">Historical summaries lack linked receipts. The metrics above only cover traced attempts.</p>}
                <div className={'grid items-start gap-4 ' + (focus ? 'xl:grid-cols-[minmax(0,4fr)_minmax(0,6fr)]' : '')}>
                    <div className="min-w-0">
                        <Card padding={false} className="divide-y divide-slate-100 overflow-hidden">
                            {runs.length===0 && <div className="p-6 text-sm text-slate-600">No matching runs in this period. { !legacy && <button className={link} onClick={() => navigate({view:'legacy',origin:null,job:null,trace_id:null})}>See older summaries</button>}</div>}
                            {runs.map(r => <button key={r.run_id || r.id} disabled={legacy} onClick={() => select(r.run_id)} aria-pressed={!legacy && focus?.run_id===r.run_id} className={'block w-full border-l-4 p-4 text-left ' + (!legacy && focus?.run_id===r.run_id ? 'border-brand-primary bg-orange-50/60' : 'border-transparent enabled:hover:bg-slate-50')}>
                                <div className="flex items-center justify-between gap-2 text-xs text-slate-500"><span>{time(r.started_at)}</span><Status status={r.status}/></div>
                                <div className="my-1 flex items-center justify-between gap-2 text-sm font-semibold text-slate-900 [overflow-wrap:anywhere]">{label(r.job)}{!legacy && <ChevronRightIcon className="h-4 w-4 shrink-0" />}</div>
                                <p className="text-xs text-slate-600">{legacy ? 'Summary only' : sources[r.origin]}{r.campaign_id && ' · Campaign #' + r.campaign_id} · {legacy ? r.errors + ' errors' : r.step_count + ' steps'}</p>
                                {r.reason && <p className="mt-2 text-xs text-slate-600 [overflow-wrap:anywhere]">{label(r.reason)}</p>}
                            </button>)}
                        </Card>
                        <div className="mt-3 flex justify-between text-sm"><button className={link + ' disabled:text-gray-400'} disabled={page<=1} onClick={() => navigate({page:page-1})}>Previous</button>Page {page}<button className={link + ' disabled:text-gray-400'} disabled={!more} onClick={() => navigate({page:page+1})}>Next</button></div>
                    </div>
                    {focus && <div className="min-w-0 scroll-mt-4 xl:sticky xl:top-4 xl:max-h-[95vh] xl:overflow-auto" ref={panel}><RunDetails key={focus.run_id} run={focus} timeline={timeline} related={related} followUps={followUps} select={select} filterTrace={focusTrace}/></div>}
                </div>
            </section>
        </div>
    </AdminShell>;
}
