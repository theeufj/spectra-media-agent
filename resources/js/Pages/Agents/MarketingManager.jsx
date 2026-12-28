import { useRef, useState } from 'react';
import { Link, router } from '@inertiajs/react';
import { CalendarDaysIcon, ChevronDownIcon, ChevronRightIcon, PlusIcon } from '@heroicons/react/24/outline';
import { Field, FIELD, SUBMIT } from '@/Components/Forms';

const PANEL = 'min-w-0 rounded-2xl border border-stone-200 bg-white p-5 shadow-sm sm:p-6';
const LINK = 'inline-flex min-h-10 items-center gap-1 text-sm font-semibold text-brand-darker hover:underline disabled:opacity-50';
const STATUS = {
    running: 'Investigating', waiting: 'Waiting', completed: 'Completed', unavailable: 'Unavailable',
    partial: 'Partial results', awaiting_approval: 'Needs approval', waiting_for_data: 'Waiting for data',
    queued: 'Queued', failed: 'Failed', cancelled: 'Cancelled', paused: 'Paused', pending: 'Needs setup',
    stale: 'Outdated', blocked: 'Blocked', not_assigned: 'Not assigned', outside_connection: 'Outside this connection', expired: 'Expired',
};
const STAGE = { proposed: 'Needs review', approved: 'Approved', implemented: 'Done', closed: 'Closed', dismissed: 'Dismissed' };
const OUTCOME = {
    awaiting_data: 'Awaiting results', improved: 'Improved', worsened: 'Worsened', unchanged: 'Unchanged',
    no_improvement: 'Owner reported no improvement', confirmed: 'Owner confirmed improvement',
};

function PlanLink({ plan, formatTime }) {
    if (!plan?.url) return null;
    const description = {
        active: plan.next_at ? 'Next investigation · ' + formatTime(plan.next_at) : 'Weekly investigations are active.',
        paused: 'Paused · Review the plan to resume weekly work.',
        draft: 'Draft · Review the weekly schedule before activating.',
        blocked: 'Needs attention · Check the team and tool access.',
    };
    return <Link href={plan.url} className="mt-4 flex items-center gap-3 rounded-xl border border-stone-200 bg-stone-50 p-4 text-sm hover:border-brand-dark">
        <CalendarDaysIcon aria-hidden="true" className="h-6 w-6 shrink-0 text-brand-darker" />
        <span className="min-w-0 flex-1">
            <span className="block font-semibold">{plan.status ? 'Marketing plan' : 'Create a marketing plan'}</span>
            <span className="mt-0.5 block text-slate-600">{description[plan.status] || 'Set a goal and let the manager assign weekly checks to your agents.'}</span>
        </span>
        <ChevronRightIcon aria-hidden="true" className="h-4 w-4 shrink-0" />
    </Link>;
}

