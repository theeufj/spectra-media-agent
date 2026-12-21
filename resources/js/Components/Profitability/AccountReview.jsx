import { useEffect, useRef, useState } from 'react';
import { ArrowUpTrayIcon, CheckCircleIcon, ShieldCheckIcon } from '@heroicons/react/24/outline';
import { symbols, formatMoney } from './estimate';
import { accountReview, countFields, isBreakdown, platformFields, reviewFields, reviewInputs } from './reviewModel';
import { readReviewCsv } from './reviewCsv';
import { ReviewPanel, ReviewSheet, useIndependentReview } from './IndependentReview';
import { campaignEvidence } from './independentEvidence';
import ReviewDownloads from './ReviewDownloads';
import { downloadReport } from './ProfitabilityReport';
import reportStyles from './report.css?inline';

const empty = { business: '', currency: 'AUD', start: '', end: '', goal: '', tracking: '', change: '', approval: '' };
const sourceNote = 'Use one export for one period. Campaign and keyword exports can cover the same spend. Never add them together.';

function AccountReport({ review, onEdit, requestReview, evidence }) {
    const independent = useIndependentReview(requestReview, evidence);
    const content = useRef(null);
    const agent = review.mode === 'agent';
    const money = n => formatMoney(review.currency, n, true);
    useEffect(() => {
        content.current.focus({ preventScroll: true });
        content.current.parentElement.scrollIntoView?.({ block: 'start' });
    }, []);
    const header = n => <header><strong>sitetospend</strong><span>{review.date} · {review.currency} · {n} of {independent.result ? 3 : 2}</span></header>;
    return <section id="report" aria-label="Your second opinion">
        <div id="report-view" className="mx-auto max-w-[860px] scroll-mt-4 px-4 pb-10">
            <style>{reportStyles}</style>
            <div className="opinion-tools">
                <button type="button" onClick={onEdit}>Edit review</button>
                <button type="button" id="report-save" disabled={independent.busy} onClick={() => downloadReport(content.current, 'Site-to-Spend-second-opinion.html')}>Save offline</button>
                <button type="button" id="report-print" disabled={independent.busy} onClick={() => window.print()}>Print or save PDF</button>
            </div>
            <ReviewPanel state={independent} />
            <div className="mb-5"><ReviewDownloads review={review} /></div>
            <article id="profitability-report" ref={content} tabIndex={-1} aria-labelledby="profitability-title">
                <div className="report-sheet">
                    {header(1)}
                    <h2 id="profitability-title">{agent ? 'AI agent review' : 'Agency review'}</h2>
                    <p><strong>{review.business}</strong> · {review.period} · {review.currency}</p>
                    <p className="report-note">{review.scope}. Based on supplied figures only. No account access or changes.</p>
                    <div className="report-verdict">
                        <h3>{review.verdict}</h3><p>{review.reason}</p>
                    </div>
                    <section>
                        <h3>Where the money went</h3>
                        <table aria-label="Performance and evidence">
                            <thead><tr><th>Measure</th><th>Value</th><th>Source</th></tr></thead>
                            <tbody>{review.metrics.map(m => <tr key={m.label}><td>{m.label}</td><td>{m.value}</td><td>{m.source}</td></tr>)}</tbody>
                        </table>
                        <p className="report-note">Impressions · {review.impressions}{review.clickRate && <> · Click-through rate {review.clickRate}</>}. Google Ads conversions can include actions before a purchase. Use confirmed paying customers to judge acquisition cost.</p>
                    </section>
                    <section>
                        <h3>{review.unitCosts.length ? 'Did customers cover the cost?' : 'Evidence needed to check profitability'}</h3>
                        {review.partial && <p>Match exported spend and clicks to campaign totals before calculating customer costs.</p>}
                        {review.unitCosts.length > 0 && <table aria-label="Customer economics"><thead><tr><th>Measure</th><th>Ads only</th><th>With fees</th></tr></thead>
                            <tbody>{review.unitCosts.map(([label, media, total]) => <tr key={label}><td>{label}</td><td>{media}</td><td>{total}</td></tr>)}</tbody>
                        </table>}
                        {review.missing.length > 0 && <ol>{review.missing.map(item => <li key={item}>{item}</li>)}</ol>}
                        <p className="report-note">Gross profit uses paying customers × gross profit per customer, before overheads. Unknown means a figure is missing. Unit costs are undefined when the count is zero.</p>
                    </section>
                </div>
                <div className="report-sheet">
                    {header(2)}
                    <h2>{agent ? 'Check the agent’s decisions' : 'Questions for your agency'}</h2>
                    {review.items.length > 0 && <section>
                        <h3>Top {review.kind} rows by spend</h3>
                        <table aria-label="Spend by row"><thead><tr><th>Group</th><th>Clicks</th><th>Spend</th></tr></thead>
                            <tbody>{review.items.map(item => <tr key={item.label}><td>{item.label.length > 100 ? item.label.slice(0, 100) + '…' : item.label}</td><td>{item.clicks}</td><td>{money(item.spend)}</td></tr>)}</tbody>
                        </table>
                        <p className="report-note">Top five groups at most. Check the original export for full labels. Filters and omitted rows can limit coverage.</p>
                    </section>}
                    <section>
                        <h3>What to check first</h3>
                        <p className="report-note">Owner inputs · {review.evidence.map(([field, value]) => field + ' — ' + value).join(' · ')}</p>
                        <ol>{review.findings.map(item => <li key={item}>{item}</li>)}</ol>
                    </section>
                    <section className="report-demand">
                        <h3>{agent ? 'Ask a separate reviewer' : 'Ask for dated evidence'}</h3>
                        <ol>{review.questions.map(item => <li key={item}>{item}</li>)}</ol>
                    </section>
                    <section>
                        <h3>Next 30 days</h3>
                        {review.next.map(([days, action]) => <p key={days}><strong>{days}</strong> · {action}</p>)}
                    </section>
                </div>
                {independent.result && <ReviewSheet result={independent.result} header={header(3)} business={review.business} />}
            </article>
        </div>
    </section>;
}

