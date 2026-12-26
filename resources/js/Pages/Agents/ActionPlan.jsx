import { ChevronDownIcon } from '@heroicons/react/24/outline';

const STATES = {
    proposed: 'Needs review', approved: 'Approved', implemented: 'Done', dismissed: 'Dismissed', closed: 'Closed',
};
const DECISIONS = {
    approve: 'Approve step', dismiss: 'Dismiss', implement: 'Mark done', confirm: 'Confirm improvement',
    no_improvement: 'No improvement', reopen: 'Reopen', focus: 'Make priority', unfocus: 'Clear priority',
};
const OUTCOMES = {
    awaiting_data: 'Waiting for a comparable reading', improved: 'Improved', worsened: 'Worsened', unchanged: 'Unchanged',
    confirmed: 'Owner confirmed improvement', no_improvement: 'Owner reported no improvement',
};
const PRIORITIES = { 1: 'High priority', 2: 'Medium priority', 3: 'Low priority' };
const open = (item) => !['dismissed', 'closed'].includes(item.status);
const overdue = (item) => item.due_at && Date.parse(item.due_at) < Date.now();

export function PlanSummary({ plan }) {
    if (!plan?.actions?.length || plan.stale) return null;
    const steps = plan.actions.filter(open);
    const late = steps.filter(overdue).length;
    if (!steps.length) return null;
    return <span className={'block text-xs font-semibold ' + (late ? 'text-amber-800' : 'text-brand-darker')}>
        {late ? late + ' overdue' : steps.length + (steps.length === 1 ? ' open step' : ' open steps')}
    </span>;
}

function Result({ item }) {
    if (!item.metric && !item.outcome && item.status !== 'implemented') return null;
    const outcome = item.manual && item.outcome === 'awaiting_data' ? 'Awaiting owner assessment' : OUTCOMES[item.outcome];
    return <div className="mt-3 rounded-lg bg-stone-50 px-3 py-2 text-sm">
        {item.metric && <p className="tabular-nums">
            <span className="font-semibold">{item.metric}</span>
            {item.baseline != null && <span> · Baseline {item.baseline}</span>}
            {item.current != null && <span> · Latest {item.current}</span>}
        </p>}
        {outcome && <p>{outcome}</p>}
        {item.status === 'implemented' && <p className="text-slate-600">
            {item.metric && !item.manual ? 'Other factors can affect this measure. Check the result before closing the step.' : 'Check the result with your team and record it here.'}
        </p>}
    </div>;
}

export default function ActionPlan({ plan, formatTime, otherReport, canDecide, busy, onDecide }) {
    if (!plan.actions?.length) return null;
    const steps = plan.actions.filter(open);
    const archived = plan.actions.filter((item) => !open(item));
    const editable = canDecide && !plan.stale;
    function step(item, index) {
        const decisions = editable ? (item.decisions ?? []).filter((choice) => Object.hasOwn(DECISIONS, choice)) : [];
        return <details key={item.key} className="group break-words border-t border-stone-200 py-3 last:pb-0"
            open={index === 0 && open(item)}>
            <summary className="flex cursor-pointer list-none items-center gap-2 [&::-webkit-details-marker]:hidden">
                <span className="min-w-0 flex-1">
                    <span className="flex flex-wrap items-center gap-x-3 gap-y-1 text-xs font-semibold text-slate-600">
                        {item.focused ? <span className="rounded-full bg-orange-50 px-2 py-1 text-brand-darker">Your priority</span>
                            : open(item) && <span className={item.priority === 1 ? 'text-brand-darker' : ''}>{PRIORITIES[item.priority]}</span>}
                        <span>{STATES[item.status]}</span>
                        {open(item) && item.due_at && <time dateTime={item.due_at} className={overdue(item) ? 'text-amber-800' : ''}>
                            {overdue(item) ? 'Overdue' : 'Follow up'} · {formatTime(item.due_at)}
                        </time>}
                    </span>
                    <span className="mt-1 block font-semibold">{item.title}</span>
                </span>
                <ChevronDownIcon aria-hidden="true" className="h-4 w-4 shrink-0 text-slate-500 group-open:rotate-180" />
            </summary>
            <div className="mt-2 text-sm leading-6">
                <p className="font-medium">{item.action}</p>
                <p className="mt-1 text-slate-600">{item.evidence} {item.impact}</p>
                <p className="mt-1 text-xs leading-5 text-slate-600">
                    <span className="capitalize">{item.confidence}</span> confidence{item.effort && <> · Estimated effort {item.effort}</>} · Seen in {item.observations} {item.observations === 1 ? 'check' : 'checks'}
                    {item.last_seen && item.last_seen !== plan.checked_at && <> · Last seen <time dateTime={item.last_seen}>{formatTime(item.last_seen)}</time></>}
                </p>
                <Result item={item} />
                {!!decisions.length && <div role="group" aria-label={item.title} className="mt-3 flex flex-wrap gap-2">
                    {decisions.map((choice) => <button key={choice} type="button" disabled={busy}
                        onClick={() => onDecide(item.key, choice)}
                        className={'min-h-10 rounded-lg px-4 py-2 font-semibold disabled:opacity-50 ' +
                            (['approve', 'implement'].includes(choice) ? 'bg-brand-dark text-white hover:bg-brand-darker'
                                : 'border border-stone-300 text-slate-800 hover:bg-stone-50')}>
                        {DECISIONS[choice]}
                    </button>)}
                </div>}
            </div>
        </details>;
    }

    return <section aria-label="Next steps" className="min-w-0 rounded-2xl border border-stone-200 bg-white p-5 shadow-sm sm:p-6">
        <div className="flex flex-wrap items-center justify-between gap-2">
            <h3 className="text-xl font-semibold tracking-tight">Next steps</h3>
            <time dateTime={plan.checked_at} className="text-xs text-slate-600">Last check · {formatTime(plan.checked_at)}</time>
        </div>
        {otherReport && <p className="mt-2 text-sm text-slate-600">These steps belong to the latest plan. You’re viewing a different report below.</p>}
        {plan.stale && <p role="status" className="mt-2 text-sm font-medium text-amber-900">These steps need a fresh check before you can update them.</p>}
        {editable && steps.length > 0 && <p className="mt-2 text-sm leading-6 text-slate-600">
            Approval records your decision here. Your team makes the change, then marks it done.
        </p>}
        {!!steps.length && <div className="mt-4">{steps.map(step)}</div>}
        {!!archived.length && <details className="mt-4 border-t border-stone-200 pt-3">
            <summary className="cursor-pointer text-sm font-semibold text-slate-600">Closed and dismissed · {archived.length}</summary>
            <div className="mt-3">{archived.map(step)}</div>
        </details>}
    </section>;
}
