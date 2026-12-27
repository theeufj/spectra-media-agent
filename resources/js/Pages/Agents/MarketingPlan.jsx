import { useState } from 'react';
import { Head, Link, router, usePoll } from '@inertiajs/react';
import { ArrowLeftIcon, CalendarDaysIcon, ChevronDownIcon, PencilSquareIcon } from '@heroicons/react/24/outline';
import AgentLayout from '@/Layouts/AgentLayout';
import PlanEditor, { channels, hourLabel, weekdays } from '@/Components/Agents/PlanEditor';
import { PermissionReview, restrictPermissions } from '@/Components/Agents/PlanPermissions';
import { BUTTON, Errors, LINK } from '@/Components/CreativeStudio/StudioControls';
import { dayLabel, PRIMARY } from '@/Components/ContentStudio/Controls';

const PANEL = 'min-w-0 space-y-4 rounded-2xl border border-stone-200 bg-white p-5 shadow-sm sm:p-6';
const HEADING = 'text-xl font-semibold tracking-tight';
const STATES = {
    active: 'Active', draft: 'Draft', blocked: 'Needs attention', paused: 'Paused', archived: 'Archived',
    completed: 'Completed', partial: 'Partial results', unavailable: 'Unavailable', waiting: 'Waiting', running: 'Investigating',
    proposed: 'Needs review', awaiting_approval: 'Needs approval', approved: 'Approved', implemented: 'Done',
    closed: 'Closed', dismissed: 'Dismissed', awaiting_data: 'Awaiting results', improved: 'Improved', worsened: 'Worsened',
    unchanged: 'Unchanged', confirmed: 'Owner confirmed improvement', no_improvement: 'Owner reported no improvement',
    drafted: 'Draft ready', needs_copy: 'Needs fresh copy', needs_agent: 'Check assignment',
    brand_review: 'Review copy against your brand rules. No draft saved.',
};
const FOLLOW_UP = {
    completed: 'Check complete', needs_input: 'Needs your input', failed: 'Failed', expired: 'Expired',
    queued: 'Queued', running: 'In progress', cancelled: 'Cancelled',
};
const BUDGET = {
    checking: 'Checking average daily budget', within_limit: 'Average daily budget within limit', already_paused: 'Already paused',
    queued: 'Pause queued', running: 'Pausing campaign', succeeded: 'Campaign paused', cancelled: 'Pause cancelled',
    blocked: 'Check blocked. Review the campaign and access.', expired: 'Check expired. Review the campaign.',
    unconfirmed: 'Pause unconfirmed. Check the campaign in Google Ads before taking further action.',
    confirmed_applied: 'Operator verified the campaign pause', confirmed_absent: 'Operator verified no change',
};
const when = (value, zone) => new Date(value).toLocaleString('en-AU', { dateStyle: 'medium', timeStyle: 'short', timeZone: zone });
const date = day => dayLabel(day, { day: 'numeric', month: 'short', year: 'numeric' });

function Updates({ interval }) {
    usePoll(interval, { only: ['plan'] });
    return null;
}

const pendingDraft = run => run.review_url && run.content_results === null;

function Schedule({ plan, agents }) {
    const names = Object.fromEntries(agents.map(agent => [agent.role, agent.name]));
    const events = [...plan.calendar, ...plan.settings.promotions].sort((a, b) => a.date.localeCompare(b.date));
    return <section className={PANEL}>
        <h2 className={HEADING}>Plan calendar</h2>
        <p className="text-slate-600">The manager starts each period with your whole team and can prioritise a worsening result in a later week.</p>
        <ol className="divide-y divide-stone-200">
            {events.map((row, i) => <li key={i + row.date} className="grid gap-1 py-3 sm:grid-cols-[7rem_1fr] sm:gap-3">
                <time dateTime={row.date} className="font-medium tabular-nums text-slate-600">{date(row.date)}</time>
                {row.title ? <p className="font-semibold text-brand-darker">Promotion · {row.title}</p> :
                    <details className="group min-w-0" open={row === plan.calendar[0]}>
                        <summary className="flex cursor-pointer list-none items-start justify-between gap-3 font-semibold [&::-webkit-details-marker]:hidden">
                            {row.label} <ChevronDownIcon aria-hidden="true" className="mt-0.5 h-4 w-4 shrink-0 group-open:rotate-180" />
                        </summary>
                        <p className="mt-2 leading-6 text-slate-700">{row.focus}</p>
                        <p className="mt-2 text-xs leading-5 text-slate-600">{row.roles.map(role => names[role]).join(' · ')}</p>
                    </details>}
            </li>)}
        </ol>
    </section>;
}

