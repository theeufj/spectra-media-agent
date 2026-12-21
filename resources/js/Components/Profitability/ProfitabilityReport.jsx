import { useEffect, useRef } from 'react';
import { ArrowDownTrayIcon, PrinterIcon } from '@heroicons/react/24/outline';
import { breakEvenRequirements } from './calculate';
import { comparisonGroup, fitLabels } from './KeywordEstimates';
import { formatMoney } from './estimate';
import { keywordPlan, offerProfile, spendingPlan } from './searchPlan';
import { SearchTerms, MonthPlan, PageReview, SearchAdSets } from './ReportActions';
import CompetitionReview, { ComparisonInputs } from './CompetitionReview';
import { ReviewPanel, ReviewSheet, useIndependentReview } from './IndependentReview';
import { planEvidence } from './independentEvidence';
import ReviewDownloads from './ReviewDownloads';
import { planReview } from './reviewModel';
import { searchAds } from './searchAds';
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

function MonthlyEstimate({ plan, inputs, result, money, comparison, policy, profile }) {
    const { budget_cents: budget, profit_cents: gross, lead_rate_bps: lead, close_rate_bps: close } = inputs;
    const breakEvenSales = Math.ceil(budget / gross);
    return <>
        <div className="report-verdict">
            <h3>{policy.cap ? 'Google Search · Consider a limited test' : 'Google Search · Hold spending'}</h3>
            <p><strong>{policy.reason || 'Only after checking your assumptions'}.</strong> {policy.cap
                ? <>Start with {money(policy.first)}. Limit the full pilot to {money(policy.cap)}. Check the stopping rules on page 6.</>
                : <>Plan for {money(0)} in ad spend this month. {profile.inbox
                    ? 'Test the sales workflow with ' + profile.inbox + ' users through referrals first.'
                    : 'Start with referrals and organic search while you verify demand and margins.'}</>}</p>
            {comparison && <p><strong>Comparison only.</strong> {comparison === 'platform' ? 'These searches match the platform but leave out the specific role.' : 'These searches match the role but leave out the platform.'} Your actual click price is unknown.</p>}
            {!comparison && !policy.observed && <p>The entered price has no verified full-offer match. Check actual search costs before spending.</p>}
            <p>At {money(inputs.cpc_cents)} per click, each sale would cost an estimated {money(result.cost_per_sale_cents)} in ads.
                {' '}Your assumed gross profit is {money(gross)} per sale. You need {number(breakEvenSales)} {breakEvenSales === 1 ? 'sale' : 'sales'} to cover the full {money(budget)} budget.</p>
        </div>
        <dl className="report-metrics">
            {[
                ['Profit at full spend', result.net_profit_cents],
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

// The offline copy contains only the rendered report. Keep the form, signed
// lookup URLs, scripts and the sample iframe out of the downloaded document.
export function downloadReport(content, filename = 'Google-Ads-profitability-report.html') {
    const file = new Blob([
        '<!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">',
        '<title>Google Ads profitability report</title><style>', reportStyles, '</style><body>',
        content.outerHTML, '</body></html>',
    ], { type: 'text/html;charset=utf-8' });
    downloadFile(file, filename);
}

function downloadAssets(plan, keywords) {
    const ads = searchAds(plan).map(({ angle, headlines, descriptions, url }, i) =>
        ['Ad ' + (i + 1) + ' · ' + angle, url, 'Headlines', ...headlines, 'Descriptions', ...descriptions].join('\n'));
    const text = [
        'Google Search drafts · ' + plan.brief.market,
        'Exact match ideas to verify\n' + keywords.suggested.map(value => '[' + value + ']').join('\n'),
        'Negative phrases to review\n' + keywords.negatives.map(value => '"' + value + '"').join('\n'),
        ...ads,
    ].join('\n\n');
    downloadFile(new Blob([text], { type: 'text/plain;charset=utf-8' }), 'Google-Ads-drafts.txt');
}

function downloadFile(file, name) {
    const link = document.createElement('a');
    const href = URL.createObjectURL(file);
    link.href = href;
    link.download = name;
    link.click();
    setTimeout(() => URL.revokeObjectURL(href), 30000);
}

function ResearchStatus({ research, retry, skip }) {
    if (!research) return null;
    const { status, expired } = research;
    const incomplete = research.data?.partial;
    const message = {
        loading: 'Looking for competitors and their Google ads. Read the report now or skip this check to save it immediately.',
        ready: incomplete ? 'Google ad checks were incomplete. See section 3 or retry later.' : 'Competitor research complete. See section 3 for the results.',
        location: 'Include a country in your location to check competitor ads.',
        unavailable: expired ? 'Reload the page to refresh the competitor lookup. You can save this report first.'
            : 'Competitor research is unavailable. You can still save your report.',
        skipped: 'Competitor research skipped. You can save the report now.',
        limited: 'Competitor checks have reached a limit. You can save the report now and try again later.',
    };
    const action = 'min-h-11 shrink-0 font-semibold text-brand-darker underline underline-offset-4';
    return <div id="competitor-research" data-status={status}
        className="mb-3 flex flex-wrap items-center justify-between gap-x-3 rounded-xl bg-stone-100 px-4 py-2 text-sm text-stone-700">
        <p role="status" className="min-w-[12rem] flex-1">{message[status]}</p>
        {status === 'loading' ? <button id="competitor-skip" type="button" className={action} onClick={skip}>Skip research</button>
            : (status !== 'ready' || incomplete) && status !== 'location' && !expired && <button id="competitor-retry" type="button" className={action} onClick={retry}>Retry research</button>}
    </div>;
}

export default function ProfitabilityReport({ plan, state: { inputs, result }, close, ads, setAds, research, retry, skip, requestReview }) {
    const content = useRef(null);
    const loading = research?.status === 'loading';
    const { website, service, market } = plan.brief;
    const date = new Date().toLocaleDateString('en-GB', { day: 'numeric', month: 'short', year: 'numeric' });
    const money = cents => formatMoney(inputs.currency, cents, true);
    const comparison = comparisonGroup(plan);
    const policy = spendingPlan(plan, inputs, result);
    const profile = offerProfile(plan);
    const keywords = keywordPlan(plan, policy, profile);
    const details = { plan, inputs, result, money, comparison, policy, profile, keywords };
    const independent = useIndependentReview(requestReview, planEvidence(details));
    const sections = [
        ['Google Ads profitability report', <>
            <p><strong>{website}</strong> · {service} · {market} · {inputs.currency}</p>
            <MonthlyEstimate {...details} />
        </>],
        ['Keyword plan and exclusions', <><SearchReview {...details} /><SearchTerms {...details} /></>],
        ['Competitor advertising', <CompetitionReview {...details} ads={ads} research={research} />],
        ['Three Google search ads', <SearchAdSets {...details} />],
        ['Landing page rewrite', <PageReview {...details} />],
        ['Your 30-day plan', <MonthPlan {...details} />],
    ];
    const total = sections.length + (independent.result ? 1 : 0);
    useEffect(() => {
        content.current.focus({ preventScroll: true });
        content.current.parentElement.scrollIntoView?.({ block: 'start' });
    }, []);

    return <div id="report-view" className="mx-auto scroll-mt-3 max-w-[860px] px-3 pb-10 sm:px-6">
        <style>{reportStyles}</style>
        <div className="mb-3 flex flex-wrap items-center justify-between gap-2 text-sm font-semibold">
            <a href="#numbers" onClick={close} className="inline-flex min-h-11 items-center text-brand-darker underline underline-offset-4">Edit numbers</a>
            <div className="flex flex-wrap items-center gap-2">
                <button id="report-save" type="button" disabled={loading || independent.busy} className="inline-flex min-h-11 items-center gap-2 rounded-xl disabled:opacity-50 border border-stone-300 bg-white px-3" onClick={() => downloadReport(content.current)}>
                    <ArrowDownTrayIcon aria-hidden className="h-4 w-4" /> Save offline
                </button>
                <button id="report-print" type="button" disabled={loading || independent.busy} onClick={() => window.print()} className="inline-flex min-h-11 items-center gap-2 rounded-xl disabled:opacity-50 bg-brand-dark px-3 text-white hover:bg-brand-darker">
                    <PrinterIcon aria-hidden className="h-4 w-4" /> Print or save PDF
                </button>
            </div>
        </div>
        <div className="mb-3 flex flex-wrap items-center justify-between gap-2 text-sm font-semibold">
            <select aria-label="Jump to a section" className="min-h-11 max-w-full rounded-xl border-stone-300 pr-9 text-sm"
                value="" onChange={event => {
                    const target = content.current.children[Number(event.target.value)];
                    target?.focus({ preventScroll: true });
                    target?.scrollIntoView?.({ block: 'start' });
                }}>
                <option disabled value="">Jump to a section</option>
                {sections.map(([title], i) => <option key={title} value={i}>{i + 1} · {title}</option>)}
                {independent.result && <option value={sections.length}>{total} · Independent AI review</option>}
            </select>
            <button type="button" onClick={() => downloadAssets(plan, keywords)} className="min-h-11 text-brand-darker underline underline-offset-4">Download ads and keywords (.txt)</button>
        </div>
        <ReviewPanel state={independent} />
        <div className="mb-5"><ReviewDownloads review={planReview(details, costSource(plan, inputs.currency))} /></div>
        <ResearchStatus {...{ research, retry, skip }} />
        <ComparisonInputs ads={ads} onChange={setAds} />
        <article id="profitability-report" ref={content} tabIndex={-1} aria-labelledby="profitability-title">
            {sections.map(([title, body], index) => (
                <div className="report-sheet" key={title} tabIndex={-1}>
                    <header>
                        <strong>sitetospend</strong>
                        <span>{index === 0 ? 'Free automated report · ' + date : website + ' · ' + inputs.currency} · <span style={{ whiteSpace: 'nowrap' }}>{index + 1} of {total}</span></span>
                    </header>
                    <h2 id={index === 0 ? 'profitability-title' : undefined}>{title}</h2>
                    {body}
                </div>
            ))}
            {independent.result && <ReviewSheet result={independent.result} business={website}
                header={<header><strong>sitetospend</strong><span>{date} · {inputs.currency} · {total} of {total}</span></header>} />}
        </article>
    </div>;
}
