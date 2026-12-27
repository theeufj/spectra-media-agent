import { useId, useState } from 'react';
import { Head, Link, router, usePoll } from '@inertiajs/react';
import { ArrowLeftIcon, ArrowPathIcon } from '@heroicons/react/24/outline';
import AgentLayout from '@/Layouts/AgentLayout';
import { SUBMIT } from '@/Components/Forms';
import { BUTTON, CHECKBOX, Errors, LINK } from '@/Components/CreativeStudio/StudioControls';

const STATUS = {
    awaiting_approval: 'Needs approval', queued: 'Queued', running: 'In progress',
    completed: 'Completed', needs_input: 'Needs your input', failed: 'Failed', cancelled: 'Cancelled', expired: 'Expired',
};

const date = (value) => new Date(value).toLocaleString(undefined, { dateStyle: 'medium', timeStyle: 'short' });
const selectionFor = (item) => item.follow_up?.status === 'awaiting_approval' && item.follow_up.selection;

function FollowUp({ item, agent, checked, busy, onChange }) {
    const { follow_up: task, title, priority, evidence, action } = item;
    const descriptionId = useId();
    const available = selectionFor(item);
    const result = task?.result;
    const tone = task?.status === 'completed' ? 'bg-emerald-50 text-emerald-800'
        : ['needs_input', 'failed', 'expired'].includes(task?.status) ? 'bg-amber-50 text-amber-900' : 'bg-stone-100 text-slate-700';

    return <li className={'rounded-xl border p-4 sm:p-5 ' + (checked ? 'border-brand-dark bg-orange-50/40' : 'border-stone-200 bg-white')}>
        <div className="flex flex-wrap items-center justify-between gap-2 text-xs font-semibold">
            <span className="text-slate-600">{agent} · {['High', 'Medium', 'Low'][priority - 1]} priority</span>
            <span className={'rounded-full px-2.5 py-1 ' + tone}>
                {task ? STATUS[task.status] : item.status === 'implemented' ? 'Marked implemented' : 'Manual follow-up'}
            </span>
        </div>
        <h2 className="mt-2 text-base font-semibold">{title}</h2>
        {available ? <label className="mt-2 flex cursor-pointer items-start gap-3 py-2 leading-6">
            <input type="checkbox" aria-label={'Select ' + agent + ' · ' + title} aria-describedby={descriptionId}
                className={CHECKBOX + ' mt-1 shrink-0'}
                checked={checked} disabled={busy} onChange={onChange} />
            <span id={descriptionId}>{task.description}</span>
        </label> : <p className="mt-1 leading-6 text-slate-700">{task?.description || action}</p>}
        {evidence && <p className="mt-1 leading-6 text-slate-600">{evidence}</p>}
        {['expired', 'failed', 'cancelled'].includes(task?.status) && !result &&
            <p className="mt-2 text-amber-900">No result is available. Check the agent’s access and latest report before requesting a new investigation.</p>}
        {result && <div className="mt-4 space-y-2 border-t border-stone-200 pt-3 leading-6">
            <h3 className="font-semibold">Agent result</h3>
            <p>{result.summary}</p>
            {!!result.evidence?.length && <ul className="list-disc space-y-1 pl-5 text-slate-700">
                {result.evidence.map((line, index) => <li key={index}>{line}</li>)}
            </ul>}
            {result.next_step && <p><strong>Next step</strong> · {result.next_step}</p>}
        </div>}
        {task?.live_actions?.map((action, i) => <p key={i} className="mt-3 text-sm font-semibold">Separate live action · {action.channel} · {action.status}</p>)}
        {item.action_url && <div className="mt-4"><Link className={LINK} href={item.action_url}>Preview a separate live action</Link></div>}
        {task?.finished_at && <time dateTime={task.finished_at} className="mt-2 block text-xs text-slate-600">{date(task.finished_at)}</time>}
    </li>;
}

function ProgressUpdates() {
    usePoll(4000, { only: ['brief'] });
    return null;
}