function ReviewQueue({ plan, timezone }) {
    return <section className={PANEL}>
        <div className="flex flex-wrap items-center justify-between gap-2">
            <h2 className={HEADING}>Review queue</h2>
            {!!plan.summary.awaiting && <span className="rounded-full bg-amber-50 px-3 py-1 text-xs font-semibold text-amber-900">
                {plan.summary.awaiting} awaiting approval
            </span>}
        </div>
        {plan.queue.length ? <ol className="divide-y divide-stone-200">
            {plan.queue.map((item, i) => <li key={i} className="flex flex-wrap items-center justify-between gap-3 py-3">
                <div className="min-w-0 flex-1 basis-52">
                    <p className="text-xs font-semibold text-slate-600">{item.agent} · {FOLLOW_UP[item.status] ?? STATES[item.status]}
                        {item.automatic && ' · Automatic follow-up'}</p>
                    <h3 className="mt-1 font-semibold">{item.title}</h3>
                    {item.reason && <p className="mt-1 text-amber-900">{item.reason}</p>}
                    {item.outcome && <p className={'mt-1 ' + (item.outcome === 'worsened' ? 'font-medium text-amber-900' : 'text-slate-700')}>{STATES[item.outcome]}</p>}
                    {item.metric && item.baseline != null && item.current != null &&
                        <p className="mt-1 text-slate-700">{item.metric} · {item.baseline} → {item.current}</p>}
                    {item.due_at && <time className="mt-1 block text-xs text-slate-600" dateTime={item.due_at}>Due {when(item.due_at, timezone)}</time>}
                </div>
                {item.review_url && <Link href={item.review_url} className={LINK} aria-label={'Review ' + item.title}>Review</Link>}
            </li>)}
        </ol> : <p className="text-slate-600">No decisions waiting. Agent requests and recommended follow-ups will appear here.</p>}
    </section>;
}

function History({ plan }) {
    return <section className={PANEL}>
        <h2 className={HEADING}>Recent investigations</h2>
        <p className="text-slate-600">{plan.summary.completed} completed · {plan.summary.attention} {plan.summary.attention === 1 ? 'needs' : 'need'} attention</p>
        <ol className="divide-y divide-stone-200">
            {plan.runs.map(run => <li key={run.uuid} className="space-y-1.5 py-3">
                <div className="flex flex-wrap items-center justify-between gap-2 text-xs font-medium text-slate-600">
                    <time dateTime={run.date}>{date(run.date)}</time><span>{STATES[run.status]}</span>
                </div>
                <h3 className="font-semibold">{run.label}</h3>
                {run.reason && <p className="text-slate-700">{run.reason}</p>}
                <p className="text-slate-600">{run.completed} of {run.total} reports complete · {run.priorities} {run.priorities === 1 ? 'priority' : 'priorities'}</p>
                {run.incomplete > 0 && <p className="text-amber-900">Missing or incomplete data in {run.incomplete} {run.incomplete === 1 ? 'report' : 'reports'}. Check the sources before acting.</p>}
                {run.outdated > 0 && <p className="text-slate-600">{run.outdated} {run.outdated === 1 ? 'report is' : 'reports are'} no longer current. Only current reports count towards this review.</p>}
                {run.automation && <p className={run.automation.status === 'expired' ? 'text-amber-900' : 'text-slate-700'}>
                    {run.automation.status === 'waiting' ? 'Waiting to assign automatic follow-ups'
                        : run.automation.status === 'expired' ? 'Automatic follow-ups expired. Review this investigation.'
                            : 'Automatic follow-ups · ' + run.automation.assigned + ' assigned · ' + run.automation.review + ' left for review'}
                </p>}
                {run.budget_result && <p className={['unconfirmed', 'blocked', 'expired'].includes(run.budget_result) ? 'font-medium text-amber-900' : 'text-slate-700'}>
                    Google Ads · {BUDGET[run.budget_result] ?? 'Review campaign status'}
                </p>}
                {pendingDraft(run) && <p className="text-slate-600">Waiting for the private draft check</p>}
                {Object.entries(run.content_results ?? {}).map(([key, result]) =>
                    <p key={key} className={result === 'brand_review' ? 'font-medium text-amber-900' : 'text-slate-600'}>{channels[key]} · {STATES[result]}</p>)}
                {run.review_url && <Link href={run.review_url} className={LINK + ' inline-flex min-h-10 items-center'}>Review follow-ups</Link>}
            </li>)}
        </ol>
    </section>;
}

