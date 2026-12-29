import React, { useState } from 'react';
import { router } from '@inertiajs/react';
import { CompareFeeds, SampleDay } from './FeedChecks';

const states = {
    ready: 'Read successfully', waiting: 'Waiting for first read', stale: 'Read overdue',
    error: 'Read failed · check source access', partial: 'Some data missing', deferred: 'Read deferred · try again',
};
const date = value => new Date(value).toLocaleString(undefined, { dateStyle: 'medium', timeStyle: 'short' });

export function WebsiteCheck({ tool }) {
    const check = tool.website_check;
    if (!check) return null;
    const labels = {
        mismatch: 'Website mismatch · excluded from new reports',
        mixed: 'Multiple data streams',
        unverified: 'Website unconfirmed',
    };
    const tone = check.status === 'matched' ? 'text-emerald-800'
        : check.status === 'unverified' ? 'text-slate-700' : 'rounded-lg bg-amber-50 p-3 text-amber-950';
    return <div role="status" aria-label={tool.name + ' website check'} className={'mt-2 space-y-1 break-words text-sm leading-5 ' + tone}>
        {labels[check.status] && <p className="font-semibold">{labels[check.status]}</p>}
        <p>{check.message}</p>
        {check.recommendation && <p>{check.recommendation}</p>}
        {check.checked_at && <p className="text-xs">Checked <time dateTime={check.checked_at}>{date(check.checked_at)}</time></p>}
    </div>;
}

export function ReadHealth({ health, feeds = false, upload = false, active = true, person, operator = false }) {
    if (!health) return null;
    const { state, coverage, availability } = health;
    if (state === 'deferred' && coverage?.retry_at) {
        return <div className="mt-1 space-y-1 text-sm text-amber-800">
            <p>Clarity export limit reached{health.lastRead && ' · Last successful read ' + date(health.lastRead)}</p>
            <p>The next run after <time dateTime={coverage.retry_at}>{date(coverage.retry_at)}</time> can fetch a new summary. No need to reconnect.</p>
        </div>;
    }
    const repair = {
        waiting: 'Run the agent to check this source.',
        stale: 'Refresh the source before using these figures.',
        deferred: 'Retry the import after the earlier reads finish.',
        error: 'Check the selected account and renew access if needed. Then refresh.',
        partial: coverage?.missing?.length ? 'Check the missing dates at the source before refreshing.' : 'Check the report for missing data, then refresh.',
    };
    return <div className={'mt-1 space-y-1 text-sm ' + (['ready', 'waiting'].includes(state) ? 'text-slate-600' : 'text-amber-800')}>
        <p>{states[state]}{health.checked && ' · ' + date(health.checked)}
            {state !== 'ready' && health.lastRead && ' · Last successful read ' + date(health.lastRead)}</p>
        {coverage && <p>Last data checked · {coverage.label}{coverage.start && ' · ' + coverage.start + ' to ' + coverage.end}</p>}
        {coverage?.openDay && <p>The report includes a day that has not closed yet.</p>}
        {coverage?.expectedEnd && coverage.end !== coverage.expectedEnd && <p>Expected through {coverage.expectedEnd}</p>}
        {!!coverage?.missing?.length && <p>Missing dates · {coverage.missing.join(', ')}</p>}
        {availability && (!coverage || coverage.end !== availability.end || coverage.missing?.join() !== availability.missing?.join()) && <p>
            Current feed window · {availability.start} to {availability.end} · {availability.missing.length
                ? 'Missing ' + availability.missing.join(', ') : 'All days present. Rerun to update the report.'}
        </p>}
        {active && repair[state] && <p>{person || 'Business owner'} · {feeds && state !== 'deferred'
            ? 'Check the selected feeds and supply missing days before rerunning the report.'
            : upload ? 'Replace the export with seven closed dates and rerun the report.' : repair[state]}</p>}
        {operator && active && repair[state] && <p>Ask the owner to review Connect your data in their workspace.</p>}
    </div>;
}

const toggle = (list, id) => list.includes(id) ? list.filter(value => value !== id) : [...list, id];
const kinds = { performance: 'Ad costs', website: 'Website events', provider: 'Sales and bookings' };
const dayStates = { partial: 'Missing days', error: 'Import failed', stale: 'Behind schedule', waiting: 'Waiting for data', ready: 'Up to date' };
const option = 'flex items-start gap-3 rounded-lg border border-stone-200 p-3 has-[:checked]:border-brand-dark';
const box = 'mt-0.5 rounded border-stone-300 text-brand-dark';
const secondary = 'rounded-lg border border-stone-300 px-4 py-2 text-sm font-semibold hover:bg-stone-50';

