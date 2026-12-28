import { useForm } from '@inertiajs/react';

const field = 'mt-1 block min-h-10 w-full min-w-0 rounded-lg border-stone-300 bg-white text-sm text-slate-900 focus:border-brand-dark focus:ring-brand-dark';
const submit = 'rounded-lg bg-brand-dark px-4 py-2.5 font-semibold text-white disabled:opacity-50';
const grid = 'mt-3 grid gap-3 text-sm font-medium sm:grid-cols-3';

function BriefForm({ business, pilot }) {
    const { choices, reviewers, today, start, end, version, details } = pilot;
    const initial = choices.find(choice => choice.label === details?.source) ?? choices[0];
    const { data, setData, post, processing, errors } = useForm({
        version, outcome: details?.outcome ?? '', source: initial?.id ?? '',
        reviewer: reviewers.find(user => user.name === details?.reviewer)?.email ?? reviewers[0]?.email ?? '',
        start: initial?.daily ? start : today, end: initial?.daily ? end : today, due: '',
    });
    if (!reviewers.length || !choices.length) return <p className="mt-2 text-slate-600">
        A verified owner needs to finish setup and share the required source with an active agent first.
    </p>;
    const choice = choices.find(c => c.id === data.source);
    return <form onSubmit={event => {
        event.preventDefault();
        post(route('admin.agents.brief', business.uuid), { preserveScroll: true });
    }} className={grid}>
        <label className="sm:col-span-3">Agreed business outcome
            <input className={field} required maxLength={500} value={data.outcome} onChange={event => setData('outcome', event.target.value)}
                placeholder="e.g. Net paid bookings after refunds" />
        </label>
        <label className="min-w-0 sm:col-span-2">Agent and primary source
            <select required className={field} value={data.source} onChange={event => {
                const next = choices.find(choice => choice.id === event.target.value);
                setData({ ...data, source: next.id, start: next.daily ? start : today, end: next.daily ? end : today });
            }}>
                {choices.map(choice => <option key={choice.id} value={choice.id}>{choice.label}</option>)}
            </select>
            <span className="mt-1 block break-words font-normal text-slate-600 sm:hidden">{choice?.label}</span>
        </label>
        <label className="min-w-0">Owner to review
            <select className={field} required value={data.reviewer} onChange={event => setData('reviewer', event.target.value)}>
                {reviewers.map(user => <option key={user.email} value={user.email}>{user.name} · {user.email}</option>)}
            </select>
        </label>
        {[['start', 'Window starts'], ['end', 'Window ends'], ['due', 'Review due']].map(([key, label]) =>
            <label className="min-w-0" key={key}>{label}
                <input className={field} type="date" required value={data[key]} min={key === 'end' ? data.start : key === 'due' ? data.end : undefined}
                    onChange={event => setData(key, event.target.value)} />
            </label>)}
        <div className="flex flex-wrap items-center justify-between gap-3 sm:col-span-3">
            <p className="font-normal text-slate-600">{pilot.timezone} · {choice?.currency || pilot.currency} · {choice?.daily ? 'Seven reporting days' : 'Check performed within these dates'}</p>
            <button disabled={processing} className={submit}>{version ? 'Save new version' : 'Save pilot brief'}</button>
        </div>
        {Object.keys(errors).length > 0 && <p role="alert" className="text-red-800 sm:col-span-3">{Object.values(errors)[0]}</p>}
    </form>;
}

