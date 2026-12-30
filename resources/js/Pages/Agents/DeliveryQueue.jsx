import { Link, router, useForm } from '@inertiajs/react';
import { useState } from 'react';

const labels = { waiting_for_data: 'Waiting for data', failed: 'Failed', awaiting_approval: 'Needs approval', completed: 'Incomplete report',
    import_failed: 'Import failed', unconfirmed: 'Check live result', overdue: 'Overdue', due: 'Due this week', blocked: 'Blocked',
    cancelled: 'Cancelled', running: 'Running', queued: 'Queued', partial: 'Partial report' };
const days = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'];
const input = 'min-w-0 rounded-lg border border-stone-300 bg-white p-2 text-sm';
const button = 'rounded-lg border border-stone-300 bg-white px-3 py-2 font-semibold text-slate-900 hover:bg-stone-50 disabled:opacity-50';
const when = value => new Date(value).toLocaleString('en-AU', { dateStyle: 'medium', timeStyle: 'short' });

function localInput(value) {
    if (!value) return '';
    const date = new Date(value);
    return new Date(date.getTime() - date.getTimezoneOffset() * 60000).toISOString().slice(0, 16);
}

function ReviewDeadline({ row }) {
    const form = useForm({ day: row.day, time: row.time });
    return <form className="mt-3 flex flex-wrap items-end gap-2" onSubmit={event => {
        event.preventDefault();
        form.post(route('admin.agents.delivery.deadline', row.business), { preserveScroll: true, errorBag: row.business });
    }}>
        <div className="mr-auto"><p className="font-semibold">{row.name}</p><p className="text-slate-600">{row.timezone}</p></div>
        <select className={input} aria-label={'Review day for ' + row.name} value={form.data.day} onChange={e => form.setData('day', Number(e.target.value))}>
            {days.map((label, i) => <option key={label} value={i}>{label}</option>)}
        </select>
        <input className={input} aria-label={'Review time for ' + row.name} type="time" required value={form.data.time} onChange={e => form.setData('time', e.target.value)} />
        <button disabled={form.processing} className={button}>Save deadline</button>
        {Object.keys(form.errors).length > 0 && <p role="alert">{Object.values(form.errors)[0]}</p>}
    </form>;
}

function RecoverySetting({ row, operators }) {
    const form = useForm({ admin: row.admin, previous: row.admin });
    return <form className="mt-3 flex flex-wrap items-end gap-2" onSubmit={event => {
        event.preventDefault();
        form.post(route('admin.agents.delivery.recovery', row.business), { preserveScroll: true, errorBag: 'recovery-' + row.business });
    }}>
        <label className="mr-auto grid gap-1 font-semibold">{row.name}
            <select className={input} aria-label={'Report recovery for ' + row.name} value={form.data.admin ?? ''}
                onChange={e => form.setData('admin', e.target.value ? Number(e.target.value) : null)}>
                <option value="">Off</option>
                {row.admin && !operators.some(person => person.id === row.admin) && <option value={row.admin} disabled>Choose a current administrator</option>}
                {operators.map(person => <option key={person.id} value={person.id}>Escalate to {person.name}</option>)}
            </select>
        </label>
        <button className={button} disabled={form.processing || form.data.admin === row.admin}>Save recovery</button>
        {Object.keys(form.errors).length > 0 && <p role="alert">{Object.values(form.errors)[0]}</p>}
    </form>;
}