function InvestigationForm({ business, goals, suggestion, onStarted, onConnect }) {
    const [question, setQuestion] = useState(suggestion?.goal);
    const [objective, setObjective] = useState('');
    const [sharedTeam, setSharedTeam] = useState(null);
    const [busy, setBusy] = useState(false);
    const [errors, setErrors] = useState({});
    const request = useRef(null);
    const goal = goals.find((option) => option.key === question) ?? goals[0];
    const scope = JSON.stringify([goal?.key, goal?.team]);
    const share = scope === sharedTeam;
    const ready = goal?.specialists.filter((agent) => agent.available) ?? [];
    const unavailable = goal?.specialists.filter((agent) => !agent.available) ?? [];

    function submit(event) {
        event.preventDefault();
        if (busy || !ready.length) return;
        // Retry the same request after an interrupted response without duplicating work.
        const inputs = { goal: goal.key, team: goal.team, objective: objective.trim(), share_with_ai: share };
        const signature = JSON.stringify(inputs);
        if (request.current?.signature !== signature) request.current = { signature, id: crypto.randomUUID() };
        setBusy(true);
        setErrors({});
        router.post(route('agents.investigations.store', business.uuid), { ...inputs, request_id: request.current.id }, {
            preserveScroll: true,
            onError: setErrors,
            onSuccess: onStarted,
            onFinish: () => setBusy(false),
        });
    }

    if (!goal) return <p className="mt-4 text-sm text-slate-600">No investigations are available for this business yet.</p>;
    return <form onSubmit={submit} className="mt-5 space-y-5">
        <div>
            <label htmlFor="manager-goal" className="text-sm font-medium">What should we investigate?</label>
            <select id="manager-goal" value={goal.key} className={FIELD + ' mt-1.5'} aria-describedby="manager-description" disabled={busy}
                onChange={(event) => { setQuestion(event.target.value); setSharedTeam(null); setErrors({}); }}>
                {goals.map((option) => <option key={option.key} value={option.key}>{option.label}</option>)}
            </select>
            <p id="manager-description" className="mt-2 text-sm leading-6 text-slate-600">{goal.description}</p>
            {goal.key === suggestion?.goal && <p className="mt-2 text-sm font-medium text-brand-darker">Suggested · {suggestion.reason}</p>}
        </div>
        <Field id="manager-objective" label="Private goal note (optional)" placeholder="Increase qualified enquiries by 20% this quarter"
            maxLength={240} disabled={busy} value={objective} onChange={(event) => setObjective(event.target.value)} error={errors.objective} />
        <div className="rounded-xl bg-stone-50 px-4 py-3 text-sm">
            <h3 className="font-semibold">Agents for this investigation · {ready.length}</h3>
            {!!ready.length && <ul className="mt-2 space-y-2">
                {ready.map((agent) => <li key={agent.role} className="grid gap-1 sm:grid-cols-[11rem_1fr] sm:gap-4">
                    <span className="font-medium">{agent.name}</span><span className="text-slate-600">{agent.task}</span>
                </li>)}
            </ul>}
            {!!unavailable.length && <p className="mt-3 border-t border-stone-200 pt-3 text-slate-600">
                Unavailable · {unavailable.map((agent) => agent.name).join(', ')}
            </p>}
            {!ready.length && <p className="mt-2 text-slate-700">Choose another question or check that the required agents are active and connected.</p>}
            {!!unavailable.length && onConnect && <button className={LINK} type="button" onClick={onConnect}>Check tool access</button>}
        </div>
        <label className="flex items-start gap-3 text-sm">
            <input type="checkbox" checked={share} onChange={(event) => setSharedTeam(event.target.checked ? scope : null)} disabled={busy || !ready.length}
                aria-labelledby="share-brief" aria-describedby="share-brief-info" className="mt-1 rounded border-stone-300 text-brand-dark focus:ring-brand-dark" />
            <span>
                <span id="share-brief" className="font-semibold">Share this brief with connected AI apps</span>
                <span id="share-brief-info" className="mt-1 block leading-5 text-slate-600">Only apps with access to all participating agents can read this brief. Only business owners see your note. Tool access stays the same. Starting an investigation here stops sharing the previous brief.</span>
            </span>
        </label>
        {Object.entries(errors).filter(([key]) => key !== 'objective').map(([key, error]) =>
            <p key={key} role="alert" className="text-sm text-red-800">{error}</p>)}
        <div className="flex flex-wrap items-center justify-between gap-3 border-t border-stone-200 pt-4">
            <p className="text-sm text-slate-600">Agents use existing access. Nothing is published.</p>
            <div className="w-full sm:w-auto"><button className={SUBMIT} disabled={busy || !ready.length}>
                {busy ? 'Starting…' : 'Start investigation'}
            </button></div>
        </div>
    </form>;
}

function Sharing({ business, brief }) {
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState('');
    function withdraw() {
        setBusy(true);
        setError('');
        router.delete(route('agents.investigations.sharing.destroy', [business.uuid, brief.uuid]), {
            preserveScroll: true, onFinish: () => setBusy(false),
            onError: () => setError('Could not stop sharing. Refresh and try again.'),
        });
    }
    return <div className="mt-3 flex flex-wrap items-center gap-x-3 text-xs text-slate-600">
        {brief.share_with_ai ? <>Sharing enabled for eligible AI apps
            <button type="button" className={LINK} disabled={busy} onClick={withdraw}>{busy ? 'Stopping…' : 'Stop sharing'}</button>
            {error && <span role="alert" className="text-red-800">{error}</span>}
        </> : 'Brief sharing is off'}
    </div>;
}