function Review({ brief, client }) {
    const [selected, setSelected] = useState([]);
    const [pending, setPending] = useState(null);
    const [approved, setApproved] = useState(false);
    const [errors, setErrors] = useState({});
    const agents = Object.fromEntries(brief.tasks.map(({ role, name }) => [role, name]));
    const available = brief.priorities.map(selectionFor).filter(Boolean);
    // A refresh can change the plan revision or remove a task. Never transfer approval by row position.
    const selections = available.filter((value) => selected.includes(value));
    const busy = pending !== null;
    const running = brief.priorities.filter((item) => ['queued', 'running'].includes(item.follow_up?.status)).length;

    function refresh() {
        setPending('refresh');
        setApproved(false);
        setErrors({});
        router.reload({
            onSuccess: ({ props }) => {
                const refreshed = props.brief?.priorities.map(selectionFor) ?? [];
                setSelected(selections.filter((value) => refreshed.includes(value)));
            },
            onError: setErrors,
            onFinish: () => setPending(null),
        });
    }

    function submit(event) {
        event.preventDefault();
        if (busy || !selections.length || !brief.owner_review_url) return;
        setPending('approve');
        setApproved(false);
        setErrors({});
        router.post(brief.owner_review_url, { selections }, {
            preserveScroll: true,
            onSuccess: () => { setSelected([]); setApproved(true); },
            onError: (messages) => { setSelected([]); setErrors(messages); },
            onFinish: () => setPending(null),
        });
    }

    return <form onSubmit={submit} className="mt-5 space-y-4 text-sm">
        {!!running && !busy && <ProgressUpdates />}
        <div className="flex flex-wrap items-center justify-between gap-3">
            <p className="font-semibold text-slate-700">{client} · {date(brief.created_at)}</p>
            <button type="button" className={BUTTON} disabled={busy} onClick={refresh}>
                <ArrowPathIcon aria-hidden="true" className="h-4 w-4" />
                {pending === 'refresh' ? 'Refreshing…' : 'Refresh status'}
            </button>
        </div>
        {!!running && <p role="status" className="text-slate-700">
            {running} {running === 1 ? 'task' : 'tasks'} in progress. Results update automatically.
        </p>}
        {brief.objective && <p className="text-lg font-semibold">{brief.objective}</p>}
        <p className="leading-6 text-slate-700">{brief.summary}</p>
        {!!available.length && <p className="rounded-xl border border-stone-200 bg-stone-100 px-4 py-3 leading-6">
            Choose the tasks you want agents to run using existing access. {client} can read the results.
            Approval won’t publish anything, change ads or your site, submit forms or mark a recommendation as implemented.
        </p>}
        {brief.priorities.length ? <ol aria-label="Agent follow-ups" className="space-y-3">
            {brief.priorities.map((item, index) => {
                const value = selectionFor(item);
                return <FollowUp key={value || item.follow_up?.task_uuid || index} item={item} agent={agents[item.role]}
                    busy={busy} checked={selections.includes(value)}
                    onChange={() => setSelected(selections.includes(value) ? selections.filter((id) => id !== value) : [...selections, value])} />;
            })}
        </ol> : <p className="py-5 text-slate-600">There are no current follow-ups for this investigation.</p>}
        {(!!available.length || approved || !!Object.keys(errors).length) && <div className="sticky bottom-0 space-y-3 rounded-xl border border-stone-200 bg-white p-4 shadow-sm">
            <Errors errors={errors} />
            {approved && <p role="status" className="font-semibold text-emerald-800">
                Approval recorded. You can ask {client} to check this investigation again.
            </p>}
            {!!available.length && <div className="flex flex-wrap items-center justify-between gap-3">
                <span aria-live="polite" className="text-slate-700">{selections.length} of {available.length} selected</span>
                <div className="w-full sm:w-auto">
                    <button className={SUBMIT} type="submit" disabled={busy || !selections.length || !brief.owner_review_url}>
                        {pending === 'approve' ? 'Assigning…' : 'Approve and assign selected tasks'}
                    </button>
                </div>
            </div>}
        </div>}
    </form>;
}

export default function FollowUps({ business, workspaceUrl, client, brief }) {
    return <AgentLayout businessUuid={business.uuid}>
        <Head title={'Agent follow-ups · ' + business.name} />
        <div className="mx-auto w-full max-w-3xl break-words">
            <Link href={workspaceUrl} className={LINK + ' inline-flex items-center gap-2'}>
                <ArrowLeftIcon aria-hidden="true" className="h-4 w-4 shrink-0" /> {business.name}
            </Link>
            <h1 className="mt-5 text-3xl font-semibold tracking-tight sm:text-4xl">Agent follow-ups</h1>
            <Review key={brief.uuid} brief={brief} client={client} />
        </div>
    </AgentLayout>;
}