function Overview({ plan, planUrl, business, agents, goals, budgetTarget, contentUrl, executionUrl, edit }) {
    const [busy, setBusy] = useState(false);
    const [errors, setErrors] = useState({});
    const [runSlot, setRunSlot] = useState(null);
    const [approvals, setApprovals] = useState({});
    const { status, next_at, settings, can_edit, revision } = plan;
    const active = status === 'active';
    const selected = agents.filter(agent => agent.ref && settings.team.includes(agent.ref));
    const actions = settings.automation?.actions ?? [];
    const pause = settings.budget_guard?.ref;
    const current = restrictPermissions({ actions, budget_target: pause }, selected, budgetTarget);
    const changed = plan.access_changed || selected.length !== settings.team.length || selected.some(agent => !agent.available)
        || current.actions.length !== actions.length || (pause && current.budget_target !== pause);
    const reviewing = !changed && can_edit && ['paused', 'draft'].includes(status);
    const authorised = (!actions.length || approvals.approve_automatic) && (!pause || approvals.approve_pause);
    const early = active && !changed && can_edit && plan.can_run && next_at;
    const confirming = early && runSlot === next_at;
    const time = next_at && when(next_at, business.timezone);
    const running = plan.queue.some(item => ['queued', 'running'].includes(item.status))
        || plan.runs.some(run => run.status === 'running' || ['checking', 'queued', 'running'].includes(run.budget_result));
    const interval = running ? 10000 : plan.runs.some(run => run.status === 'waiting' || pendingDraft(run)
        || (run.review_url && run.automation?.status === 'waiting')) ? 60000 : null;
    function decide(action) {
        if (busy || !can_edit || (action === 'activate' && (!reviewing || !authorised))) return;
        setBusy(true);
        setErrors({});
        router.post(planUrl + '/' + action, { revision, ...(action === 'run' ? { next_at: runSlot } : {}),
            ...(action === 'activate' ? approvals : {}) }, {
            onError: setErrors, onFinish: () => { setBusy(false); setRunSlot(null); },
        });
    }
    return <div className="space-y-5 text-sm">
        {active && !busy && !confirming && interval && <Updates key={interval} interval={interval} />}
        <section className={PANEL}>
            <div className="flex flex-wrap items-center gap-3">
                <span className={'rounded-full px-3 py-1 text-xs font-semibold ' + (active ? 'bg-emerald-50 text-emerald-800' : 'bg-amber-50 text-amber-900')}>
                    {STATES[status]}
                </span>
                <span className="text-slate-600">{settings.period === 'quarterly' ? 'Quarterly' : 'Monthly'} · Every {weekdays[settings.weekday - 1]} at {hourLabel(settings.hour)} · {business.timezone}</span>
                {can_edit && <button className={LINK + ' inline-flex min-h-10 items-center gap-1 sm:ml-auto'} disabled={busy} onClick={edit}>
                    <PencilSquareIcon aria-hidden="true" className="h-4 w-4" /> Edit plan
                </button>}
            </div>
            <h2 className="text-2xl font-semibold tracking-tight">{settings.objective}</h2>
            {plan.runs.some(run => run.budget_result === 'unconfirmed') && <p role="alert" className="rounded-xl bg-amber-50 p-4 font-medium text-amber-900">
                An automatic pause needs verification. Check the campaign in Google Ads before taking further action.
            </p>}
            <div className="space-y-1 text-slate-700">
                <p><strong>Focus</strong> · {goals.find(goal => goal.key === settings.goal)?.label}</p>
                {settings.offer && <p><strong>Offer</strong> · {settings.offer}</p>}
                {settings.budget != null && <p><strong>Monthly budget</strong> · {business.currency} {settings.budget}</p>}
                {settings.margin_percent != null && <p><strong>Margin</strong> · {settings.margin_percent}%</p>}
                {!!settings.channels.length && <p><strong>Private drafts</strong> · {settings.channels.map(key => channels[key]).join(', ')}</p>}
            </div>
            {!!plan.insights?.length && <ul className="list-disc space-y-1 rounded-xl bg-stone-50 py-3 pl-8 pr-4 leading-6 text-slate-700">
                {plan.insights.map((line, i) => <li key={i}>{line}</li>)}
            </ul>}
            <details open={reviewing}>
                <summary className="cursor-pointer font-semibold">Agents in this plan · {selected.length}</summary>
                <ul className="mt-3 grid gap-3 sm:grid-cols-2">
                    {selected.map(agent => <li key={agent.role}>
                        <p className="font-semibold">{agent.name} <span className="font-normal text-slate-600">· {agent.mode === 'automatic' ? 'Automatic' : 'Needs approval'}</span></p>
                        <p className="mt-0.5 text-slate-600">{agent.task}</p>
                    </li>)}
                </ul>
            </details>
            <PermissionReview settings={settings} members={selected} reviewing={reviewing} busy={busy}
                approvals={approvals} setApprovals={setApprovals} />
            {(plan.reason || changed) && <p className="rounded-lg bg-amber-50 p-3 text-amber-900" role="alert">
                {plan.reason || 'Assignments or access changed. Edit the plan and review your permissions again.'}
            </p>}
            <Errors errors={errors} />
            {!can_edit ? <p className="text-slate-600">Only the owner who created this plan can change the schedule.</p> :
                reviewing ? <div className="flex flex-wrap items-center justify-between gap-4 border-t border-stone-200 pt-4">
                    <p className="min-w-0 flex-1 basis-80 leading-6">Weekly checks repeat until paused. Normal generation costs may apply.
                        Connected AI apps can still read reports you already allow. The plan stays private.
                        Agents need separate approval to publish, spend or make {pause ? 'other ' : ''}live changes.</p>
                    <button disabled={busy || !authorised} onClick={() => decide('activate')} className={PRIMARY}>{status === 'draft' ? 'Activate plan' : 'Resume plan'}</button>
                </div> : active && <div className="flex flex-wrap items-center gap-3 border-t border-stone-200 pt-4">
                    {confirming ? <>
                        <p className="mr-auto min-w-0 flex-1 basis-72">Run the check for {time} now? This uses that week’s slot. Normal generation costs may apply.
                            {pause && ' The campaign pause rule also applies to this check.'}</p>
                        <button className={BUTTON} disabled={busy} onClick={() => setRunSlot(null)}>Cancel</button>
                        <button className={PRIMARY} disabled={busy} onClick={() => decide('run')}>Confirm early run</button>
                    </> : <>
                        <div className="mr-auto">
                            <p className="flex items-center gap-2 font-medium">
                                <CalendarDaysIcon aria-hidden="true" className="h-5 w-5 shrink-0 text-brand-darker" />
                                {next_at ? 'Next investigation · ' + time : 'Weekly investigations active'}
                            </p>
                            <p className="mt-1 text-xs text-slate-600">Pausing cancels outstanding checks started by this plan.
                                {pause && ' A campaign change already in progress may finish. Paused campaigns stay paused.'}</p>
                        </div>
                        <button className={BUTTON} disabled={busy} onClick={() => decide('pause')}>Pause plan</button>
                        {early && <button className={PRIMARY} disabled={busy} onClick={() => setRunSlot(next_at)}>Run next check now</button>}
                    </>}
                </div>}
        </section>
        <div className="grid items-start gap-5 lg:grid-cols-[1.15fr_1fr]">
            <div className="min-w-0 space-y-5">
                <Schedule plan={plan} agents={agents} />
                <div className="flex flex-wrap gap-2">
                    {contentUrl && <Link className={BUTTON} href={contentUrl}>Content Studio</Link>}
                    {executionUrl && <Link className={BUTTON} href={executionUrl}>Live actions</Link>}
                </div>
            </div>
            <div className={'min-w-0 space-y-5 ' + (plan.queue.length ? 'max-lg:order-first' : '')}>
                <ReviewQueue plan={plan} timezone={business.timezone} />
                {!!plan.runs.length && <History plan={plan} />}
            </div>
        </div>
    </div>;
}