function Status({ status }) {
    const colour = status === 'completed' ? 'text-emerald-800' : ['running', 'queued'].includes(status) ? 'text-slate-600' : 'text-amber-800';
    return <span className={'text-xs font-semibold ' + colour}>{STATUS[status] ?? 'Unavailable'}</span>;
}

function Reading({ step }) {
    if (!step.metric) return null;
    return <span className="block">
        {step.metric} · {step.baseline != null ? 'Baseline ' + step.baseline : 'Baseline not recorded'}
        {' · '}{step.current != null ? 'Current ' + step.current : 'Awaiting a comparable reading'}
        {step.change != null && <> · Change {step.change}</>}
    </span>;
}

function WeeklyDecision({ weekly, task, business, uuid, onOpen, formatTime }) {
    const { previous, record } = weekly;
    const [assignee, setAssignee] = useState(record?.assignee || '');
    const [due, setDue] = useState(record?.due || '');
    const [busy, setBusy] = useState(false);
    const [errors, setErrors] = useState({});

    function decide(event) {
        event.preventDefault();
        const choice = event.nativeEvent.submitter?.value;
        if (!choice || busy) return;
        setBusy(true);
        setErrors({});
        router.post(route('agents.investigations.decide', [business.uuid, uuid]), {
            choice, selection: weekly.selection,
            ...(choice === 'decline' ? {} : { assignee: assignee.trim(), due }),
        }, { preserveScroll: true, onError: setErrors, onFinish: () => setBusy(false) });
    }

    return <section aria-label="Weekly decision" className="mt-4 break-words rounded-xl border border-stone-200 bg-stone-50 p-4 text-sm leading-6">
        <div className="flex flex-wrap items-center justify-between gap-x-3">
            <h3 className="font-semibold text-brand-darker">Week of {weekly.week}</h3>
            <p className="text-slate-600">{weekly.coverage}</p>
        </div>
        <h4 className="mt-2 text-lg font-semibold">{weekly.title}</h4>
        <p className="mt-1">{weekly.action}</p>
        <p className="mt-2 text-slate-700">{weekly.evidence} <span className="font-medium">Confidence · {weekly.confidence}</span></p>
        <Reading step={weekly} />
        {weekly.status && <p>{STAGE[weekly.status]}{weekly.outcome && ' · ' + OUTCOME[weekly.outcome]}</p>}
        <div className="flex flex-wrap items-center gap-x-3">
            {task.agent_uuid ? <button className={LINK} type="button" onClick={() => onOpen(task)}>
                {task.status === 'completed' ? 'Source report' : 'Review setup'} · {task.name}
            </button> : task.name}
            {weekly.period || (task.finished_at && formatTime(task.finished_at))}
        </div>
        <div className="mt-1 border-t border-stone-200 py-3 text-slate-700">
            <span className="font-semibold">Previous decision</span>
            {previous.title && <> · {previous.title}</>}
            {previous.outcome && <> · {OUTCOME[previous.outcome]}</>}
            {previous.assignee && <p>{previous.assignee} · Due {previous.due}</p>}
            <Reading step={previous} />
            {previous.reason && <p>{previous.reason}</p>}
        </div>
        {record && <p role="status" className="mb-2 font-medium">
            {{ accept: 'Accepted', defer: 'Deferred', decline: 'Declined' }[record.choice]} · {formatTime(record.at)}
            {record.assignee && <> · {record.assignee} · {record.choice === 'defer' ? 'Revisit' : 'Due'} {record.due}</>}
        </p>}
        {weekly.selection && <form onSubmit={decide} className="border-t border-stone-200 pt-3">
            <div className="grid gap-3 sm:grid-cols-2">
                <Field id="weekly-assignee" label="Assigned to" value={assignee} onChange={(event) => setAssignee(event.target.value)}
                    maxLength={80} required error={errors.assignee} />
                <Field id="weekly-due" label="Due or revisit date" type="date" value={due} min={weekly.today}
                    onChange={(event) => setDue(event.target.value)} required error={errors.due} />
            </div>
            <p className="my-3 text-xs leading-5 text-slate-600">Accept or defer with a name and date. No one is notified. Live changes require separate approval.</p>
            {(errors.selection || errors.decision || errors.choice) && <p role="alert" className="mb-2 text-red-800">{errors.selection || errors.decision || errors.choice}</p>}
            <div className="flex flex-wrap items-center gap-5">
                <div><button className={SUBMIT} disabled={busy} value="accept">Accept</button></div>
                <button className={LINK} disabled={busy} value="defer">Defer</button>
                <button className={LINK} disabled={busy} formNoValidate value="decline">Decline</button>
            </div>
        </form>}
    </section>;
}