export default function AccountReview({ mode, requestReview }) {
    const agent = mode === 'agent';
    const [form, setForm] = useState(empty);
    const [file, setFile] = useState(null);
    const [report, setReport] = useState(null);
    const [busy, setBusy] = useState(false);
    const [problem, setProblem] = useState('');
    const [submitted, setSubmitted] = useState(false);
    const fileInput = useRef(null);
    const pending = useRef(0);
    const { errors, values } = reviewInputs(form, file);
    const update = key => event => setForm({ ...form, [key]: event.target.value });
    function clear() {
        pending.current++;
        setFile(null);
        setForm({ ...empty, business: form.business });
        setProblem('');
        setBusy(false);
        setSubmitted(false);
    }
    async function load(event) {
        const selected = event.target.files?.[0];
        if (!selected) return;
        event.target.value = '';
        const seq = ++pending.current;
        setBusy(true);
        setProblem('');
        setSubmitted(false);
        try {
            const data = await readReviewCsv(selected);
            if (seq !== pending.current) return;
            if (data.kind === 'asset') throw new Error('Asset rows can count the same click more than once. Use campaign totals and enter sitelink clicks separately.');
            if (data.spend > 999999999999 || data.clicks > 999999999) throw new Error('Choose a smaller export for this review.');
            if (data.currency && !Object.hasOwn(symbols, data.currency)) throw new Error('Choose an export in a supported currency. No currency conversion was applied.');
            setFile(data);
            setForm(previous => ({ ...empty, business: previous.business, currency: data.currency ?? '', start: data.start ?? '', end: data.end ?? '' }));
        } catch (e) {
            if (seq === pending.current) setProblem(e.message + ' Nothing was imported. You can also enter totals below.');
        } finally {
            if (seq === pending.current) setBusy(false);
        }
    }
    function submit(event) {
        event.preventDefault();
        if (busy) return;
        setSubmitted(true);
        const invalid = Object.keys(errors)[0];
        if (invalid) {
            const input = document.getElementById('review-' + invalid);
            const details = input?.closest('details');
            if (details) details.open = true;
            input?.focus();
            return;
        }
        setReport(accountReview(mode, form, file, values));
    }
    function field(key, label = reviewFields[key], type = 'text', options) {
        const fromFile = file && (platformFields.includes(key) || (type === 'date' && file[key]));
        let value = form[key] ?? '';
        if (fromFile) value = file[key] === null ? '' : key === 'spend' ? (file[key] / 100).toFixed(2) : file[key];
        const invalid = submitted && errors[key];
        const id = 'review-' + key;
        const required = ['spend', 'clicks', 'currency'].includes(key);
        const props = { id, value, onChange: update(key), 'aria-invalid': !!invalid,
            'aria-describedby': invalid ? id + '-error' : undefined, 'aria-required': required };
        return <div key={key}>
            <label htmlFor={id}>{label}</label>
            {options ? <select {...props} disabled={key === 'currency' && !!file?.currency}>
                <option value="">{key === 'currency' ? 'Choose currency' : 'Unknown'}</option>
                {options.map(option => <option key={option}>{option}</option>)}
            </select> : <input {...props} type={type} autoComplete="off" maxLength={key === 'business' ? 80 : 16}
                inputMode={reviewFields[key] ? (countFields.includes(key) ? 'numeric' : 'decimal') : undefined}
                readOnly={!!fromFile} placeholder={key === 'business' ? 'Your business or campaign' : fromFile ? 'Unavailable' : required ? 'Required' : 'Optional'} />}
            {invalid && <p id={id + '-error'} className="opinion-error">{invalid}</p>}
        </div>;
    }
    function detail(key, label, example, className) {
        const id = 'review-' + key;
        return <div className={className}>
            <label htmlFor={id}>{label}</label>
            <input id={id} type="text" autoComplete="off" maxLength={160} placeholder={example}
                value={form[key] ?? ''} onChange={update(key)} />
        </div>;
    }
    if (report) return <AccountReport review={report} requestReview={requestReview} evidence={campaignEvidence(report, form)} onEdit={() => {
        setReport(null);
        requestAnimationFrame(() => document.getElementById('review-entry')?.scrollIntoView?.({ block: 'start' }));
    }} />;
    return <section id="report" className="px-4 pb-10">
        <form id="review-entry" className="opinion-form" aria-label="Campaign evidence" onSubmit={submit} noValidate>
            <h2>{agent ? 'Review your AI agent’s work' : 'Review your agency’s results'}</h2>
            <p className="opinion-note">{agent ? 'Compare what the agent changed with what you approved. Run an independent AI review inside your report or take the file to a separate reviewer.' :
                'Compare reported conversions with actual customers and fees. Take the questions to your next agency meeting.'}</p>
            <div className="opinion-import">
                <div>
                    {file ? <CheckCircleIcon aria-hidden="true" /> : <ArrowUpTrayIcon aria-hidden="true" />}
                    <div>
                        <strong>{file ? 'Imported ' + file.kind + ' report' : 'Use a Google Ads export'}</strong>
                        <p role="status">{busy ? 'Reading on this device…' : file ?
                            file.rows + ' rows · ' + (file.currency || 'Choose currency below') + ' · ' + file.clicks + ' clicks' :
                            'CSV or TSV with Cost and Clicks, up to 5 MB.'}</p>
                    </div>
                </div>
                <input hidden type="file" id="review-csv" accept=".csv,.tsv,.txt" aria-label="Google Ads CSV" ref={fileInput} onChange={load} />
                {file ? <button type="button" onClick={clear}>Remove &amp; reset</button> :
                    <button type="button" disabled={busy} onClick={() => fileInput.current.click()}>Choose file</button>}
            </div>
            {problem && <p role="alert" className="opinion-error">{problem}</p>}
            <details className="opinion-help">
                <summary>Which file should I use?</summary>
                <p>From Google Ads, download the campaign table for the dates you want to review as an English CSV. Include Day, Campaign, Impressions, Clicks, Cost, Currency code and Conversions. For a closer look, use a keyword or search term report instead.</p>
                <p>{sourceNote} Importing replaces your figures and review details. Remove personal details before sharing a report.</p>
            </details>
            <fieldset disabled={busy}>
                <legend>{file ? 'Check the imported figures' : 'Or enter your totals'}</legend>
                <p className="opinion-note">{file ? 'Remove the file to start over. Enter other figures for the same rows, dates and currency.' :
                    'Only spend and clicks are required. A blank means unknown. Enter 0 when you know the result was zero.'}</p>
                <div className="opinion-grid">
                    {field('business', 'Business or campaign')}
                    {field('currency', 'Currency', 'text', Object.keys(symbols))}
                    {field('start', 'Start date', 'date')}{field('end', 'End date', 'date')}
                    {platformFields.map(key => field(key))}
                </div>
                {isBreakdown(file) && <label className="mt-4 flex items-start gap-3 rounded-xl bg-amber-50 p-4 text-sm">
                    <input type="checkbox" id="review-reconciled" className="mt-1 rounded text-brand-dark" checked={!!form.reconciled}
                        onChange={e => setForm({ ...form, reconciled: e.target.checked })} />
                    <span>I've matched these clicks and costs to the campaign totals for the same dates. Leave unchecked to review the rows without drawing conclusions about overall profitability.</span>
                </label>}
            </fieldset>
            <fieldset disabled={busy}>
                <legend>What did the business earn?</legend>
                <p className="opinion-note">Optional. Use sales from these ads after allowing for returns and time to close. Gross profit is revenue less direct costs, before ads and fees.</p>
                <div className="opinion-grid">{['leads', 'sales', 'profit', 'fees'].map(key => field(key))}</div>
            </fieldset>
            <fieldset disabled={busy}>
                <legend>{agent ? 'What was the agent allowed to do?' : 'What did the agency agree to?'}</legend>
                <p className="opinion-note">Optional. Use the agreed limits for this period. For sitelinks, count only clicks on the link itself. Leave unverified figures blank.</p>
                <div className="opinion-grid">
                    {field('cap')}{field('limit')}
                    {field('goal', 'Main conversion goal', 'text', ['Page view', 'Enquiry', 'Demo or signup', 'Qualified lead', 'Paid sale', 'Mixed actions'])}
                    {field('tracking', 'Ad and sitelink tracking', 'text', ['Gaps found', 'Checked'])}
                    {field('sitelinks')}{field('visits')}
                    {field('change', 'Latest campaign change', 'text', ['Bids', 'Budget', 'Keywords', 'Ads or sitelinks', 'Targeting', 'Conversion tracking', 'No changes'])}
                    {field('approval', 'Change approval', 'text', ['Within approval', 'Owner requested', 'Outside approval', 'Awaiting evidence'])}
                </div>
            </fieldset>
            <fieldset disabled={busy}>
                <legend>What makes a good customer for you?</legend>
                <p className="opinion-note">Optional. Help the AI reviewer judge whether your ads reach the right buyers. These details stay out of the agency brief.</p>
                <div className="opinion-grid max-sm:!grid-cols-1">
                    <div>
                        <label htmlFor="review-model">Business model</label>
                        <select id="review-model" value={form.model ?? ''} onChange={update('model')}>
                            <option value="">Choose if relevant</option>
                            <option value="subscription">Subscription</option>
                            <option value="service">Service business</option>
                            <option value="store">Online store</option>
                            <option value="other">Other</option>
                        </select>
                    </div>
                    {detail('offer', 'What did you advertise?', 'Rooftop solar installation')}
                    {detail('market', 'Target market', 'Homeowners in Brisbane')}
                    {detail('win', 'What counts as a win?', 'A signed quote and paid deposit')}
                </div>
                {file?.kind === 'keyword' && <label className="mt-4 flex items-start gap-3 rounded-xl bg-[#edf6ef] p-4 text-sm">
                    <input type="checkbox" id="review-includeKeywords" className="mt-1 rounded text-brand-dark" checked={!!form.includeKeywords}
                        onChange={e => setForm({ ...form, includeKeywords: e.target.checked })} />
                    <span>Include up to 5 keyword names in the AI file and share them if I run the AI review. Check them for personal details before sharing.</span>
                </label>}
                <details id="review-details" className="opinion-help mt-2">
                    <summary>Add timing, payback, sitelink cost and notes</summary>
                    <p>Enter 0 days if the first payment needs to cover your acquisition cost. Sitelink costs are part of your total ad spend.</p>
                    <div className="opinion-grid max-sm:!grid-cols-1">
                        {detail('timezone', 'Google Ads time zone', 'Australia/Brisbane')}
                        {field('changeDate', 'Date of latest change', 'date')}
                        {detail('expected', 'Expected result of the change', 'Two more qualified enquiries per week', 'col-span-full')}
                        {field('payback')}{field('sitelinkSpend')}
                        <div className="col-span-full">
                            <label htmlFor="review-notes">Other results or destinations</label>
                            <textarea id="review-notes" autoComplete="off" maxLength={500} rows={3}
                                className="w-full rounded-[10px] border-[#d1cfc9] text-base focus:border-[#c33c04] focus:ring-[#c33c04]"
                                placeholder="The quote page got 12 enquiries. Four became site visits and two are waiting on quotes."
                                value={form.notes ?? ''} onChange={update('notes')} aria-describedby="review-notes-hint" />
                            <p id="review-notes-hint">Use totals only. Leave out names, contact details, links and tracking IDs. Notes are included in your local AI file.</p>
                        </div>
                    </div>
                    {requestReview && form.notes?.trim() && <label className="mt-3 flex items-start gap-2 text-sm">
                        <input type="checkbox" id="review-includeNotes" checked={!!form.includeNotes}
                            onChange={event => setForm({ ...form, includeNotes: event.target.checked })} className="mt-1 rounded text-brand-dark" />
                        Share these notes if I run the independent AI review.
                    </label>}
                </details>
            </fieldset>
            <div className="opinion-note flex items-center gap-2"><ShieldCheckIcon className="h-5 w-5 shrink-0" aria-hidden="true" />
                Your file stays on this device. Only running the optional AI review shares a summary of your figures. No ad account access or changes.</div>
            <button id="review-submit" disabled={busy} className="opinion-submit" type="submit">Get my free {agent ? 'AI agent' : 'agency'} review</button>
            <p className="opinion-note text-center">US$49 report · Free during review. No signup or payment.</p>
        </form>
    </section>;
}
