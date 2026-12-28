import { useForm } from '@inertiajs/react';
import { BUTTON, LINK } from '@/Components/CreativeStudio/StudioControls';
import { FIELD, PRIMARY } from '@/Components/ContentStudio/Controls';

const ROLE = { name: '', rate: '', logged: 0, extra: 0, setup: 0, development: 0 };
const AMOUNTS = { fee: '', tools: '', overhead: '' };
const BUCKETS = [['recurring', 'Recurring delivery'], ['setup', 'One-off setup']];
const MINUTES = [['logged', 'Logged'], ['extra', 'Other recurring'], ['setup', 'Setup'], ['development', 'Product development']];

function CostSummary({ summary, currency, roles }) {
    const money = cents => cents === null ? 'Unknown' : (cents < 0 ? '−' : '') + currency + ' ' +
        Math.trunc(Math.abs(cents) / 100).toLocaleString('en-AU') + '.' + String(Math.abs(cents) % 100).padStart(2, '0');
    return <div className="grid gap-3 sm:grid-cols-2">
        {BUCKETS.map(([key, title]) => {
            const row = summary[key];
            return <div key={key} className="rounded-xl bg-stone-50 p-4">
                <h3 className="font-semibold">{title}</h3>
                <p className="mt-2 text-sm">{row.minutes} staff min · {money(row.labour)} labour</p>
                <p className="text-sm">{money(row.cost)} total cost · {money(row.profit)} gross profit</p>
                {row.marginBps === null
                    ? <p className="mt-2 text-sm text-slate-600">Margin unavailable</p>
                    : <p className={'mt-2 font-semibold ' + (row.belowFloor ? 'text-red-800' : 'text-emerald-800')}>
                        {(row.marginBps / 100).toFixed(2)}% margin · {row.belowFloor ? 'Below 60% floor' : 'Meets 60% floor'}
                    </p>}
            </div>;
        })}
        <div className="divide-y divide-stone-100 text-sm sm:col-span-2">
            {summary.roles.map((cost, index) => <div key={index} className="flex flex-wrap justify-between gap-2 py-2">
                <strong className="break-words">{roles[index].name}</strong>
                <span>{money(cost.recurring)} recurring · {money(cost.setup)} setup · {money(cost.development)} development</span>
            </div>)}
        </div>
        <p className="text-sm text-slate-600 sm:col-span-2">Product development took {summary.development.minutes} min and cost {money(summary.development.labour)} in labour. Both margins exclude this work.</p>
    </div>;
}

function NumberField({ label, value, change, money = false, max }) {
    return <label className="text-sm font-medium">{label}
        <input type="number" min="0" max={max ?? (money ? '9999999.99' : '500000')} step={money ? '0.01' : '1'}
            required={!money} inputMode={money ? 'decimal' : 'numeric'} className={FIELD + ' mt-1.5'}
            value={value ?? ''} onChange={event => change(event.target.value)} />
    </label>;
}