function Brief({ brief, business, onOpen, formatTime }) {
    const byRole = Object.fromEntries(brief.tasks.map((task) => [task.role, task]));
    return <>
        <div className="mt-4 break-words">
            <div role="status" className="flex flex-wrap items-center gap-x-3 gap-y-1">
                <Status status={brief.status} />
                <time dateTime={brief.created_at} className="text-xs text-slate-500">{formatTime(brief.created_at)}</time>
            </div>
            <h3 className="mt-2 text-xl font-semibold tracking-tight">{brief.label}</h3>
            {brief.objective && <p className="mt-2 text-sm text-slate-600">{brief.via_mcp ? 'Asked via MCP' : 'Private goal'} · {brief.objective}</p>}
            {!brief.weekly && <p className="mt-3 leading-6">{brief.summary}</p>}
            {brief.via_plan ? <p className="mt-3 text-xs text-slate-600">Scheduled by your marketing plan</p> : brief.via_mcp
                ? <p className="mt-3 text-xs text-slate-600">Only the AI connection that asked can retrieve this investigation. Owners can also see it here.</p>
                : <Sharing key={brief.uuid} business={business} brief={brief} />}
            {brief.owner_review_url && <Link href={brief.owner_review_url}
                className="mt-4 inline-flex min-h-11 items-center gap-2 rounded-lg bg-brand-dark px-4 py-2 text-sm font-semibold text-white shadow-sm hover:bg-brand-darker">
                Review agent follow-ups <ChevronRightIcon className="h-4 w-4" aria-hidden="true" />
            </Link>}
        </div>

        {brief.weekly && <WeeklyDecision key={brief.weekly.selection || 'recorded'} weekly={brief.weekly}
            task={byRole[brief.weekly.role]} business={business} uuid={brief.uuid} onOpen={onOpen} formatTime={formatTime} />}

        <ul aria-label="Specialist checks" className="mt-4 divide-y divide-stone-100 border-y border-stone-200">
            {brief.tasks.map((task) => <li key={task.role} className="flex flex-wrap items-center justify-between gap-x-4 py-2 text-sm">
                <div className="min-w-0 flex-1 basis-52">
                    <span className="font-semibold">{task.name}</span>
                    <p className="text-slate-600">{task.task}</p>
                </div>
                <div className="flex flex-wrap items-center gap-x-3">
                    <Status status={task.status} />
                    {task.finished_at && <time className="text-xs text-slate-600" dateTime={task.finished_at}>{formatTime(task.finished_at)}</time>}
                    {task.reused && <span className="text-xs text-slate-600">Existing work</span>}
                    {task.agent_uuid && <button className={LINK} onClick={() => onOpen(task)}
                        aria-label={(task.status === 'awaiting_approval' ? 'Review request from ' : 'Open ') + task.name}>
                        {task.status === 'awaiting_approval' ? 'Review request' : 'Open'}
                        <ChevronRightIcon className="h-4 w-4" aria-hidden="true" />
                    </button>}
                </div>
            </li>)}
        </ul>

        {!!brief.findings.length && <section className="mt-6">
            <h3 className="text-lg font-semibold">What the agents found</h3>
            {brief.findings.map((finding, i) => <div key={i} className="mt-3 break-words border-l-2 border-brand-primary pl-4 text-sm leading-6">
                <h4 className="font-semibold">{finding.title}</h4>
                <p className="text-slate-700">{finding.detail}</p>
                <div className="mt-1 flex flex-wrap gap-x-4 text-xs text-slate-600">
                    {finding.roles.map((role) => byRole[role]).filter(Boolean).map((task) =>
                        task.agent_uuid && task.work_uuid && task.status === 'completed'
                            ? <button key={task.role} className={LINK} onClick={() => onOpen(task)}>View {task.name} report</button>
                            : <span key={task.role}>{task.name}</span>)}
                </div>
            </div>)}
        </section>}

        {!!brief.priorities.length && <section className="mt-6">
            <h3 className="text-lg font-semibold">Recommended priorities</h3>
            <ol className="mt-2 divide-y divide-stone-200">
                {brief.priorities.map((item, i) => {
                    const task = byRole[item.role];
                    return <li key={i} className="break-words py-3 text-sm">
                        <details className="group" open={!brief.weekly && i === 0}>
                            <summary className="flex cursor-pointer list-none items-center gap-3 [&::-webkit-details-marker]:hidden">
                                <span className="flex-1">
                                    <span className="block text-xs font-semibold text-slate-600">{task?.name} · {item.focused ? 'Your priority' : ['High priority', 'Medium priority', 'Low priority'][item.priority - 1] ?? 'Recommended'}
                                        {item.due_at && <> · Follow up {formatTime(item.due_at)}</>}
                                    </span>
                                    <span className="mt-1 block font-semibold">{i + 1}. {item.title}</span>
                                </span>
                                <ChevronDownIcon aria-hidden="true" className="h-4 w-4 group-open:rotate-180" />
                            </summary>
                            <p className="mt-2 font-medium">{item.action}</p>
                            <p className="mt-1 leading-6 text-slate-700">{item.evidence} {item.impact}</p>
                            <p className="mt-1 text-xs leading-5 text-slate-600">{item.confidence} confidence · Estimated effort {item.effort}
                                {item.status && <> · {STAGE[item.status]}</>}
                                {item.outcome && <> · {OUTCOME[item.outcome]}</>}
                            </p>
                            {task?.agent_uuid && <button className={LINK} onClick={() => onOpen(task)}>Open {task.name} plan</button>}
                        </details>
                    </li>;
                })}
            </ol>
        </section>}
    </>;
}

