import { useEffect, useRef, useState } from 'react';
import { ArrowDownIcon, ArrowPathIcon, CheckCircleIcon, ChevronDownIcon, DocumentMagnifyingGlassIcon } from '@heroicons/react/24/outline';
import { fields, formatMoney } from './estimate';
import { countFields, reviewFields } from './reviewModel';

const decisions = {
    hold: 'Hold additional spend',
    verify: 'Verify the evidence first',
    limited_test: 'Consider a limited test',
    continue: 'Continue within approved limits',
};

const hasText = value => typeof value === 'string' && value.trim().length > 0;
const utcTimestamp = /^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d(?:\.\d+)?(?:Z|\+00:00)$/;

function completeReview(data) {
    return hasText(data?.decision) && Object.hasOwn(decisions, data.decision)
        && hasText(data.summary) && hasText(data.question)
        && hasText(data.reviewedAt) && utcTimestamp.test(data.reviewedAt) && Number.isFinite(Date.parse(data.reviewedAt))
        && Array.isArray(data.findings) && [2, 3].includes(data.findings.length)
        && data.findings.every(item => ['title', 'observation', 'evidence', 'action'].every(key => hasText(item?.[key])));
}

function failure(status) {
    if (status === 403) return { message: 'This review link has expired. Save your report before reloading the page.' };
    if (status === 422) return { message: 'Check your figures and remove contact details, links and identifiers from the text before requesting another review.' };
    if (status === 429) return { message: 'The review limit has been reached. You can save your report now and try again later.', retry: true };
    return { message: 'The AI review is unavailable. You can still save your report and try again later.', retry: true };
}

export function useIndependentReview(requestReview, payload) {
    const key = typeof requestReview === 'function' && payload ? JSON.stringify(payload) : null;
    const [review, setReview] = useState(null);
    const cancel = useRef(null);
    // Hide a prior result on the very render that changes the evidence. The
    // report can be printed or saved before the effect has cleaned up.
    const current = review?.key === key ? review : null;
    useEffect(() => {
        setReview(null);
        return () => cancel.current?.();
    }, [key]);

    async function run() {
        if (!key || cancel.current || current?.result || (current?.error && !current.error.retry)) return;
        const controller = new AbortController();
        const timer = setTimeout(() => {
            cancel.current();
            setReview({ key, error: { message: 'The review took too long. Your report is still available.', retry: true } });
        }, 50000);
        cancel.current = () => {
            clearTimeout(timer);
            cancel.current = null;
            controller.abort();
        };
        setReview({ key, busy: true });
        try {
            const result = await requestReview(payload, controller.signal);
            if (controller.signal.aborted) return;
            setReview(completeReview(result) ? { key, result } : { key, error: failure() });
        } catch (error) {
            if (!controller.signal.aborted) setReview({ key, error: failure(error?.status) });
        } finally {
            clearTimeout(timer);
            if (!controller.signal.aborted) cancel.current = null;
        }
    }

    return { result: current?.result ?? null, busy: !!current?.busy, error: current?.error, payload, run: key ? run : null };
}

const profileLabels = {
    model: 'Business model', offer: 'Offer', market: 'Market', win: 'Success measure', goal: 'Conversion goal',
    timezone: 'Time zone', change: 'Latest change', changeDate: 'Change date', expected: 'Expected result',
    tracking: 'Tracking', approval: 'Approval', notes: 'Notes you chose to include',
};

function SharedDetails({ payload }) {
    const { mode, profile, currency, start, end, values, source, partial, priceSource, terms, keywords } = payload;
    const money = value => formatMoney(currency, value, true);
    const rows = [
        ['Review', { plan: 'Google Ads plan', agency: 'Agency', agent: 'AI agent' }[mode]],
        ['Currency', currency],
        ['Period', start && end && start + ' to ' + end],
        ['Source', source && source + (partial ? ' · Partial coverage' : '')],
        ['Click price source', { manual: 'Manual estimate', comparison: 'Related searches', direct: 'Full offer' }[priceSource]],
        ...Object.entries(profileLabels).map(([key, label]) => [label, profile?.[key]]),
    ];
    const measures = mode === 'plan' ? fields.map(({ key, label }) => [key, label]) : Object.entries(reviewFields);
    for (const [key, label] of measures) {
        const value = values?.[key];
        if (value == null) continue;
        const formatted = countFields.includes(key) || key === 'conversions' ? value
            : key.endsWith('_bps') ? value / 100 + '%' : money(value);
        rows.push([label, formatted]);
    }
    if (terms?.length) rows.push(['Proposed searches', terms.join(' · ')]);
    keywords?.forEach(({ label, spend, clicks, impressions, conversions }, i) => {
        const stats = [money(spend), clicks + ' clicks'];
        if (impressions != null) stats.push(impressions + ' impressions');
        if (conversions != null) stats.push(conversions + ' conversions');
        rows.push([label ? 'Keyword ' + (i + 1) : 'Top ' + source + ' (unnamed)', [label, ...stats].filter(Boolean).join(' · ')]);
    });
    return <dl className="my-2 divide-y divide-stone-200 rounded-xl bg-stone-50 px-4 py-1 text-stone-800">
        {rows.filter(([, value]) => value || value === 0).map(([label, value]) => (
            <div key={label} className="grid gap-x-4 py-2 sm:grid-cols-[2fr_3fr]">
                <dt className="font-semibold">{label}</dt><dd>{value}</dd>
            </div>
        ))}
    </dl>;
}