function Issue({ item, operators }) {
    const [assignee, setAssignee] = useState(item.assignee ?? '');
    const [due, setDue] = useState(localInput(item.due_at));
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState('');
    const operator = id => operators.find(person => person.id === id)?.name || 'Former administrator';
    const href = item.week ? route('admin.agents.weekly-review', { customer: item.business, week: item.week })
        : route('admin.agents.show', item.business) + (item.hire ? '#hire-' + item.hire : '');
    const update = operation => {
        const data = { operation, version: item.version, work: item.work ?? null };
        if (operation === 'assign') {
            data.assignee = assignee || null;
            data.due = due ? new Date(due).toISOString() : null;
        }
        setBusy(true);
        setError('');
        router.post(route('admin.agents.delivery.update', [item.business, item.key]), data, {
            preserveScroll: true, errorBag: item.key, onError: errors => setError(Object.values(errors)[0]), onFinish: () => setBusy(false),
        });
    };
    return <li className="space-y-3 p-4 text-sm">
        <Link href={href} className="block break-words text-slate-900 hover:underline">
            <span className="font-semibold">{item.role}{item.period && ' · ' + item.period}</span>
            <span className="ml-2 text-amber-900">{labels[item.status]}</span>
            <p className="mt-1">{item.issue}</p>
            {item.recoveryReason && <p className="mt-2 font-semibold text-amber-900">{item.recoveryReason}</p>}
        </Link>
        <div className="flex flex-wrap gap-x-4 gap-y-1 text-slate-600">
            {item.deadline && <span>{item.source ? 'Next import' : item.status === 'unconfirmed' ? 'Started' : 'Delivery due'} {when(item.deadline)}</span>}
            <span>{item.assignee ? operator(item.assignee) : 'Unassigned'}</span>
            {item.due_at && <span className={Date.parse(item.due_at) < Date.now() ? 'font-semibold text-red-700' : ''}>Follow up by {when(item.due_at)}</span>}
            {item.acknowledged_at && <span>Acknowledged by {operator(item.acknowledged_by)} · {when(item.acknowledged_at)}</span>}
        </div>
        <div className="flex flex-wrap items-start gap-2">
            <details>
                <summary className={button + ' cursor-pointer'}>Assign or set due date</summary>
                <form className="mt-3 flex flex-wrap items-end gap-2" onSubmit={e => { e.preventDefault(); update('assign'); }}>
                    <label className="grid gap-1">Responsible person<select className={input} value={assignee} onChange={e => setAssignee(e.target.value)}>
                        <option value="">Unassigned</option>
                        {operators.map(person => <option key={person.id} value={person.id}>{person.name}</option>)}
                    </select></label>
                    <label className="grid gap-1">Follow up by<input className={input} type="datetime-local" value={due} onChange={e => setDue(e.target.value)} /></label>
                    <button className={button} disabled={busy}>Save assignment</button>
                </form>
            </details>
            {!item.acknowledged_at && <button className={button} disabled={busy} onClick={() => update('acknowledge')}>Acknowledge</button>}
            {item.retry && <button className={button} disabled={busy} onClick={() => update('retry')}>
                {item.retry === 'import' ? 'Retry import' : item.status === 'waiting_for_data' ? 'Check for data' : 'Retry report'}
            </button>}
        </div>
        {error && <p role="alert" className="text-red-700">{error}</p>}
        {!!item.retries?.length && <details><summary className="cursor-pointer font-semibold">Retry history ({item.retries.length})</summary>
            <ol>{item.retries.map((entry, i) => <li key={i}>{when(entry.at)} · {entry.automatic ? 'Automatic recovery' : operator(entry.by)} · {labels[entry.status] || entry.status}</li>)}</ol>
        </details>}
    </li>;
}

export default function DeliveryQueue({ exceptions, confirmation, worker, weeklyDeliveries = [], recoverySettings = [], operators = [] }) {
    const groups = new Map();
    for (const item of exceptions) {
        if (!groups.has(item.business)) groups.set(item.business, []);
        groups.get(item.business).push(item);
    }
    if (!worker && !groups.size && !weeklyDeliveries.length && !recoverySettings.length) return null;
    return <section className="mt-8 space-y-3">
        <div className="flex flex-wrap items-center justify-between gap-2">
            <h2 className="text-lg font-semibold">Needs attention ({exceptions.length})</h2>
            {worker && <button type="button" onClick={() => router.reload({ only: ['exceptions', 'operators', 'weeklyDeliveries', 'recoverySettings', 'worker', 'flash'] })} className={button + ' text-sm'}>Refresh delivery status</button>}
        </div>
        {confirmation && <p role="status" className="font-semibold text-emerald-800">{confirmation}</p>}
        {worker && <div role={worker.healthy ? 'status' : 'alert'} className={'rounded-xl p-3 text-sm ' + (worker.healthy ? 'bg-emerald-50 text-emerald-900' : 'bg-red-50 text-red-900')}>
            <strong>{worker.healthy ? 'Worker active.' : 'Check the agent worker and scheduler.'}</strong>{' '}
            {worker.last ? 'Last dispatch completed ' + when(worker.last) + '.' : 'No completed dispatch recorded.'} {worker.stalled > 0 && worker.stalled + ' requests have stalled.'}
        </div>}
        {recoverySettings.length > 0 && <details className="rounded-xl border bg-white p-4 text-sm">
            <summary className="cursor-pointer font-semibold">Automatic report recovery</summary>
            <p className="mt-2 text-slate-600">Choose who handles exceptions for each business. For new automatic scheduled reports, a temporary read failure can retry once after five minutes. Manual work, rate limits and live changes are never replayed.</p>
            <p className="mt-1 text-slate-600">Unresolved issues go to the selected administrator on this board with a four-hour follow-up. Existing assignments stay in place.</p>
            {recoverySettings.map(row => <RecoverySetting key={row.business + '-' + row.admin} row={row} operators={operators} />)}
        </details>}
        {weeklyDeliveries.length > 0 && <details className="rounded-xl border bg-white p-4 text-sm">
            <summary className="cursor-pointer font-semibold">Weekly review deadlines</summary>
            <p className="mt-2 text-slate-600">Set when the previous week’s review is due in each pilot business’s time zone.</p>
            {weeklyDeliveries.map(row => <ReviewDeadline key={row.business} row={row} />)}
        </details>}
        {groups.size > 0 && <p className="text-sm text-slate-600">Times below are local to you. Acknowledging an issue keeps it open until the work is delivered.</p>}
        {Array.from(groups, ([id, rows]) => <article key={id} className="rounded-xl border border-amber-200 bg-white">
            <h3 className="rounded-t-xl bg-amber-50 px-4 py-3 font-semibold">{rows[0].name} · {rows.length}</h3>
            <ul className="divide-y divide-stone-200">{rows.map(row => <Issue key={(row.key || row.hire) + '-' + row.version} item={row} operators={operators} />)}</ul>
        </article>)}
    </section>;
}
