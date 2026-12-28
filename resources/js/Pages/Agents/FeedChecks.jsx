import React, { useState } from 'react';
import { bookingDayExample } from '@/utils/bookingDay';
import { fetchJson } from '@/utils/http';

const input = 'mt-1 block w-full rounded-md border-stone-300 text-sm font-normal';
const button = 'rounded-lg border border-stone-300 bg-white px-4 py-2 text-sm font-semibold hover:bg-stone-50 disabled:opacity-50';
const card = 'mt-3 rounded-lg border border-stone-200 bg-white p-4 text-sm';
const measures = {
    provider: { net_cents: 'Net sales', gross_cents: 'Gross sales', refunded_cents: 'Refunds', orders: 'Confirmed orders', pending: 'Pending records', cancelled: 'Cancelled records' },
    website: { enquiries: 'Enquiries', bookings: 'Bookings' },
    performance: { spend_cents: 'Ad spend' },
};
const samples = {
    provider: { reference: 'Order01', status: 'confirmed', amount_cents: 10000, refunded_cents: 2500, source: 'search' },
    website: { event_id: 'Event01', reference: 'Order01', kind: 'enquiry', source: 'search' },
    performance: { source: 'search', clicks: 10, conversions: 1, spend_cents: 2500 },
};
const example = (kind, day) => JSON.stringify(kind === 'booking_day' ? bookingDayExample(day, 'AUD') : { day, revision: 1, rows: [samples[kind]] }, null, 2);
const date = value => new Date(value).toLocaleString(undefined, { dateStyle: 'medium', timeStyle: 'short' });

function useCheck(business, name) {
    const [state, set] = useState({});
    const check = async json => {
        set({ pending: true });
        try {
            const result = await fetchJson(route(name, business.uuid), { method: 'POST', json });
            if (!result || typeof result !== 'object') throw new Error('Unexpected response.');
            set({ result });
        } catch (error) {
            const message = Object.values(error.body?.errors ?? {}).flat()[0];
            set({ error: message || (error.status === 413
                ? 'Use a sample of 2 MB or less.'
                : 'Could not finish this check. Reload the workspace and try again.') });
        }
    };
    return { ...state, check, clear: () => set({}) };
}

function Results({ report, label, kinds }) {
    const { comparison, missing } = report;
    const gaps = Object.entries(missing).map(([key, count]) => kinds[key] + ' (' + count + ')');
    return <div className="mt-4 space-y-3" role="status">
        <p className="text-xs text-slate-600">Checked {date(report.checked)}. Run again after any corrections.</p>
        {!!gaps.length && <p className="text-amber-900">Missing feed days · {gaps.join(', ')}. Totals for the affected feeds remain unknown until all days are supplied.</p>}
        {comparison && <div className={'rounded-lg p-3 ' + (comparison.status === 'match'
            ? 'bg-emerald-50 text-emerald-900' : 'bg-amber-50 text-amber-900')}>
            <strong>{label} · {{ match: 'Totals match', difference: 'Difference found', unknown: 'Cannot compare yet' }[comparison.status]}</strong>
            <p>Source total {comparison.control} · Feed total {comparison.observed ?? 'unknown'}</p>
            {comparison.status === 'difference' && <p>Feed minus source {comparison.difference}. Check the selected accounts, dates and revisions.</p>}
        </div>}
        <dl className="grid gap-x-5 sm:grid-cols-2">
            {report.metrics.map(metric => <div key={metric.label} className="flex justify-between gap-2 border-t border-stone-100 py-2">
                <dt className="text-slate-600">{metric.label}</dt><dd className="text-right font-semibold tabular-nums">{metric.value}</dd>
            </div>)}
        </dl>
        <p className="text-xs leading-5 text-slate-600">{report.summary}
            {report.metrics.some(m => m.label === 'Enquiries without an order') && ' Unmatched counts use anonymous references. A lead or booking must precede or coincide with its order during the selected week.'}
            {report.metrics.some(m => m.label === 'Matched ROAS') && ' Matched ROAS divides net sales with matching source and campaign codes by all selected ad spend. Missing tags or zero spend can leave return unknown. Matching alone does not prove an ad caused a sale.'}</p>
    </div>;
}

