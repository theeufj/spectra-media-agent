import { useEffect, useState } from 'react';
import { fetchJson } from '@/utils/http';
import { LINK } from '@/Components/CreativeStudio/StudioControls';

export default function HubSpotDeal({ url, input, onChange }) {
    const [version, setVersion] = useState(0);
    const [result, setResult] = useState({});
    const { data, error } = result.url === url && result.version === version ? result : {};
    const loading = !data && !error;
    useEffect(() => {
        const controller = new AbortController();
        const { signal } = controller;
        fetchJson(url, { signal, cache: 'no-store' }).then(data => {
            if (!Array.isArray(data?.deals) || !data.checked_at) throw new Error();
            if (!signal.aborted) setResult({ url, version, data });
        }).catch(error => {
            if (signal.aborted) return;
            const message = error.status === 422 && error.body?.message ? error.body.message : error.status === 429
                ? 'Please wait a minute before refreshing deals.'
                : 'Could not check HubSpot. Check your connection and agent assignment.';
            setResult({ url, version, error: message });
        });
        return () => controller.abort();
    }, [url, version]);

    return <div className="space-y-3">
        <div className="flex items-center justify-between gap-4">
            <label htmlFor="hubspot-deal" className="font-semibold">Open HubSpot deals</label>
            <button className={LINK} type="button" disabled={loading} onClick={() => { onChange({}); setVersion(version + 1); }}>Refresh deals</button>
        </div>
        <div role="status" className="text-sm text-slate-700">
            {loading && 'Checking open deals…'}
            {error && <p className="text-red-700">{error}</p>}
            {data && <p>Account #{data.portal_id} · Pipeline {data.pipeline_id} · Owner #{data.owner_id}</p>}
            {data && (data.deals.length
                ? 'Up to 30 deals, oldest first. Check the deal in HubSpot before approval. Each task is due 24 hours after preview.'
                : 'No unassigned deals or deals for this owner without a next activity were found.')}
        </div>
        <select id="hubspot-deal" required className="block w-full rounded-lg border-stone-300 focus:border-brand-dark focus:ring-brand-dark"
            value={input.deal_id || ''} onChange={event => {
                const deal = data?.deals.find(row => row.id === event.target.value);
                onChange(deal ? { deal_id: deal.id, action: deal.action } : {});
            }}>
            <option value="">Choose a deal</option>
            {data?.deals.map(row => <option key={row.id} value={row.id}>
                Deal #{row.id} · {row.action === 'assign' ? 'Assign to owner' : 'Create follow-up task for owner'} #{data.owner_id}
            </option>)}
        </select>
    </div>;
}