export function ReviewPanel({ state: { result, busy, error, payload, run } }) {
    const [show, setShow] = useState(false);
    if (!run) return null;
    const status = result ? 'ready' : busy ? 'loading' : error ? 'error' : 'idle';
    const Icon = result ? CheckCircleIcon : DocumentMagnifyingGlassIcon;
    const shared = ['figures', 'business details'];
    if (payload.terms?.length) shared.push('proposed searches');
    if (payload.keywords?.some(item => item.label)) shared.push('selected keywords');
    if (payload.profile?.notes) shared.push('notes you chose to include');
    const action = 'inline-flex min-h-12 items-center justify-center gap-2 rounded-xl bg-[#184d39] px-4 py-3 font-bold text-white hover:bg-[#12382b] focus-visible:outline-offset-4';
    return <section id="independent-review" aria-labelledby="independent-title" data-status={status}
        className="mb-5 rounded-2xl border border-[#bdd6c8] bg-white p-4 text-left text-sm text-[#163e32] [overflow-wrap:anywhere] sm:p-5 print:hidden">
        <div className="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
            <div>
                <h2 id="independent-title" className="flex items-center gap-2 text-lg font-bold tracking-tight">
                    <Icon className="h-6 w-6 shrink-0" aria-hidden /> Independent AI review
                </h2>
                <p className="mt-1 text-base" role="status">
                    {result ? <><strong>{decisions[result.decision]}</strong> · {result.findings.length} findings added to your report.</>
                        : busy ? 'Reviewing your summary. This can take up to a minute.'
                            : 'A separate AI agent checks the case for your ad budget and adds its findings to your report.'}
                </p>
            </div>
            {result && <a href="#independent-findings" className={action + ' shrink-0'}>View findings <ArrowDownIcon aria-hidden className="h-4 w-4" /></a>}
        </div>
        {!result && <>
            <p className="mt-2 text-stone-700" id="independent-disclosure">
                We share your {new Intl.ListFormat('en-GB').format(shared)} with Site to Spend’s AI providers only when you run this review.
                {' '}No raw file, ad account access or edits.
            </p>
            {error && <p className="mt-2 font-semibold text-brand-darker" role="alert">{error.message}</p>}
            <div className="mt-2 grid items-center gap-x-4 sm:grid-cols-[minmax(0,1fr)_auto]">
                <button type="button" aria-expanded={show} aria-controls="independent-details" onClick={() => setShow(!show)}
                    className="inline-flex min-h-11 items-center gap-2 justify-self-start font-semibold underline underline-offset-4">
                    {show ? 'Hide shared details' : 'Preview shared details'}
                    <ChevronDownIcon aria-hidden className={'h-4 w-4 shrink-0' + (show ? ' rotate-180' : '')} />
                </button>
                <div id="independent-details" hidden={!show} className="col-span-full sm:row-start-2">
                    {show && <SharedDetails payload={payload} />}
                </div>
                {(!error || error.retry) && <button id="run-independent-review" type="button" disabled={busy}
                    className={action + ' disabled:cursor-wait disabled:bg-stone-600'} onClick={run} aria-describedby="independent-disclosure">
                    {busy && <ArrowPathIcon aria-hidden className="h-4 w-4 shrink-0 motion-safe:animate-spin" />}
                    {busy ? 'Reviewing…' : error ? 'Retry review' : 'Run independent review'}
                </button>}
            </div>
        </>}
    </section>;
}

export function ReviewSheet({ result, header, business }) {
    if (!result) return null;
    const date = new Date(result.reviewedAt).toLocaleDateString('en-GB', { day: 'numeric', month: 'short', year: 'numeric', timeZone: 'UTC' });
    return <div id="independent-findings" className="report-sheet" tabIndex={-1} role="region" aria-labelledby="independent-heading">
        {header}
        <h2 id="independent-heading">Independent AI review</h2>
        <p className="report-note"><strong>{business}</strong> · Based on your report summary · <time dateTime={result.reviewedAt}>{date} UTC</time></p>
        <div className="report-verdict">
            <h3>{decisions[result.decision]}</h3>
            <p>{result.summary}</p>
        </div>
        <ol>
            {result.findings.map(({ title, observation, evidence, action }, index) => <li key={index}>
                <h3>{title}</h3>
                <p>{observation}</p>
                <p className="report-note"><strong>Evidence</strong> · {evidence}</p>
                <p><strong>Next step</strong> · {action}</p>
            </li>)}
        </ol>
        <div className="report-demand">
            <h3>Ask before approving more spend</h3>
            <p>{result.question}</p>
        </div>
        <footer>Read-only AI analysis. Check the evidence before acting. No account access, changes or spending approval.</footer>
    </div>;
}