export function CompareFeeds({ business, access, kinds }) {
    const { sources, selection, lastClosedDay, timezone, version } = access;
    const selected = sources.filter(s => selection.includes(s.uuid));
    const currency = selected[0].currency;
    const options = Object.assign({}, ...Object.keys(measures).filter(kind => selected.some(s => s.kind === kind)).map(kind => measures[kind]));
    const [end, setEnd] = useState(lastClosedDay);
    const [measure, setMeasure] = useState(Object.keys(options)[0]);
    const [control, setControl] = useState('');
    const { pending, check, error, result, clear } = useCheck(business, 'agents.feeds.compare');
    return <details className={card}>
        <summary className="cursor-pointer font-semibold text-brand-dark">Compare seven days with your records</summary>
        <p className="mt-3 text-slate-600">Use the same seven complete days in {timezone} for {selected.map(s => s.name).join(', ')}. This checks the saved feeds privately without running agents.</p>
        {options.enquiries && !options.net_cents && <p className="mt-1 text-slate-600">These are lead counts. Calculating return on ad spend requires confirmed sales and ad costs.</p>}
        <form onSubmit={e => { e.preventDefault(); check({ version, end, currency, measure, control: control || null }); }}>
            <fieldset disabled={pending} className="my-3 grid gap-3 sm:grid-cols-3" onChange={clear}>
                <label className="min-w-0 font-medium">Week ending
                    <input type="date" className={input} required min="1970-01-07" max={lastClosedDay} value={end} onChange={e => setEnd(e.target.value)} />
                </label>
                <label className="min-w-0 font-medium">Measure
                    <select className={input} value={measure} onChange={e => { setMeasure(e.target.value); setControl(''); }}>
                        {Object.entries(options).map(([id, title]) => <option key={id} value={id}>{title}</option>)}
                    </select>
                </label>
                <label className="min-w-0 font-medium">Source total {measure.endsWith('_cents') && '(' + currency + ')'}
                    <input className={input} type="text" inputMode={measure.endsWith('_cents') ? 'decimal' : 'numeric'}
                        value={control} placeholder="Optional" maxLength={18} onChange={e => setControl(e.target.value)} />
                </label>
            </fieldset>
            <button disabled={pending} className={button}>{pending ? 'Checking…' : control ? 'Compare totals' : 'Check saved totals'}</button>
        </form>
        {error && <p role="alert" className="mt-3 text-red-800">{error}</p>}
        {result && <Results report={result} label={options[measure]} kinds={kinds} />}
    </details>;
}

export function SampleDay({ business, day, kinds }) {
    const [kind, setKind] = useState('provider');
    const [sample, setSample] = useState(() => example('provider', day));
    const { pending, check, error, result, clear } = useCheck(business, 'agents.feeds.sample');
    return <details className={card}>
        <summary className="cursor-pointer font-semibold text-brand-dark">Test a daily feed sample</summary>
        <p className="mt-3 text-slate-600">Check the format of one closed day without importing or saving it. Use anonymous IDs and integer cents. Leave out names, contact details and tokens.</p>
        <form onSubmit={e => { e.preventDefault(); check({ kind, sample }); }}>
            <fieldset disabled={pending} className="my-3 space-y-3" onChange={clear}>
                <label className="block font-medium">Sample format
                    <select className={input} value={kind} onChange={e => {
                        if (sample === example(kind, day)) setSample(example(e.target.value, day));
                        setKind(e.target.value);
                    }}>
                        <option value="booking_day">CRM or bookings with website events</option>
                        {Object.entries(kinds).map(([id, title]) => <option key={id} value={id}>{title}</option>)}
                    </select>
                </label>
                {kind === 'booking_day' && <p className="text-slate-600">Match both feed currencies. Send actual website events separately from the provider’s records. A blank list confirms zero activity. The sample checks the format only.</p>}
                <label className="block font-medium">Daily JSON
                    <textarea className={input + ' font-mono'} required spellCheck={false} autoComplete="off" rows={8}
                        value={sample} onChange={e => setSample(e.target.value)} />
                </label>
            </fieldset>
            <button className={button} disabled={pending}>{pending ? 'Checking…' : 'Check sample'}</button>
            <button className="ml-4 font-semibold text-brand-dark" type="button" disabled={pending}
                onClick={() => { clear(); setSample(example(kind, day)); }}>Load example</button>
        </form>
        {error && <p role="alert" className="mt-3 text-red-800">{error}</p>}
        {result && <p role="status" className="mt-3 text-emerald-800">Valid format for {result.day} · Revision {result.revision} · {result.provider != null
            ? result.currency + ' · ' + result.provider + (result.provider === 1 ? ' provider row · ' : ' provider rows · ') + result.website + (result.website === 1 ? ' website event' : ' website events')
            : result.count + (result.count === 1 ? ' row' : ' rows')}. Nothing was imported.</p>}
    </details>;
}