function Plan(props) {
    const [editing, setEditing] = useState(false);
    const { plan, business, workspaceUrl, otherOwner, replacementRevision } = props;
    const managedElsewhere = !plan && otherOwner && replacementRevision == null;
    const showEditor = !plan ? !managedElsewhere : editing && plan.can_edit;
    return <div className="w-full min-w-0 break-words">
        <header className={'mb-6 ' + (showEditor ? 'mx-auto max-w-3xl' : '')}>
            <Link href={workspaceUrl} className={LINK + ' inline-flex items-center gap-2'}>
                <ArrowLeftIcon aria-hidden="true" className="h-4 w-4 shrink-0" /> {business.name}
            </Link>
            <h1 className="mt-4 text-3xl font-semibold tracking-tight sm:text-4xl">{showEditor ? (plan ? 'Edit marketing plan' : 'Create a marketing plan') : 'Marketing plan'}</h1>
            {managedElsewhere && <p className="mt-2 leading-6 text-slate-600">Another owner manages this business’s marketing plan. Ask them to review or change the schedule.</p>}
            {!plan && replacementRevision != null && <p role="alert" className="mt-4 rounded-lg bg-amber-50 p-3 text-sm text-amber-900">
                Saving a draft replaces the previous owner’s plan. Review and activate your new plan to start weekly checks.
            </p>}
            {showEditor && <p className="mt-2 leading-6 text-slate-600">Set a goal and review the weekly schedule before the Marketing Manager assigns any work.</p>}
        </header>
        {showEditor ? <PlanEditor {...props} onClose={() => setEditing(false)} /> : plan && <Overview {...props} edit={() => setEditing(true)} />}
    </div>;
}

export default function MarketingPlan(props) {
    return <AgentLayout businessUuid={props.business.uuid}>
        <Head title={'Marketing plan · ' + props.business.name} />
        <Plan key={props.business.uuid + ':' + (props.plan?.revision ?? props.replacementRevision ?? 0)} {...props} />
    </AgentLayout>;
}
