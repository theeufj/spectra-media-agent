import { useEffect, useRef } from 'react';
import { ArrowDownTrayIcon, PrinterIcon } from '@heroicons/react/24/outline';
import { breakEvenRequirements } from './calculate';
import { comparisonGroup, fitLabels } from './KeywordEstimates';
import { formatMoney } from './estimate';
import reportStyles from './report.css?inline';

const number = value => value.toLocaleString('en-US', { maximumFractionDigits: 2 });

function costSource({ selected, data }, currency) {
    if (!selected || !data?.cpc_cents || data.currency !== currency) return 'Manually entered click cost';
    if (selected === 'median') {
        if (data.basis === 'direct') return 'Median of full-offer searches';
        const count = data.keywords.filter(row => row.fit === data.basis && row.cpc_cents).length;
        return 'Comparison only · Median of ' + count + ' ' + (data.basis === 'platform' ? 'same-platform' : 'same-category') + (count === 1 ? ' price' : ' prices');
    }
    return 'Google Ads average for “' + selected + '”';
}

function verdict(result, comparison) {
    if (result.net_profit_cents < 0) return 'Hold off at this click price';
    if (result.net_profit_cents === 0) return 'No margin for higher costs';
    if (comparison) return 'Verify the click price before spending';
    if (result.sales < 1) return 'Check the budget before testing';
    if (result.scenarios[2].net_profit_cents <= 0) return 'A small test needs a tight limit';
    return 'Consider a limited test';
}

function BreakEvenTargets({ inputs, money }) {
    const minimum = breakEvenRequirements(inputs);
    const percent = rate => rate > 10000 ? 'Over 100% (impossible)' : number(rate / 100) + '%';
    return <section>
        <h3>What would cover the ad spend?</h3>
        <p className="report-note">Each row changes just one assumption at {money(inputs.cpc_cents)} per click. Compare the minimum with your actual sales records.</p>
        <table aria-label="Break-even requirements">
            <thead><tr><th>Business metric</th><th>Assumed</th><th>Minimum</th></tr></thead>
            <tbody>{[
                ['Gross profit per sale', 'profit_cents', money],
                ['Clicks to leads', 'lead_rate_bps', percent],
                ['Leads to sales', 'close_rate_bps', percent],
            ].map(([label, field, format]) => (
                <tr key={field}><td>{label}</td><td>{format(inputs[field])}</td><td>{format(minimum[field])}</td></tr>
            ))}</tbody>
        </table>
    </section>;
}