export default function DeliveryCosts({ costs, week, review }) {
    const { data, setData, post, errors, processing, isDirty } = useForm({
        week: week.week, version: costs.version,
        delivery_costs: costs.values ?? {
            client_review: review?.review ? '' : 0, client_other: 0, client_setup: 0,
            roles: [{ ...ROLE, logged: week.staff }], setup: AMOUNTS, recurring: AMOUNTS,
        },
    });
    const sheet = data.delivery_costs;
    const set = (key, value) => setData('delivery_costs', { ...sheet, [key]: value });
    const editRole = (index, key, value) => set('roles', sheet.roles.map((row, i) => i === index ? { ...row, [key]: value } : row));
    const sum = key => sheet.roles.reduce((total, row) => total + Number(row[key]), 0);
    const targets = [['Logged', sum('logged'), week.staff]];
    if (review) {
        targets.push(['Other recurring', sum('extra') + Number(sheet.client_review) + Number(sheet.client_other), week.human - week.staff],
            ['Setup', sum('setup') + Number(sheet.client_setup), review.setup]);
    }
    return <form className="space-y-5 rounded-2xl border border-stone-200 bg-white p-5 shadow-sm sm:p-6 print:hidden"
        onSubmit={event => {
            event.preventDefault();
            post(costs.url, { preserveScroll: true });
        }}>
        <div>
            <p className="text-sm font-semibold text-brand-darker">Administrators only · {costs.currency}</p>
            <h2 className="mt-1 text-xl font-semibold tracking-tight">Delivery costs</h2>
            <p className="mt-1 text-sm leading-6 text-slate-600">These figures stay out of client reviews, printed reports and connected AI apps. Costs do not change the time saved.</p>
        </div>
        {costs.warning && <p role="alert" className="rounded-lg bg-amber-50 p-3 text-sm text-amber-950">{costs.warning}</p>}
        {!review && <p className="text-sm text-slate-600">You can save setup and staff costs now. Recurring margin needs an owner review and a matching split of minutes.</p>}
        {week.reason === 'Week in progress' && <p className="text-sm font-medium text-amber-900">This week is still in progress. Figures are provisional.</p>}
        {costs.summary && !isDirty && <CostSummary summary={costs.summary} currency={costs.currency} roles={costs.values?.roles ?? sheet.roles} />}
        <fieldset className="border-t border-stone-200 pt-3">
            <legend className="pr-4 font-semibold">Client time in minutes</legend>
            <p className="mb-3 text-sm text-slate-600">Split out the client’s share of the owner review. Client review and other recurring work count towards total effort, without a staff cost.</p>
            <div className="grid gap-3 sm:grid-cols-3">
                <NumberField label="Client review" value={sheet.client_review} change={v => set('client_review', v)} max={review?.review} />
                <NumberField label="Other client work" value={sheet.client_other} change={v => set('client_other', v)}
                    max={review && review.delivery + review.rework + review.upkeep} />
                <NumberField label="Client setup" value={sheet.client_setup} change={v => set('client_setup', v)} max={review?.setup} />
            </div>
        </fieldset>
        <div className="space-y-3">
            <h3 className="font-semibold">Staff time by role</h3>
            <p className="text-sm text-slate-600">Allocate the {week.staff} logged minutes once. Include any additional delivery, staff review, corrections and support in Other recurring. Enter all time in minutes.</p>
            {sheet.roles.map((row, i) => <fieldset key={i} className="rounded-xl border border-stone-200 p-3">
                <legend className="px-1 text-sm font-semibold">Role {i + 1}</legend>
                <div className="grid grid-cols-2 items-end gap-3 lg:grid-cols-6">
                    <label className="text-sm font-medium">Role name
                        <input required maxLength={60} className={FIELD + ' mt-1.5'} value={row.name} onChange={event => editRole(i, 'name', event.target.value)} />
                    </label>
                    <NumberField label="Hourly cost" money value={row.rate} change={v => editRole(i, 'rate', v)} />
                    {MINUTES.map(([key, label]) => <NumberField key={key} label={label} value={row[key]} change={v => editRole(i, key, v)} />)}
                </div>
                {sheet.roles.length > 1 && <button type="button" className={LINK + ' mt-3 text-sm'} onClick={() => set('roles', sheet.roles.filter((_, index) => i !== index))}>Remove role {i + 1}</button>}
            </fieldset>)}
            <div className="flex flex-wrap items-center gap-3">
                <button type="button" className={BUTTON} disabled={sheet.roles.length >= 20} onClick={() => set('roles', [...sheet.roles, ROLE])}>Add role</button>
                <div aria-live="polite" className="flex flex-wrap gap-3 text-sm">
                    {targets.map(([label, allocated, total]) => <span key={label} className={allocated === total ? 'text-emerald-800' : 'font-semibold text-amber-900'}>{label} · {allocated} of {total} min</span>)}
                </div>
            </div>
        </div>
        <div>
            <h3 className="font-semibold">Fees and expenses</h3>
            <p className="my-2 text-sm leading-6 text-slate-600">Enter this week’s share of each amount in {costs.currency}, excluding tax. Leave unknown costs blank. Enter zero if there was no expense. Margin needs a positive fee, a rate for each staffed role and both expenses.</p>
            <div className="grid gap-4 lg:grid-cols-2">{BUCKETS.map(([key, label]) => <fieldset key={key}>
                <legend className="mb-2 text-sm font-semibold">{label}</legend>
                <div className="grid grid-cols-3 gap-2">{[['fee', 'Fee'], ['tools', 'Tools'], ['overhead', 'Overhead']].map(([field, name]) =>
                    <NumberField key={field} label={name} money value={sheet[key][field]} change={v => set(key, { ...sheet[key], [field]: v })} />)}</div>
            </fieldset>)}</div>
        </div>
        {Object.keys(errors).length > 0 && <div role="alert" className="rounded-lg bg-red-50 p-3 text-sm text-red-900">
            {Object.values(errors).map((message, i) => <p key={i}>{message}</p>)}
        </div>}
        <button className={PRIMARY} disabled={processing}>{processing ? 'Saving…' : 'Save delivery costs'}</button>
    </form>;
}