export default function BusinessFeeds({ business, access }) {
    const { sources, agents, selection, version, health } = access;
    const [feeds, setFeeds] = useState(selection);
    const [recipients, setRecipients] = useState(agents.filter(agent => agent.shared).map(agent => agent.uuid));
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState('');
    const removed = feeds.some(id => !sources.some(source => source.uuid === id && source.available));
    const request = (url, data) => {
        setError('');
        setBusy(true);
        router.post(url, data, {
            preserveScroll: true,
            onError: errors => setError(Object.values(errors)[0] || 'Check your selection and retry.'),
            onFinish: () => setBusy(false),
        });
    };
    const save = (ids, hires) => request(route('agents.feeds.save', business.uuid),
        { version, consent: true, feeds: ids, agents: hires });
    const changed = sources.some(s => feeds.includes(s.uuid) !== selection.includes(s.uuid))
        || agents.some(a => recipients.includes(a.uuid) !== a.shared) || feeds.length !== selection.length;

    return <section className="mt-5 rounded-xl border border-stone-200 bg-stone-50 p-4">
        <h3 className="text-lg font-semibold">Business feeds</h3>
        <p className="mt-1 text-sm text-slate-600">Match daily ad costs with enquiries, bookings, sales and refunds. Choose one currency and up to one sales feed and one website feed.</p>
        <ReadHealth health={health} feeds active={agents.some(agent => agent.shared && !agent.paused)} />
        <fieldset disabled={busy} className="mt-5 grid gap-2">
            <legend className="mb-2 text-sm font-semibold">Choose feeds</legend>
            {sources.map(source => <label key={source.uuid} className={option}>
                <input type="checkbox" className={box} checked={feeds.includes(source.uuid)}
                    disabled={!source.available && !feeds.includes(source.uuid)}
                    onChange={() => setFeeds(toggle(feeds, source.uuid))} />
                <span className="min-w-0 break-words text-sm">
                    <strong>{source.name}</strong> · {source.meta ? 'Meta Ads' : kinds[source.kind]} · {source.currency}
                    <span className={'block ' + (source.available && source.state === 'ready' ? 'text-slate-600' : 'text-amber-800')}>
                        {source.available ? dayStates[source.state] : 'Account unavailable'}
                        {source.days != null && ' · ' + source.days + ' of 7 days supplied'}
                        {source.latest && ' · Latest day ' + source.latest}
                        {source.available && source.nextImport && ' · Next import ' + date(source.nextImport)}
                    </span>
                </span>
            </label>)}
            {removed && <button className={secondary} onClick={() => setFeeds(feeds.filter(id => sources.some(s => s.available && s.uuid === id)))}>
                Remove unavailable feeds from selection
            </button>}
        </fieldset>
        {!!agents.length && <fieldset disabled={busy} className="mt-5 grid gap-2 sm:grid-cols-2">
            <legend className="mb-2 text-sm font-semibold">Agents that can read all selected feeds</legend>
            {agents.map(agent => <label key={agent.uuid} className={option}>
                <input type="checkbox" className={box} checked={recipients.includes(agent.uuid)}
                    onChange={() => setRecipients(toggle(recipients, agent.uuid))} />
                <span className="text-sm">{agent.name}{agent.paused && ' (paused)'}</span>
            </label>)}
        </fieldset>}
        <p className="my-4 text-sm text-slate-600">{recipients.length
            ? 'Saving grants read-only access and can start reports for the selected agents. Connected AI apps with access to those agents can read their reports. Paused agents stay paused.'
            : 'You can save feeds without sharing them. No agents will have access to this selection.'}</p>
        {error && <p role="alert" className="mb-3 text-sm text-red-800">{error}</p>}
        {recipients.length > 0 && <p className="mb-3 text-xs text-slate-600">Refreshing runs the agents again using saved days. New data arrives from scheduled imports or your business system.</p>}
        <div className="flex flex-wrap items-center gap-3">
            <button disabled={busy || removed || !feeds.length || !changed} onClick={() => save(feeds, recipients)}
                className="rounded-lg bg-brand-dark px-4 py-2 text-sm font-semibold text-white disabled:opacity-50">
                {recipients.length ? 'Save and share feeds' : 'Save feeds privately'}
            </button>
            {!changed && !removed && agents.some(a => a.shared && !a.paused) &&
                <button className={secondary} disabled={busy} onClick={() => request(route('agents.tools.refresh', [business.uuid, 'business_feeds']), {})}>
                    Refresh reports
                </button>}
            {!!selection.length && <button disabled={busy} className={secondary} onClick={() => save([], [])}>Clear selection and access</button>}
        </div>
        {access.lastClosedDay && <>
            {!changed && !removed && !!selection.length &&
                <CompareFeeds business={business} access={access} kinds={kinds} key={version + access.lastClosedDay} />}
            <SampleDay business={business} day={access.lastClosedDay} kinds={kinds} />
        </>}
    </section>;
}
