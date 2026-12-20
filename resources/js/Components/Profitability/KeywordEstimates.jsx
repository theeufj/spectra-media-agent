import { useEffect, useRef, useState } from 'react';
import { CheckIcon, ArrowPathIcon } from '@heroicons/react/24/outline';
import { formatMoney, symbols, toForm } from './estimate';

const isPrice = price => Number.isSafeInteger(price) && price > 0 && price <= 1000000;
const amount = cents => isPrice(cents) ? (cents / 100).toFixed(2) : '';

export const fitLabels = { direct: 'Full offer', platform: 'Same platform', category: 'Same category' };
const fitOrder = ['direct', 'platform', 'category'];

export function comparisonGroup({ selected, data }) {
    const fit = selected === 'median' ? data?.basis : data?.keywords.find(row => row.keyword === selected)?.fit;
    return fit && fit !== 'direct' ? fit : null;
}

// Only one group can set the starting price. Never mix a price for the
// whole offer with searches covering just the platform or product category.
function validatedPlan(plan) {
    if (!plan || !Object.hasOwn(symbols, plan.currency) || typeof plan.location !== 'string' || !plan.location
        || !Array.isArray(plan.keywords) || plan.keywords.length > 6) return null;

    const legacy = !Object.hasOwn(plan, 'basis') && plan.keywords.every(row => row && !Object.hasOwn(row, 'fit'));
    const keywords = legacy ? plan.keywords.map(row => ({ ...row, fit: 'direct' })) : plan.keywords;
    if (!keywords.every(row => row && fitOrder.includes(row.fit) && typeof row.keyword === 'string' && row.keyword.trim()
        && Number.isSafeInteger(row.monthly_searches) && row.monthly_searches > 0
        && (row.cpc_cents === null || isPrice(row.cpc_cents)))) return null;

    const priced = keywords.filter(row => row.cpc_cents !== null);
    const basis = fitOrder.find(fit => priced.some(row => row.fit === fit)) ?? null;
    if (!legacy && plan.basis !== basis) return null;
    const prices = priced.filter(row => row.fit === basis).map(row => row.cpc_cents).sort((a, b) => a - b);
    const middle = (prices.length - 1) / 2;
    const median = prices.length ? Math.round((prices[Math.floor(middle)] + prices[Math.ceil(middle)]) / 2) : null;
    return plan.cpc_cents === median ? { ...plan, keywords, basis } : null;
}

// Never carry a previous site's cost into a new estimate. Keep any budget,
// margin and rates the visitor has entered, even after a failed lookup.
export function useKeywordEstimates(lookup, setValues, example) {
    const [plan, setPlan] = useState({});
    const pending = useRef(null);
    const fixedCurrency = useRef(false);
    useEffect(() => () => pending.current?.abort(), []);

    function edit() {
        pending.current?.abort();
        pending.current = null;
        setPlan({});
        setValues(values => ({ ...values, cpc_cents: '' }));
    }

    async function confirm(brief, task, page) {
        pending.current?.abort();
        const controller = new AbortController();
        pending.current = controller;
        const timer = setTimeout(() => controller.abort(), 25000);
        setPlan({ brief, task, page, busy: true });
        setValues(values => ({ ...values, cpc_cents: '' }));
        try {
            const response = await lookup(brief, controller.signal);
            if (pending.current !== controller || controller.signal.aborted) return;
            const data = validatedPlan(response);
            if (!data) {
                setPlan({ brief, task, page, reason: response?.reason || 'unavailable' });
                return;
            }
            const adopt = !fixedCurrency.current;
            setValues(values => {
                const currency = adopt ? data.currency : values.currency;
                return { ...values, currency, cpc_cents: currency === data.currency ? amount(data.cpc_cents) : '' };
            });
            setPlan({ brief, task, page, data, selected: 'median' });
        } catch (error) {
            if (pending.current !== controller) return;
            setPlan({ brief, task, page, reason: error.status === 429 ? 'limited' : error.reason || 'unavailable' });
        } finally {
            clearTimeout(timer);
            if (pending.current === controller) {
                pending.current = null;
                if (controller.signal.aborted) setPlan({ brief, task, page, reason: 'timeout' });
            }
        }
    }

    function update(key, value) {
        if (['currency', 'profit_cents', 'budget_cents'].includes(key)) fixedCurrency.current = true;
        if (key === 'currency' || key === 'cpc_cents') setPlan(old => ({ ...old, selected: null }));
        setValues(old => ({ ...old, [key]: value, ...(key === 'currency' ? { cpc_cents: '' } : {}) }));
    }

    function choose(id, cents) {
        if (!isPrice(cents)) return;
        setValues(old => old.currency === plan.data.currency ? { ...old, cpc_cents: amount(cents) } : old);
        setPlan(old => ({ ...old, selected: id }));
    }

    function reset() {
        fixedCurrency.current = false;
        setValues({ ...toForm(example), currency: plan.data?.currency ?? example.currency, cpc_cents: amount(plan.data?.cpc_cents) });
        setPlan(old => ({ ...old, selected: 'median' }));
    }

    return { plan, edit, confirm, update, choose, reset };
}

