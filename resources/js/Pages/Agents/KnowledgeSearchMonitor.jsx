import { useState } from 'react';
import { FIELD } from '@/Components/Forms';

const statuses = { indexed: 'Indexed', excluded: 'Not indexed', unknown: 'Unknown', error: 'Inspection failed', pending: 'Pending' };
const metrics = { impressions: 'Impressions', clicks: 'Clicks', position: 'Avg. position', sessions: 'Organic sessions' };
const number = new Intl.NumberFormat('en-AU', { maximumFractionDigits: 2 });
const date = value => new Date(value).toLocaleDateString('en-AU', { dateStyle: 'medium', timeZone: 'UTC' });
const format = value => value == null ? '—' : number.format(value);

// Only combine reported values. Missing rows are distinct from measured zeros.
function totalFor(rows, key) {
    const measured = rows.filter(row => row[key] != null);
    if (!measured.length) return null;
    if (key !== 'position') return measured.reduce((sum, row) => sum + row[key], 0);

    const weight = measured.reduce((sum, row) => sum + row.impressions, 0);
    return weight ? measured.reduce((sum, row) => sum + row.position * row.impressions, 0) / weight : null;
}

function compare(a, b, sort) {
    const byTitle = a.title.localeCompare(b.title);
    if (sort === 'title') return byTitle;
    if (a[sort] == null || b[sort] == null) return Number(a[sort] == null) - Number(b[sort] == null) || byTitle;
    return (sort === 'position' ? a[sort] - b[sort] : b[sort] - a[sort]) || byTitle;
}

function ArticleResults({ rows }) {
    const [query, setQuery] = useState('');
    const [status, setStatus] = useState('');
    const [sort, setSort] = useState('impressions');
    const term = query.trim().toLowerCase();
    const results = rows.filter(row => (!status || row.indexing === status) &&
        (row.title.toLowerCase().includes(term) || row.url.toLowerCase().includes(term))).sort((a, b) => compare(a, b, sort));

    return <div className="space-y-3 border-t border-stone-200 pt-4">
        <div className="grid gap-3 sm:grid-cols-3">
            <label>Find a published article
                <input type="search" className={FIELD + ' mt-1'} value={query} placeholder="Title or URL"
                    onChange={event => setQuery(event.target.value)} />
            </label>
            <label>Google indexing
                <select className={FIELD + ' mt-1'} value={status} onChange={event => setStatus(event.target.value)}>
                    <option value="">All inspection results</option>
                    {Object.entries(statuses).map(([key, label]) => <option key={key} value={key}>{label}</option>)}
                </select>
            </label>
            <label>Sort results
                <select className={FIELD + ' mt-1'} value={sort} onChange={event => setSort(event.target.value)}>
                    <option value="impressions">Most impressions</option>
                    <option value="clicks">Most clicks</option>
                    <option value="position">Best average position</option>
                    <option value="sessions">Most organic sessions</option>
                    <option value="title">Title A–Z</option>
                </select>
            </label>
        </div>
        <p className="text-slate-600">Search Console reports Google indexing, impressions, clicks and average position.
            Lower positions rank better. The overall average is weighted by impressions.
            GA4 counts sessions that began on each article from organic search. Previous values cover the prior week.</p>
        <p aria-live="polite" className="font-semibold">{results.length ? `${results.length} of ${rows.length} articles` : 'No published articles match these filters.'}</p>
        {results.length > 0 && <div role="region" aria-label="Article results" tabIndex={0} className="max-h-[60vh] overflow-auto">
            <table aria-label="Google results by published article" className="block w-full text-left tabular-nums md:table">
                <thead className="sticky top-0 bg-stone-100 max-md:sr-only"><tr>
                    <th scope="col" className="p-2 md:w-1/3">Article</th>
                    <th scope="col" className="p-2 md:w-1/4">Google index</th>
                    {Object.entries(metrics).map(([key, label]) => <th key={key} scope="col" className="p-2 text-right">{label}</th>)}
                </tr></thead>
                <tbody className="block divide-y divide-stone-200 md:table-row-group">
                    {results.map(row => <tr key={row.id} className="grid grid-cols-2 gap-2 py-3 align-top md:table-row">
                        <th scope="row" className="col-span-2 text-left [overflow-wrap:anywhere] md:p-2">
                            <a href={row.url} target="_blank" rel="noreferrer" className="text-brand-darker hover:underline">{row.title}</a>
                        </th>
                        <td className="col-span-2 [overflow-wrap:anywhere] md:p-2">
                            <span className={row.indexing === 'indexed' ? 'font-semibold text-emerald-800' : 'font-semibold text-amber-900'}>
                                {statuses[row.indexing]}
                            </span>
                            {row.previous?.indexing && row.previous.indexing !== row.indexing &&
                                <span className="text-xs text-slate-600"> · Was {statuses[row.previous.indexing]}</span>}
                            {row.reason && <span className="block text-slate-700">{row.reason}</span>}
                            {row.crawled && <span className="block text-xs text-slate-600">Crawled {date(row.crawled)}</span>}
                        </td>
                        {Object.entries(metrics).map(([key, label]) => <td key={key} className="md:p-2 md:text-right">
                            <span aria-hidden="true" className="block text-xs text-slate-600 md:hidden">{label}</span>
                            {format(row[key])}
                            {row.previous?.[key] != null && <span className="block text-xs text-slate-600">Was {format(row.previous[key])}</span>}
                        </td>)}
                    </tr>)}
                </tbody>
            </table>
        </div>}
    </div>;
}

