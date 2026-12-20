import { useEffect, useRef } from 'react';
import { ArrowDownTrayIcon, PrinterIcon } from '@heroicons/react/24/outline';
import { formatMoney } from './estimate';
import reportStyles from './report.css?inline';

const number = value => value.toLocaleString('en-US', { maximumFractionDigits: 2 });

function costSource({ selected, data }, currency) {
    if (!selected || !data?.cpc_cents || data.currency !== currency) return 'Manually entered click cost';
    if (selected === 'median') return 'Median of the priced Google Ads keywords';
    return 'Google Ads average for “' + selected + '”';
}

function verdict(result) {
    if (result.net_profit_cents < 0) return 'Hold off at this click price';
    if (result.net_profit_cents === 0) return 'No margin for higher costs';
    if (result.sales < 1) return 'Check the budget before testing';
    if (result.scenarios[2].net_profit_cents <= 0) return 'A small test needs a tight limit';
    return 'Consider a limited test';
}

function MonthlyEstimate({ plan, inputs, result, money }) {
    const { budget_cents: budget, profit_cents: gross, lead_rate_bps: lead, close_rate_bps: close } = inputs;
    const breakEvenSales = Math.ceil(budget / gross);
    return <>
        <div className="report-verdict">
            <h3>{verdict(result)}</h3>
            <p>At {money(inputs.cpc_cents)} per click, each sale would cost an estimated {money(result.cost_per_sale_cents)} in ads.
                {' '}You keep {money(gross)} per sale before advertising. You need {number(breakEvenSales)} {breakEvenSales === 1 ? 'sale' : 'sales'} to cover the full {money(budget)} budget.</p>
        </div>
        <dl className="report-metrics">
            {[
                ['Monthly profit after ads', result.net_profit_cents],
                ['Break-even per click', result.break_even_cpc_cents],
                ['Break-even per lead', result.break_even_cpl_cents],
            ].map(([label, value]) => <div key={label}><dt>{label}</dt><dd>{money(value)}</dd></div>)}
        </dl>
        <section>
            <h3>What the estimate assumes</h3>
            <p>{money(budget)} per month at {money(inputs.cpc_cents)} per click · {costSource(plan, inputs.currency)}</p>
            <p>Of {number(result.clicks)} clicks, {lead / 100}% become leads and {close / 100}% of leads buy.
                {' '}That works out to {number(result.leads)} leads at {money(result.cost_per_lead_cents)} each and {number(result.sales)} sales per month on average.</p>
            <p className="report-note">The calculator starts with example figures for budget, conversion rates and gross profit. Check them against your records before spending.</p>
        </section>
        <section>
            <h3>If click costs change</h3>
            <p className="report-note">The middle row uses your click price. The other rows model a 20% change in either direction, rounded to the nearest cent.</p>
            <table aria-label="Profit scenarios">
                <thead><tr><th>Per click</th><th>Leads</th><th>Sales</th><th>Profit after ads</th></tr></thead>
                <tbody>{result.scenarios.map((row, i) => (
                    <tr key={i} className={i === 1 ? 'report-current' : ''}>
                        <td>{money(row.cpc_cents)}</td><td>{number(row.leads)}</td>
                        <td>{number(row.sales)}</td><td>{money(row.net_profit_cents)}</td>
                    </tr>
                ))}</tbody>
            </table>
            <p className="report-note">Profit after ads uses unrounded expected sales multiplied by gross profit per sale, less the full ad budget. It excludes overheads and fees. Actual results will vary.</p>
        </section>
    </>;
}

function SearchReview({ plan: { data, brief }, inputs, result, money }) {
    if (!data?.keywords.length) return <section>
        <h3>Check search demand</h3>
        <p>We have no keyword data for this offer and location. The estimate uses your own click cost. Check search volume and prices for “{brief.service}” in {brief.market} before committing a budget.</p>
    </section>;

    const prices = data.keywords.filter(row => row.cpc_cents !== null).sort((a, b) => a.cpc_cents - b.cpc_cents);
    const lowest = prices[0];
    const limit = result.break_even_cpc_cents;
    const comparable = inputs.currency === data.currency;
    const within = comparable ? prices.filter(row => row.cpc_cents <= limit) : [];
    // Flag an obvious wording mismatch without claiming to classify search intent.
    const terms = brief.service.match(/[\p{L}\p{N}]{4,}/gu) || [];
    const overlap = data.keywords.some(row => terms.some(word => row.keyword.toLowerCase().includes(word.toLowerCase())));

    return <section>
        <h3>Searches in {data.location}</h3>
        <p className="report-note">Google Ads Keyword Planner · English · {data.currency}. Monthly searches are 12-month averages. Historical click costs can differ from live prices.</p>
        <table aria-label="Historical keyword prices">
            <thead><tr><th>Keyword</th><th>Monthly searches</th><th>Avg. click cost</th></tr></thead>
            <tbody>{data.keywords.map(row => <tr key={row.keyword}>
                <td>{row.keyword}</td><td>{number(row.monthly_searches)}</td>
                <td>{row.cpc_cents === null ? 'Unavailable' : formatMoney(data.currency, row.cpc_cents, true)}</td>
            </tr>)}</tbody>
        </table>
        <p>{!lowest ? 'Google supplied search volumes only. Verify prices before budgeting.'
            : !comparable ? 'Keyword prices are in ' + data.currency + '. Your estimate uses ' + inputs.currency + '. No currency conversion or price comparison was made.'
            : within.length ? <>Google shows {within.length} of {prices.length} priced searches at or below your {money(limit)} break-even limit. The lowest is “{lowest.keyword}” at {money(lowest.cpc_cents)}.</>
            : <>Even the cheapest search with a price, “{lowest.keyword}” at {money(lowest.cpc_cents)}, is {money(lowest.cpc_cents - limit)} above your break-even click cost.</>}</p>
        {!!terms.length && !overlap && <p><strong>Check the match.</strong> None of these searches mentions “{terms.at(-1)}”. Try a more specific description of “{brief.service}” and check whether the searcher wants your product.</p>}
    </section>;
}