const problems = {
    expired: 'Reload the page to refresh your Google Ads lookup.',
    location: 'We couldn’t match that location to one Google Ads market. Try a city with its country, or use a country name.',
    details: 'Use a short product or service name and a city or country.',
    website: 'We couldn’t verify the public website. Check the address and try again.',
    limited: 'Please wait a minute before checking more keywords.',
    timeout: 'Google took too long to respond. Try again or enter your own cost per click.',
    unavailable: 'Keyword estimates are unavailable right now. Try again or enter your own cost per click.',
};

export default function KeywordEstimates({ planner, currency }) {
    const { plan: { data, brief, busy, selected, reason }, confirm, choose } = planner;
    if (!brief) return null;
    if (busy) return (
        <div role="status" className="mt-5 flex items-center justify-center gap-2 py-4 font-medium text-stone-700">
            <ArrowPathIcon className="h-5 w-5 shrink-0 animate-spin" aria-hidden />
            Checking Google Ads for your offer…
        </div>
    );
    if (!data?.keywords.length) return (
        <div role="status" className="mt-4 rounded-xl bg-amber-50 p-4 text-sm leading-6 text-stone-800">
            <p>{data ? 'No matching keywords with search volume were available for ' + data.location + '. Try a broader service or area.' : (problems[reason] || problems.unavailable)}</p>
            <p className="mt-1">You can edit your details above or enter a click cost below.</p>
            {!data && ['limited', 'timeout', 'unavailable'].includes(reason) &&
                <button onClick={() => confirm(brief, planner.plan.task, planner.plan.page)} className="mt-2 min-h-11 font-bold text-brand-darker underline">Try Google Ads again</button>}
        </div>
    );

    const mismatch = currency !== data.currency;
    const price = cents => formatMoney(data.currency, cents, true);
    const priced = data.keywords.filter(row => row.fit === data.basis && row.cpc_cents !== null).length;
    const comparison = data.basis && data.basis !== 'direct';
    const source = {
        direct: 'matching the full offer',
        platform: 'for the same platform without a specific role',
        category: 'for the same role without a specific platform',
    };

    function selectionNote() {
        if (!priced) return 'Google didn’t provide click costs for these keywords. Enter a cost below or try a broader area.';
        if (mismatch) return 'Switch the calculator to ' + data.currency + ' to use these prices. No currency conversion is applied.';
        if (selected === 'median') {
            const count = priced === 1 ? '1 priced search' : priced + ' priced searches';
            return 'The median uses only ' + count + ' ' + source[data.basis] + '. Tap a price to try one keyword.';
        }
        if (!selected) return 'Using your own click cost. Tap a price to use it in the calculator.';
        const fit = data.keywords.find(row => row.keyword === selected)?.fit;
        return 'Using the price for “' + selected + '”. ' + (fit === 'direct' ? 'You can change it below.' : 'This is a comparison only.');
    }

    function choice(id, cents, label) {
        const active = id === selected && !mismatch;
        return (
            <button type="button" disabled={mismatch} aria-pressed={active} onClick={() => choose(id, cents)}
                aria-label={'Use ' + price(cents) + ' for ' + label}
                className={'inline-flex min-h-11 items-center justify-center gap-1 whitespace-nowrap rounded-xl border px-2 text-sm font-bold tabular-nums disabled:opacity-60 sm:px-3 ' +
                    (active ? 'border-brand-dark bg-[#fff4ed] text-brand-darker' : 'border-stone-300 bg-white text-stone-800 hover:border-brand-dark')}>
                {active && <CheckIcon aria-hidden className="h-4 w-4 shrink-0 max-[360px]:hidden" strokeWidth={2.5} />}
                {id === 'median' ? (active ? 'Using median' : 'Use median') : price(cents)}
            </button>
        );
    }
    return (
        <section id="keyword-estimates" aria-labelledby="keyword-title" className="mt-6 border-t border-stone-200 pt-5">
            <p className="text-xs font-bold uppercase tracking-wider text-brand-darker">Google Ads Keyword Planner</p>
            <h2 id="keyword-title" className="mt-1 text-2xl font-bold tracking-tight [overflow-wrap:anywhere]">Searches in {data.location}</h2>
            <p className="mt-1 text-sm text-stone-600">Historical data · Google Search · English · {data.currency}</p>
            {comparison && <p className="mt-3 rounded-xl bg-amber-50 p-3 text-sm leading-5 text-amber-950 [overflow-wrap:anywhere]">
                <strong>No price for the full offer.</strong> Google didn’t return a click cost for “{brief.service}” in {data.location}. These searches are for comparison only.
            </p>}
            {priced > 0 && <div className="my-4 flex flex-wrap items-center justify-between gap-3 rounded-2xl bg-stone-50 px-4 py-3">
                <div>
                    <p className="text-sm font-medium text-stone-600">{comparison ? 'Comparison median' : 'Median click cost'} · {fitLabels[data.basis]}</p>
                    <p id="google-median" className="mt-1 text-3xl font-bold tracking-tight">{price(data.cpc_cents)}</p>
                </div>
                {choice('median', data.cpc_cents, 'the median')}
            </div>}
            <p role="status" className="mt-3 text-sm leading-5 text-stone-700 [overflow-wrap:anywhere]">
                {selectionNote()}
            </p>
            <table className="mt-3 w-full table-fixed text-sm">
                <thead className="text-left text-xs text-stone-600">
                    <tr><th className="pb-2 font-medium">Keyword</th><th className="w-[23%] pb-2 text-right font-medium">Monthly searches</th>
                        <th className="w-[35%] pb-2 text-right font-medium sm:w-[28%]">Avg. click cost</th></tr>
                </thead>
                <tbody>{data.keywords.map(row => (
                    <tr key={row.keyword} className="border-t border-stone-200">
                        <th scope="row" className="py-3 pr-1 text-left font-medium [overflow-wrap:anywhere]">
                            <span data-keyword="">{row.keyword}</span>
                            <span className="mt-0.5 block text-xs font-normal text-stone-600">{fitLabels[row.fit]}</span>
                        </th>
                        <td className="text-right tabular-nums">{row.monthly_searches.toLocaleString('en-US')}</td>
                        <td className="py-1.5 text-right">{row.cpc_cents ? choice(row.keyword, row.cpc_cents, row.keyword) : <span aria-label="Price unavailable">—</span>}</td>
                    </tr>
                ))}</tbody>
            </table>
            <p className="mt-3 text-xs leading-5 text-stone-600">Monthly searches use the past 12 months. Click costs are historical averages for these searches. Your campaign may pay more or less. Data can be up to 24 hours old.</p>
            <a href="#numbers" className="mt-3 inline-flex min-h-11 items-center font-semibold text-brand-darker underline underline-offset-4">Check profitability ↓</a>
        </section>
    );
}