export default function KnowledgeSearchMonitor({ monitor }) {
    const [expanded, setExpanded] = useState(false);
    const { rows, total, status, checked_at, start, end, search_ok, organic_ok } = monitor;
    const indexed = rows.filter(row => row.indexing === 'indexed').length;
    const excluded = rows.filter(row => row.indexing === 'excluded').length;
    const unconfirmed = total - indexed - excluded;

    return <section aria-labelledby="hub-search" className="mb-6 min-w-0 space-y-4 rounded-2xl border border-stone-200 bg-white p-5 text-sm shadow-sm sm:p-6">
        <div className="flex flex-wrap items-center justify-between gap-2">
            <div>
                <h2 id="hub-search" className="text-lg font-semibold">SEO Auditor · Search performance</h2>
                <p className="text-slate-600">{date(start)} – {date(end)} · Checked {new Date(checked_at).toLocaleString('en-AU', { dateStyle: 'medium', timeStyle: 'short' })}</p>
            </div>
            {rows.length > 0 && <button type="button" aria-expanded={expanded} aria-controls="article-results"
                className="min-h-11 rounded-lg border border-stone-300 px-4 font-semibold hover:bg-stone-50"
                onClick={() => setExpanded(!expanded)}>{expanded ? 'Hide article results' : 'View article results'}</button>}
        </div>
        {status !== 'complete' && <p role="status" className="rounded-lg bg-amber-50 p-3 text-amber-900">
            {status === 'blocked' ? 'Monitoring is blocked. Check the SEO Auditor’s access to Google services.'
                : status === 'collecting' ? 'Checks are in progress. Refresh the page for the latest results.'
                    : 'Some checks were incomplete.'}
            {status === 'partial' && !search_ok && ' Search Console performance data is unavailable.'}
            {status === 'partial' && !organic_ok && ' GA4 traffic data is unavailable.'}
        </p>}
        <dl className="grid grid-cols-2 gap-3 tabular-nums sm:grid-cols-3 lg:grid-cols-5">
            <div><dt className="text-slate-600">Indexed by Google</dt>
                <dd className="text-xl font-semibold">{indexed + excluded ? indexed : '—'} <span className="text-sm font-normal text-slate-600">of {total}</span></dd>
            </div>
            {Object.entries(metrics).map(([key, label]) => <div key={key}>
                <dt className="text-slate-600">{label}</dt>
                <dd className="text-xl font-semibold">{format(totalFor(rows, key))}</dd>
            </div>)}
        </dl>
        <p className="text-slate-600">{excluded} confirmed outside Google’s index · {unconfirmed} unconfirmed.
            {' '}Totals include reported pages only. A dash means no data. On-page SEO scores are separate.</p>
        <div id="article-results" hidden={!expanded}>{expanded && <ArticleResults rows={rows} />}</div>
    </section>;
}
