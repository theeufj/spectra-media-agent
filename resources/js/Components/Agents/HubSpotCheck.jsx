import { useState } from 'react';
import { fetchJson } from '@/utils/http';

export default function HubSpotCheck({ business, tool }) {
    const { start, end } = tool.comparison;
    const [expected, setExpected] = useState('');
    const [checking, setChecking] = useState(false);
    const [result, setResult] = useState(null);
    const [error, setError] = useState('');
    async function compare(event) {
        event.preventDefault();
        if (checking || !expected) return;
        setChecking(true);
        setResult(null);
        setError('');
        try {
            setResult(await fetchJson(route('agents.hubspot.compare', business.uuid), {
                method: 'POST', json: { connection: tool.connection, expected, end, timezone: business.timezone },
            }));
        } catch (err) {
            setError(Object.values(err.body?.errors ?? {}).flat()[0] || 'Unable to check HubSpot. Reload the workspace and try again.');
        } finally {
            setChecking(false);
        }
    }
    return <details className="mt-3 rounded-lg bg-stone-50 p-3 text-sm leading-5 text-slate-700">
        <summary className="cursor-pointer font-medium text-brand-darker">Check HubSpot deal count</summary>
        <p className="mt-2">In this HubSpot account, filter all pipelines to closed won deals with a close date
            from <strong>{start} to {end}</strong> ({business.timezone}). Enter the count to compare with a fresh read.</p>
        <form className="mt-3 flex flex-wrap items-end gap-2" onSubmit={compare}>
            <label className="font-medium">Won deals in HubSpot
                <input className="mt-1 block w-40 rounded-lg border-stone-300 text-sm" type="number" required min="0" max="2147483647" step="1"
                    disabled={checking} value={expected} onChange={event => {
                        setExpected(event.target.value);
                        setResult(null);
                        setError('');
                    }} />
            </label>
            <button className="rounded-lg border border-stone-300 bg-white px-3 py-2 font-semibold hover:bg-stone-100 disabled:opacity-50"
                disabled={checking || !expected}>{checking ? 'Checking…' : 'Compare count'}</button>
        </form>
        {error && <p role="alert" className="mt-2 text-red-800">{error}</p>}
        {result && <p role="status" className={'mt-2 font-medium ' + (result.difference ? 'text-amber-900' : 'text-emerald-800')}>
            {result.difference
                ? 'SiteToSpend found ' + result.actual + ' deals (' + Math.abs(result.difference) + (result.difference > 0 ? ' more' : ' fewer') + '). Check the account, filters and time zone.'
                : 'Counts match. Both show ' + result.actual + ' won deals.'}
        </p>}
        <p className="mt-2 text-xs text-slate-600">This private check leaves reports unchanged. It saves no deal records and sends no messages.</p>
    </details>;
}