function Accept({ business, pilot }) {
    const { data, setData, post, processing, errors } = useForm({
        version: pilot.version, work: pilot.report.uuid, action: '', assignee: '', due: '', confirm: false,
    });
    return <form className={grid} onSubmit={event => {
        event.preventDefault();
        post(route('agents.baseline.accept', business.uuid), { preserveScroll: true });
    }}>
        <label>First follow-up
            <input required className={field} value={data.action} maxLength={500} onChange={event => setData('action', event.target.value)} />
        </label>
        <label>Person responsible
            <input required className={field} value={data.assignee} maxLength={120} onChange={event => setData('assignee', event.target.value)} />
        </label>
        <label>Follow-up due
            <input required type="date" className={field} min={pilot.today} value={data.due} onChange={event => setData('due', event.target.value)} />
        </label>
        <div className="flex flex-wrap items-center justify-between gap-3 sm:col-span-3">
            <label className="flex items-start gap-2 font-normal">
                <input type="checkbox" required checked={data.confirm} className="mt-0.5 rounded border-stone-300 text-brand-dark"
                    onChange={event => setData('confirm', event.target.checked)} />
                I accept this report as our baseline. Live changes still need separate approval.
            </label>
            <button className={submit} disabled={processing || !data.confirm}>Accept baseline</button>
        </div>
        {Object.keys(errors).length > 0 && <p role="alert" className="text-red-800 sm:col-span-3">{Object.values(errors)[0]}</p>}
    </form>;
}

export default function PilotBrief({ business, pilot, operator }) {
    const { version, details, accepted, canAccept, reason, report, history } = pilot;
    const stamp = value => new Date(value).toLocaleString(undefined, { timeZone: pilot.timezone, dateStyle: 'medium', timeStyle: 'short' });
    return <section id="pilot-brief" className="mb-5 scroll-mt-4 break-words rounded-2xl border border-stone-200 bg-white p-5 text-sm leading-6 sm:p-6">
        <div className="flex flex-wrap items-center justify-between gap-2">
            <h2 className="text-lg font-semibold tracking-tight">Pilot brief{version > 0 && ' · Version ' + version}</h2>
            {accepted ? <span className="font-semibold text-emerald-800">Baseline accepted</span>
                : details && <span className="font-semibold text-amber-800">{reason ? 'Evidence needs attention' : 'Awaiting owner sign-off'}</span>}
        </div>
        {details && <>
            <h3 className="mt-2 font-semibold">{details.outcome}</h3>
            <p>{details.source}</p>
            <p className="text-slate-600">{details.start} to {details.end} · {details.timezone} · {details.currency} · {details.reviewer} to review by {details.due}</p>
        </>}
        {reason && <p className="mt-3 rounded-lg bg-amber-50 p-3 text-amber-900">{reason}</p>}
        {report && <details className="mt-3 rounded-xl bg-stone-50 p-4" open={canAccept}>
            <summary className="cursor-pointer font-semibold">{report.title} · {stamp(report.finished)}</summary>
            <p className="mt-1 text-xs text-slate-600">{report.revision ? 'Revision ' + report.revision + ' · ' : ''}Report reference · {report.uuid.slice(-8)}</p>
            <p className="mt-2">{report.summary}</p>
            <dl className="mt-2 grid gap-2 sm:grid-cols-2 lg:grid-cols-3">
                {report.metrics.map(({ label, value }, i) => <div key={i}><dt className="text-slate-600">{label}</dt><dd className="font-semibold">{value}</dd></div>)}
            </dl>
            {report.pdf && <a href={report.pdf} className="font-semibold text-brand-darker underline">Download this report</a>}
        </details>}
        {canAccept && <Accept key={report.uuid} business={business} pilot={pilot} />}
        {history.map(row => <details key={row.version} className="mt-3" open={accepted && row.version === version}>
            <summary className="cursor-pointer font-semibold">Version {row.version} accepted by {row.reviewer} · {stamp(row.accepted)}</summary>
            <p>{row.outcome} · {row.title} · Report reference {row.work.slice(-8)}</p>
            <p>{row.assignee} · {row.action} · Due {row.due}</p>
        </details>)}
        {operator && <details className="mt-3" open={!version}>
            <summary className="cursor-pointer font-semibold text-brand-darker">{version ? 'Revise brief and request new sign-off' : 'Set the baseline for this business'}</summary>
            <BriefForm business={business} pilot={pilot} />
        </details>}
    </section>;
}