function MonthlyEstimate({ plan, inputs, result, money, comparison }) {
    const { budget_cents: budget, profit_cents: gross, lead_rate_bps: lead, close_rate_bps: close } = inputs;
    const breakEvenSales = Math.ceil(budget / gross);
    return <>
        <div className="report-verdict">
            <h3>{verdict(result, comparison)}</h3>
            {comparison && <p><strong>Comparison only.</strong> This search group omits {comparison === 'platform' ? 'the specific role' : 'the platform'} in “{plan.brief.service}”. Your actual price is unknown.</p>}
            <p>At {money(inputs.cpc_cents)} per click, each sale would cost an estimated {money(result.cost_per_sale_cents)} in ads.
                {' '}Your assumed gross profit is {money(gross)} per sale. You need {number(breakEvenSales)} {breakEvenSales === 1 ? 'sale' : 'sales'} to cover the full {money(budget)} budget.</p>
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
            <p className="report-note">Budget, conversion rates and profit start as examples. For subscriptions, use gross profit over a payback period you can afford, after service costs and cancellations.</p>
        </section>
        <BreakEvenTargets inputs={inputs} money={money} />
        <section>
            <h3>If click costs change</h3>
            <p className="report-note">The middle row is your scenario. Other rows vary the click cost by 20%.</p>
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

function SearchReview({ plan: { data, brief, selected }, inputs, result, money }) {
    if (!data?.keywords.length) return <section>
        <h3>Check search demand</h3>
        <p>We have no keyword data for this offer and location. The estimate uses your own click cost. Check search volume and prices for “{brief.service}” in {brief.market} before committing a budget.</p>
    </section>;

    const prices = data.keywords.filter(row => row.cpc_cents !== null).sort((a, b) => a.cpc_cents - b.cpc_cents);
    const comparable = inputs.currency === data.currency;
    const lowest = prices.find(row => row.fit === data.basis);
    const used = prices.filter(row => comparable && (selected === 'median' ? row.fit === data.basis : row.keyword === selected));
    const searches = used.reduce((sum, row) => sum + row.monthly_searches, 0);
    const clicks = Math.ceil(inputs.budget_cents / inputs.cpc_cents);
    const limit = result.break_even_cpc_cents;
    const direct = data.basis === 'direct';

    return <section>
        <h3>Searches in {data.location}</h3>
        <p className="report-note">Google Ads Keyword Planner · English · {data.currency}. Monthly searches are 12-month averages. Click prices are historical.</p>
        {prices.length > 0 && !direct && <p><strong>No price for the full offer.</strong> Google supplied no usable click cost for “{brief.service}”. Use these related searches only as price comparisons.</p>}
        <table aria-label="Historical keyword prices">
            <thead><tr><th>Keyword and fit</th><th>Monthly searches</th><th>Avg. click cost</th></tr></thead>
            <tbody>{data.keywords.map(row => {
                const included = used.includes(row);
                return <tr key={row.keyword} className={included ? 'report-current' : ''}>
                    <td>{row.keyword}<small>{fitLabels[row.fit]}{included ? ' · Used in estimate' : ''}</small></td>
                    <td>{number(row.monthly_searches)}</td>
                    <td>{row.cpc_cents === null ? 'Unavailable' : formatMoney(data.currency, row.cpc_cents, true)}</td>
                </tr>;
            })}</tbody>
        </table>
        {searches > 0 && <div className="report-demand">
            <strong>Could you spend {money(inputs.budget_cents)} a month?</strong>
            <p>At {money(inputs.cpc_cents)} per click, you’d need about {number(clicks)} {clicks === 1 ? 'click' : 'clicks'}.
                {' '}The highlighted {used.length === 1 ? 'term has' : 'terms total'} about {number(searches)} searches per month before overlap.
                {' '}{inputs.budget_cents * 2 >= searches * inputs.cpc_cents
                    ? 'Spending the full budget would require clicks from at least half of these searches. Verify demand first.'
                    : 'Check what share of those searches actually turns into clicks before relying on the full budget.'}</p>
        </div>}
        {!lowest ? <p>Google supplied search volumes only. Verify prices before budgeting.</p>
            : !comparable ? <p>Keyword prices are in {data.currency}. Your estimate uses {inputs.currency}. No currency conversion or price comparison was made.</p>
            : <p><strong>{direct ? 'Lowest full-offer price' : 'Cheapest comparison in the closest group'}</strong> · “{lowest.keyword}” at {money(lowest.cpc_cents)} per click.
                {' '}At your conversion rates, that requires {money(breakEvenRequirements(inputs, lowest.cpc_cents).profit_cents)} gross profit per sale
                {lowest.cpc_cents > limit ? <>, with clicks {money(lowest.cpc_cents - limit)} above your break-even limit.</> : <> and leaves {money(limit - lowest.cpc_cents)} per click before you hit break-even.</>}</p>}
    </section>;
}

function SpendingRule({ inputs, result, money, comparison }) {
    if (result.net_profit_cents <= 0 || comparison || result.sales < 1) {
        return <><strong>Hold spending.</strong> {result.break_even_cpc_cents > 0
            ? <>Verify that relevant clicks can cost less than {money(result.break_even_cpc_cents)} and that leads can cost less than {money(result.break_even_cpl_cents)}. If either fails, revisit the offer or margins before raising the budget.</>
            : 'At these rates, even a one-cent click costs more than you earn. Verify the margin and conversion rates first.'}</>;
    }
    const checkpoint = Math.min(inputs.budget_cents, result.cost_per_sale_cents);
    return <><strong>Set a checkpoint.</strong> If you test, review the first {money(checkpoint)} of spend. Pause if it produces no paid sales after your usual sales cycle or if leads cost more than {money(result.break_even_cpl_cents)} each.</>;
}

function NextSteps({ plan: { brief, data, task }, ...details }) {
    const hasRelated = data?.keywords.some(row => row.fit !== 'direct');
    const primary = data?.keywords.find(row => row.fit === 'direct' && row.cpc_cents);
    return <section>
        <h3>What to do before buying traffic</h3>
        <ol>
            <li><strong>Check buyer intent.</strong> Start with “{primary?.keyword ?? brief.service}” in {brief.market}.
                {hasRelated ? ' Require both the role and the integration in your first test. Exclude login, support and job searches where irrelevant.' : ' Check the actual search terms for other services, jobs and training requests.'}</li>
            <li><strong>Test the page.</strong> On {brief.website}, lead with “{brief.service}”. {task
                ? <>Show a short demo of “{task}” beneath that heading. Measure how many viewers become paying customers.</>
                : 'Make the next step obvious on mobile. Follow one test enquiry through to a recorded sale.'}</li>
            <li><SpendingRule {...details} /></li>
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
    const comparison = comparisonGroup(plan);
    const details = { plan, inputs, result, money, comparison };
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
