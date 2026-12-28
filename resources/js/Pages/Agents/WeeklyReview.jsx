import { Head, Link, useForm, usePage } from '@inertiajs/react';
import { ArrowLeftIcon, ArrowRightIcon, PrinterIcon } from '@heroicons/react/24/outline';
import DeliveryCosts from '@/Components/AgentDeliveryCosts';
import AgentLayout from '@/Layouts/AgentLayout';
import { BUTTON, LINK } from '@/Components/CreativeStudio/StudioControls';
import { PRIMARY, FIELD } from '@/Components/ContentStudio/Controls';

const CARD = 'rounded-2xl border border-stone-200 bg-white p-5 shadow-sm sm:p-6 print:break-inside-avoid print:shadow-none';
const fields = [
    ['baseline', 'Comparable week before agents', 'Measured minutes for the same work', 1],
    ['delivery', 'Remaining human work', 'Include coordination and manual delivery'],
    ['review', 'Review and approval', 'Across the whole team'],
    ['rework', 'Corrections', 'Include time spent on rejected drafts'],
    ['upkeep', 'Other support and upkeep', 'Exclude staff time already logged'],
    ['setup', 'One-off setup', 'Tracked separately from recurring effort'],
];
const outcomes = [
    ['quality', 'Did the work match the usual quality, scope and deadlines?'],
    ['safe', 'Was the week free of critical incidents?'],
];

function duration(value) {
    const hours = Math.floor(Math.abs(value) / 60);
    const minutes = Math.abs(value) % 60;
    return [hours ? hours + ' h' : '', minutes || !hours ? minutes + ' min' : ''].filter(Boolean).join(' ');
}

function Assessment({ reviewUrl, business, week, entry }) {
    const { data, setData, post, processing, errors, isDirty } = useForm({
        ...Object.fromEntries(fields.map(([key]) => [key, ''])), due: '', accepted: '', safe: '', quality: '',
        ...entry?.values, staff: week.staff, reports: week.reports, issues: week.issues, timezone: business.timezone,
        revision: entry?.revision ?? 0, week: week.week,
    });
    const input = ([key, name, hint, min = 0]) => <label key={key} className="text-sm font-medium">
        {name}
        <input className={FIELD + ' mt-1.5'} required type="number" inputMode="numeric" min={min} max={['due', 'accepted'].includes(key) ? 10000 : 10080}
            value={data[key]} onChange={event => setData(key, event.target.value)} />
        <span className="mt-1 block text-xs font-normal leading-5 text-slate-600">{hint}</span>
    </label>;
    return <form className={CARD + ' space-y-5 print:hidden'} onSubmit={e => {
        e.preventDefault();
        post(reviewUrl, { preserveScroll: false });
    }}>
        <div><h2 className="text-xl font-semibold tracking-tight">{entry ? 'Update the review' : 'Review this week'}</h2>
            <p className="mt-1 text-sm leading-6 text-slate-600">Enter minutes for the whole business, including the owner. Exclude time already logged. We add {duration(week.staff)} of logged staff time automatically. Your business owners and SiteToSpend administrators can see the review.</p></div>
        {week.reason === 'Week in progress' && <p className="rounded-lg bg-amber-50 p-3 text-sm text-amber-950">Save a draft now, then return after Sunday to confirm the final totals.</p>}
        <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">{fields.map(input)}</div>
        <div className="grid gap-4 border-t border-stone-200 pt-5 sm:grid-cols-2">
            {input(['due', 'Deliverables due', 'Count each agreed output once, even if several agents helped.', 1])}
            {input(['accepted', 'Deliverables accepted', 'Only count completed outputs that met the agreed scope.'])}
        </div>
        {outcomes.map(([key, label]) => <fieldset key={key}>
            <legend className="text-sm font-medium">{label}</legend>
            <div className="mt-2 flex gap-6 text-sm">{[1, 0].map(value => <label key={value} className="flex cursor-pointer items-center gap-2">
                <input type="radio" required name={key} value={value} checked={data[key] === value} onChange={() => setData(key, value)} className="text-brand-dark focus:ring-brand-dark" />{value ? 'Yes' : 'No'}
            </label>)}</div>
        </fieldset>)}
        {Object.keys(errors).length > 0 && <div role="alert" className="space-y-1 rounded-lg bg-red-50 p-3 text-sm text-red-900">{Object.values(errors).map((e, i) => <p key={i}>{e}</p>)}</div>}
        <div className="flex flex-wrap items-center gap-4"><button className={PRIMARY} disabled={processing}>{processing ? 'Saving…' : week.reason === 'Week in progress' ? 'Save draft' : 'Save weekly review'}</button>
            <span className="text-xs text-slate-600">{isDirty ? 'Save before changing weeks.' : 'This review never authorises a live change.'}</span>
        </div>
    </form>;
}

function Score({ title, result, note }) {
    return <div className="min-w-0">
        <h2 className="text-sm font-semibold text-slate-600">{title}</h2>
        <p className="mt-2 text-2xl font-semibold tracking-tight">{result ? result.percent + '%' : note}</p>
        {result && <p className="mt-1 text-sm text-slate-600">{duration(result.human)} used against {duration(result.baseline)} baseline. {duration(result.saved)} {result.saved < 0 ? 'extra' : 'saved'}.</p>}
    </div>;
}

