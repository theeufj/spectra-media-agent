import { useEffect, useState } from 'react';
import { fetchJson } from '@/utils/http';
import { LINK } from '@/Components/CreativeStudio/StudioControls';

const FIELD = 'block w-full rounded-lg border-stone-300 text-base font-normal focus:border-brand-dark focus:ring-brand-dark';
const LABEL = 'block space-y-2 font-semibold text-slate-800';

export function PaidResults({ url, choose }) {
    const [state, setState] = useState({});
    const [version, refresh] = useState(0);
    useEffect(() => {
        if (!version) return;
        const controller = new AbortController();
        const { signal } = controller;
        setState({ loading: true });
        fetchJson(url, { signal, cache: 'no-store' }).then(data => {
            if (!signal.aborted) setState({ data });
        }).catch(error => {
            if (!signal.aborted) setState({ error: error.status === 422 ? error.body?.message : 'Check your sign-in and Google Ads permissions, then try again.' });
        });
        return () => controller.abort();
    }, [version, url]);
    const { loading, error, data } = state;
    return <section className="space-y-3 rounded-xl bg-stone-50 p-4">
        <button type="button" className={LINK} disabled={loading} onClick={() => refresh(version + 1)}>
            {loading ? 'Checking Google Ads…' : choose ? 'Review the last two weeks' : 'Check campaign experiment'}
        </button>
        {error && <p className="text-amber-900" role="alert">{error}</p>}
        {data && <div role="status" className="space-y-3 text-sm">
            <h4 className="font-semibold">{data.campaign} · {data.status} · {data.currency} {data.budget} per day</h4>
            {data.pending ? <p>Check again on {data.pending} ({data.timezone}) for seven full days after the change.</p> : <>
                <div className="grid gap-3 sm:grid-cols-2">{['before', 'after'].map(key => {
                    const period = data.windows[key];
                    return <div className="rounded-lg bg-white p-3" key={key}>
                        <p className="font-semibold">{period.from} – {period.to}</p>
                        <p>{data.currency} {period.cost} spent</p>
                        <p>{period.clicks} clicks · {period.conversions} conversions</p>
                    </div>;
                })}</div>
                <p className="text-slate-600">Complete days in {data.timezone}. Conversions can arrive late. A before-and-after comparison cannot prove what caused a change.</p>
                <p>{data.recommendation}</p>
                {data.suggest && choose && <button type="button" className={LINK} onClick={() => choose({
                    status: 'BUDGET', daily_budget: data.suggest, hypothesis: 'Reduce spend while checking conversion quality.',
                })}>Use {data.currency} {data.suggest} in the form</button>}
            </>}
        </div>}
    </section>;
}

export function CampaignFields({ field, input, setInput, limits }) {
    const edit = ['BUDGET', 'BID'].includes(input.status);
    return <>
        {limits?.performanceUrl && <PaidResults url={limits.performanceUrl} choose={setInput} />}
        <label className={LABEL}>Campaign change
            <select className={FIELD} required value={input.status || ''} onChange={event => setInput({ status: event.target.value })}>
                <option value="">Select a change</option><option value="PAUSED">Pause</option><option value="ENABLED">Enable</option>
                {limits?.budget_limit && <option value="BUDGET">Change average daily budget</option>}
                {limits?.bid_limit && <option value="BID">Change manual CPC bid</option>}
            </select>
        </label>
        {input.status === 'BUDGET' && <label className={LABEL}>New daily average (up to {limits.currency} {limits.budget_limit})
            <input className={FIELD} inputMode="decimal" required {...field('daily_budget')} />
        </label>}
        {input.status === 'BID' && <label className={LABEL}>Default bid for ad group #{limits.ad_group_id} (up to {limits.currency} {limits.bid_limit})
            <input className={FIELD} inputMode="decimal" required {...field('bid')} />
        </label>}
        {(input.status === 'ENABLED' || edit) && <>
            <label className={LABEL}>Maximum acceptable average daily budget in the account currency
                <input className={FIELD} inputMode="decimal" required {...field('max_daily_budget')} />
            </label>
            <p className="text-sm text-amber-900">This limits the budget setting. Individual days can cost more.</p>
        </>}
        {edit && <label className={LABEL}>Expected result (optional)
            <input className={FIELD} maxLength={200} {...field('hypothesis')} />
            <span className="block text-sm font-normal text-slate-600">Add an expectation to compare seven days before and after this change.</span>
        </label>}
    </>;
}

export function SearchFields({ field, limits, input, setInput }) {
    return <>
        <label className={LABEL}>Campaign name<input className={FIELD} required maxLength={90} {...field('name')} /></label>
        <label className={LABEL}>HTTPS landing page on your website<input type="url" className={FIELD} required {...field('url')} /></label>
        <div className="grid gap-4 sm:grid-cols-2">
            <label className={LABEL}>Start date<input type="date" className={FIELD} required {...field('start')} /></label>
            <label className={LABEL}>End date (up to 31 days)<input type="date" className={FIELD} required {...field('end')} /></label>
            <label className={LABEL}>Average daily budget (up to {limits?.currency} {limits?.budget_limit})
                <input className={FIELD} inputMode="decimal" required {...field('daily_budget')} /></label>
            <label className={LABEL}>Manual CPC bid (up to {limits?.currency} {limits?.bid_limit})
                <input className={FIELD} inputMode="decimal" required {...field('bid')} /></label>
        </div>
        <p className="text-sm text-slate-600">Enter one item per line. Put any required brand wording in the first headline, which is pinned.</p>
        <label className={LABEL}>Exact match keywords (1–20)
            <textarea rows={3} className={FIELD} required maxLength={2000} {...field('keywords')} /></label>
        {limits?.copy?.headlines && !input.headlines && !input.descriptions &&
            <button className={LINK} type="button" onClick={() => setInput({ ...input, headlines: limits.copy.headlines, descriptions: limits.copy.descriptions })}>
                Use the latest copy from Ad Creative Producer
            </button>}
        <label className={LABEL}>Headlines (3–15, up to 30 characters each)
            <textarea rows={4} className={FIELD} required maxLength={600} {...field('headlines')} /></label>
        <label className={LABEL}>Descriptions (2–4, up to 90 characters each)
            <textarea rows={3} className={FIELD} required maxLength={400} {...field('descriptions')} /></label>
        <label className="flex items-start gap-3 font-semibold">
            <input type="checkbox" required checked={!!input.non_political} className="mt-1 rounded text-brand-dark"
                onChange={e => setInput({ ...input, non_political: e.target.checked })} />
            This campaign does not contain EU political advertising.
        </label>
    </>;
}