export default function MarketingManager({ business, manager, selected, onSelect, onOpen, onConnect, onStarted, formatTime }) {
    const { goals, investigations } = manager;
    const [composing, setComposing] = useState(false);
    const brief = investigations.find((item) => item.uuid === selected) || investigations[0];
    const showForm = composing || !brief;
    return <section className={PANEL} aria-label="Marketing Manager">
        <div className="flex flex-wrap items-center justify-between gap-2">
            <h2 className="text-2xl font-semibold tracking-tight">Marketing Manager</h2>
            {brief && <button className={LINK} type="button" onClick={() => setComposing(!composing)}>
                {!composing && <PlusIcon className="h-4 w-4" aria-hidden="true" />}
                {composing ? 'Back to brief' : 'New investigation'}
            </button>}
        </div>
        <PlanLink plan={manager.plan} formatTime={formatTime} />
        {showForm ? <InvestigationForm goals={goals} business={business} suggestion={manager.suggestion} onConnect={onConnect}
            onStarted={() => { setComposing(false); onStarted(); }} /> : <>
            {investigations.length > 1 && <div className="mt-4">
                <label htmlFor="manager-history" className="text-sm font-medium">Recent investigations</label>
                <select id="manager-history" value={brief.uuid} className={FIELD + ' mt-1.5'} onChange={(event) => onSelect(event.target.value)}>
                    {investigations.map((item) => <option value={item.uuid} key={item.uuid}>{item.via_plan ? 'Plan · ' : item.via_mcp ? 'MCP · ' : ''}{item.label} · {formatTime(item.created_at)} · {STATUS[item.status]}</option>)}
                </select>
            </div>}
            <Brief key={brief.uuid} brief={brief} business={business} formatTime={formatTime}
                onOpen={(task) => { onSelect(brief.uuid); onOpen(task); }} />
        </>}
    </section>;
}