export default function WeeklyReview({ business, workspaceUrl, reviewUrl, operator, previous, next, current, agents, entry, weeks, pilot, deliveryCosts }) {
    const { flash } = usePage().props;
    const week = weeks.at(-1);
    const url = day => reviewUrl + '?week=' + day;
    const values = entry?.values;
    return <AgentLayout businessUuid={operator ? undefined : business.uuid}>
        <Head title={'Weekly review · ' + business.name} />
        <div className="mx-auto max-w-5xl space-y-6">
            <div className="flex flex-wrap items-center justify-between gap-3 print:hidden">
                <Link className={LINK + ' flex items-center gap-2 break-all'} href={workspaceUrl}><ArrowLeftIcon className="h-4 w-4" />{business.name}</Link>
                <button type="button" className={BUTTON} onClick={() => window.print()}><PrinterIcon className="h-4 w-4" />Print review</button>
            </div>
            <header className="flex flex-wrap items-end justify-between gap-4">
                <div><p className="text-sm font-semibold text-brand-darker">{business.name}</p><h1 className="mt-1 text-3xl font-semibold tracking-tight">Weekly review</h1>
                    <p className="mt-2 text-slate-600">{week.label} · {business.timezone}</p></div>
                <nav className="flex gap-2 print:hidden" aria-label="Review period">
                    {previous && <Link className={BUTTON} href={url(previous)}><ArrowLeftIcon className="h-4 w-4" />Previous week</Link>}
                    {next && <Link className={BUTTON} href={url(next)}>{next === current ? 'This week' : 'Next week'}<ArrowRightIcon className="h-4 w-4" /></Link>}
                </nav>
            </header>
            {flash?.success && <p role="status" className="rounded-lg bg-emerald-50 p-4 text-sm text-emerald-900">{flash.success}</p>}
            <section className={CARD}>
                <div className="grid gap-6 sm:grid-cols-3">
                    <Score title="Time saved this week" result={week.score} note={week.reason} />
                    <Score title="Four-week time saved" result={pilot.result} note={pilot.weeks + ' of 4 weeks ready'} />
                    <div><h2 className="text-sm font-semibold text-slate-600">80% of reviewed work</h2>
                        <p className="mt-2 text-2xl font-semibold tracking-tight">{pilot.result ? (pilot.result.met ? 'Workload target met' : 'Below target') : 'Awaiting evidence'}</p>
                        <p className="mt-1 text-sm text-slate-600">{pilot.result && <strong className="block">{duration(Math.trunc(pilot.result.saved / 4))} {pilot.result.saved < 0 ? 'extra' : 'saved'} per week on average.</strong>}
                        Covering 80% of a 40-hour role requires saving 32 hours a week across the same duties.</p></div>
                </div>
                <p className="mt-5 border-t border-stone-200 pt-4 text-sm leading-6 text-slate-600">This measures only the work reviewed. Each of four consecutive closed weeks needs a usable report and an owner review confirming the agreed work was accepted on time, at the usual quality, without a critical incident. Savings use total minutes across those weeks.</p>
                <ul className="mt-4 grid gap-2 sm:grid-cols-2 lg:grid-cols-4">{weeks.map(item => <li key={item.week} className={'rounded-lg p-3 text-sm ' + (item.week === week.week ? 'bg-slate-900 text-white' : 'bg-stone-50')}>
                    {item.week === week.week || !item.available ? <strong>{item.label}</strong> : <Link className="font-medium underline underline-offset-2" href={url(item.week)}>{item.label}</Link>}
                    <p className="mt-1 text-xs leading-5">{item.reason || item.score.percent + '% saved'}</p>
                </li>)}</ul>
            </section>
            <section className={CARD}>
                <h2 className="text-xl font-semibold tracking-tight">Agent work</h2>
                <p className="mt-1 text-sm text-slate-600">Finished reports and staff time logged this week. Failed, partial and superseded runs are shown separately.</p>
                {!agents.length ? <p className="mt-5 text-sm">No reports or staff time recorded for this week.</p> : agents.map(agent => <div key={agent.uuid} className="mt-3 flex flex-wrap items-center justify-between gap-3 border-t border-stone-100 pt-3 text-sm">
                    <Link className={LINK} href={workspaceUrl + '#hire-' + agent.uuid}>{agent.name}</Link>
                    <div className="flex flex-wrap gap-x-5 gap-y-2 tabular-nums"><span>{agent.reports} usable</span>
                        <span className={agent.issues ? 'font-medium text-amber-900' : 'text-slate-500'}>{agent.issues} other runs</span>
                        <span>{duration(agent.staff)} staff</span></div>
                </div>)}
            </section>
            {values && <section className={CARD}>
                <h2 className="text-xl font-semibold tracking-tight">Owner review · {values.accepted} of {values.due} accepted</h2>
                <dl className="mt-4 grid gap-4 text-sm sm:grid-cols-3">
                    {fields.map(([key, label]) => <div key={key}><dt className="text-slate-600">{label}</dt><dd className="font-semibold">{duration(values[key])}</dd></div>)}
                </dl>
                <p className="mt-4 text-sm">Including logged staff time, recurring work took {duration(week.human)}. {values.quality ? 'Quality and deadlines met.' : 'Quality or deadline missed.'} {values.safe ? 'No critical incident reported.' : 'Critical incident reported.'}</p>
            </section>}
            {operator && deliveryCosts && <DeliveryCosts key={deliveryCosts.version} costs={deliveryCosts} week={week} review={values} />}
            {!operator && <Assessment key={week.week + '-' + entry?.revision} {...{ reviewUrl, business, week, entry }} />}
        </div>
    </AgentLayout>;
}