function SpendingRule({ inputs, result, money }) {
    if (result.net_profit_cents <= 0) {
        return <><strong>Hold spending.</strong> {result.break_even_cpc_cents > 0
            ? <>Look for relevant clicks below {money(result.break_even_cpc_cents)} or verify a higher gross profit per sale. Recalculate before testing. A larger budget alone won’t improve the return per click.</>
            : 'At these rates, even a one-cent click costs more than you earn. Verify the margin and conversion rates first.'}</>;
    }
    if (result.sales < 1) {
        return <><strong>Check volume.</strong> Your budget buys less than one expected sale per month. Verify demand and test a lower click cost before committing to a longer trial.</>;
    }
    const checkpoint = Math.min(inputs.budget_cents, result.cost_per_sale_cents);
    return <><strong>Set a checkpoint.</strong> If you test, review the first {money(checkpoint)} of spend. Pause if it produces no paid sales after your usual sales cycle or if leads cost more than {money(result.break_even_cpl_cents)} each.</>;
}

function NextSteps({ plan: { brief }, inputs, result, money }) {
    return <section>
        <h3>What to do next</h3>
        <ol>
            <li><strong>Check intent.</strong> Keep searches from buyers looking for “{brief.service}” in {brief.market}. Remove unrelated searches even when the clicks are cheap.</li>
            <li><strong>Verify the conversion path.</strong> Make the offer easy to find on {brief.website}. Submit a test enquiry on mobile and confirm it appears once. Track which enquiries turn into paying customers.</li>
            <li><SpendingRule inputs={inputs} result={result} money={money} /></li>
        </ol>
    </section>;
}

// The offline copy contains only the rendered report. Keep the form, signed
// lookup URLs, scripts and the sample iframe out of the downloaded document.
function downloadReport(content) {
    const file = new Blob([
        '<!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">',
        '<title>Google Ads profitability report</title><style>', reportStyles, '</style><body>',
        content.outerHTML, '</body></html>',
    ], { type: 'text/html;charset=utf-8' });
    const link = document.createElement('a');
    const href = URL.createObjectURL(file);
    link.href = href;
    link.download = 'Google-Ads-profitability-report.html';
    link.click();
    setTimeout(() => URL.revokeObjectURL(href), 30000);
}

export default function ProfitabilityReport({ plan, state: { inputs, result }, close }) {
    const content = useRef(null);
    const { website, service, market } = plan.brief;
    const date = new Date().toLocaleDateString('en-GB', { day: 'numeric', month: 'short', year: 'numeric' });
    const money = cents => formatMoney(inputs.currency, cents, true);
    const details = { plan, inputs, result, money };
    useEffect(() => {
        content.current.focus({ preventScroll: true });
        content.current.parentElement.scrollIntoView?.({ block: 'start' });
    }, []);

    return <div id="report-view" className="mx-auto scroll-mt-3 max-w-[860px] px-3 pb-10 sm:px-6">
        <style>{reportStyles}</style>
        <div className="mb-3 flex flex-wrap items-center justify-between gap-2 text-sm font-semibold">
            <a href="#numbers" onClick={close} className="inline-flex min-h-11 items-center text-brand-darker underline underline-offset-4">Edit numbers</a>
            <div className="flex flex-wrap items-center gap-2">
                <button type="button" className="inline-flex min-h-11 items-center gap-2 rounded-xl border border-stone-300 bg-white px-3" onClick={() => downloadReport(content.current)}>
                    <ArrowDownTrayIcon aria-hidden className="h-4 w-4" /> Save offline
                </button>
                <button type="button" onClick={() => window.print()} className="inline-flex min-h-11 items-center gap-2 rounded-xl bg-brand-dark px-3 text-white hover:bg-brand-darker">
                    <PrinterIcon aria-hidden className="h-4 w-4" /> Print or save PDF
                </button>
            </div>
        </div>
        <article id="profitability-report" ref={content} tabIndex={-1} aria-labelledby="profitability-title">
            <div className="report-sheet">
                <header><strong>sitetospend</strong><span>Free automated report · {date} · 1 of 2</span></header>
                <h2 id="profitability-title">Google Ads profitability report</h2>
                <p><strong>{website}</strong> · {service} · {market} · {inputs.currency}</p>
                <MonthlyEstimate {...details} />
            </div>
            <div className="report-sheet">
                <header><strong>sitetospend</strong><span>{website} · {inputs.currency} · 2 of 2</span></header>
                <h2>Search demand and next steps</h2>
                <SearchReview {...details} />
                <NextSteps {...details} />
                <footer>Site to Spend · Automated estimate based on calculator inputs. No human review or ad purchase.</footer>
            </div>
        </article>
    </div>;
}
