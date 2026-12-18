import React, { useState } from 'react';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Head, Link, router } from '@inertiajs/react';
import SideNav from './SideNav';

const STATES = {
    stale:     { label: 'Overdue',    color: 'text-rose-800 bg-rose-50', dot: 'bg-rose-500' },
    failed:    { label: 'Failed',     color: 'text-red-800 bg-red-50', dot: 'bg-red-600' },
    attention: { label: 'Attention',  color: 'text-orange-800 bg-orange-50', dot: 'bg-orange-500' },
    idle:      { label: 'Idle',       color: 'text-amber-800 bg-amber-50', dot: 'bg-amber-400' },
    waiting:   { label: 'Observing',  color: 'text-blue-800 bg-blue-50', dot: 'bg-blue-500' },
    healthy:   { label: 'Healthy',    color: 'text-emerald-800 bg-emerald-50', dot: 'bg-emerald-500' },
    standby:   { label: 'No work due', color: 'text-gray-600 bg-gray-100', dot: 'bg-gray-300' },
};

const RECENT = { finished: 'healthy', completed: 'healthy', no_op: 'waiting', partial: 'attention', failed: 'failed', attention: 'attention' };
const RESULT = {
    finished: 'Finished', completed: 'Completed', no_op: 'No action', attention: 'Warning', partial: 'Partial',
    failed: 'Failed', running: 'Started', no_recent_run: 'No recent result', standby: 'No eligible campaigns',
};

const ago = (hours) => {
    if (hours == null) return '—';
    if (hours < 1) return Math.round(hours * 60) + 'm ago';
    if (hours < 48) return Math.round(hours) + 'h ago';
    return Math.round(hours / 24) + 'd ago';
};
const time = (value) => value && new Date(value).toLocaleString();
const traces = (row) => {
    const filters = new URLSearchParams({ job: row.job, days: row.age_hours > 700 ? '90' : '30' });
    if (row.campaign_id) filters.set('campaign_id', row.campaign_id);
    if (row.run_id) filters.set('run', row.run_id);
    if (row.legacy) filters.set('view', 'legacy');
    return '/admin/agent-observatory?' + filters;
};
const badge = (state) => {
    const style = STATES[state] || STATES.attention;
    return <span className={'inline-block rounded-full px-2.5 py-1 text-xs font-semibold whitespace-nowrap ' + style.color}>{style.label}</span>;
};

function issueText(row) {
    if (row.incident === 'missing_outcome' || (row.is_stale && !row.expected_gap)) return row.note;
    if (row.is_stale) return 'No check in the past ' + row.expected_gap + 'h';
    const count = row.unresolved_streak;
    return [row.note, count + (count === 1 ? ' affected run' : ' consecutive affected runs')].filter(Boolean).join(' · ');
}

export default function AgentHealth({ auth, jobs = [], issues = [], closed = [], last_scan, scan_late }) {
    const [filter, setFilter] = useState('');
    const visible = filter ? jobs.filter(j => j.health === filter) : jobs;

    return (
        <AuthenticatedLayout user={auth.user} contained={false}>
            <Head title="Automation Health — Admin" />
            <div className="flex min-h-screen flex-col bg-gray-50 lg:flex-row">
                <SideNav />
                <main className="w-full min-w-0 max-w-7xl space-y-5 px-4 py-7 lg:p-8">
                    <div className="flex flex-wrap items-center justify-between gap-3">
                        <div>
                            <h1 className="text-2xl font-bold text-gray-950">Automation Health</h1>
                            <p role="status" className={'mt-1 text-sm ' + (scan_late ? 'font-semibold text-red-700' : 'text-gray-600')}>
                                {scan_late && 'Watchdog check overdue or unavailable. '}
                                {last_scan && 'Last scan ' + time(last_scan)}
                            </p>
                        </div>
                        <div className="flex gap-2">
                            <Link href="/admin/agent-observatory" className="rounded-lg bg-brand-primary px-4 py-2 text-sm font-semibold text-white">Agent Observatory</Link>
                            <button type="button" onClick={() => router.reload()} className="rounded-lg border border-gray-300 bg-white px-4 py-2 text-sm font-semibold text-gray-800">Refresh</button>
                        </div>
                    </div>

                    <section aria-label="Job health" className="grid grid-cols-2 gap-2 sm:grid-cols-4 xl:grid-cols-7">
                        {Object.entries(STATES).map(([state, style]) => (
                            <button key={state} type="button" aria-pressed={filter === state}
                                aria-label={style.label + ' ' + jobs.filter(j => j.health === state).length}
                                onClick={() => setFilter(filter === state ? '' : state)}
                                className={'rounded-xl border border-gray-200 bg-white p-3 text-left shadow-sm hover:border-gray-400 ' + (filter === state ? 'ring-2 ring-brand-primary' : '')}>
                                <span className="flex items-center gap-1.5 text-xs font-medium text-gray-600">
                                    <span className={'h-2 w-2 rounded-full ' + style.dot} />{style.label}
                                </span>
                                <span className="mt-1 block text-2xl font-bold tabular-nums text-gray-950">{jobs.filter(j => j.health === state).length}</span>
                            </button>
                        ))}
                    </section>

                    <section className="overflow-hidden rounded-xl border border-gray-200 bg-white shadow-sm">
                        <div className="px-5 py-4">
                            <h2 className="font-semibold text-gray-950">Current issues ({issues.length})</h2>
                            <p className="mt-1 text-sm text-gray-600">The watchdog requests one admin alert per overdue check, missing outcome or streak of three unresolved runs. Delivery depends on notification settings.</p>
                        </div>
                        {issues.length === 0 && <p className="px-5 pb-4 text-sm text-gray-600">No current warnings or missed checks detected.</p>}
                        <ul className="max-h-96 overflow-y-auto">
                            {issues.map(row => (
                                <li key={row.job + row.scope} className="flex flex-wrap items-center justify-between gap-2 border-t border-gray-100 px-5 py-3 text-sm">
                                    <div className="min-w-0">
                                        <div className="flex flex-wrap items-center gap-2">
                                            {badge(row.health)}
                                            <span className="break-all font-medium text-gray-900">{row.job}</span>
                                            {row.scope && <span className="text-gray-600">{row.scope}</span>}
                                        </div>
                                        <p className="mt-1 text-gray-600">{issueText(row)}</p>
                                    </div>
                                    <div className="flex items-center gap-3">
                                        <span title={time(row.escalated_at)} className="text-xs text-gray-600">
                                            {row.escalated_at ? 'Escalation attempted' : row.escalate ? 'Due for escalation' : 'Monitoring'}
                                        </span>
                                        <Link href={traces(row)} className="font-semibold text-brand-primary hover:underline">Inspect traces</Link>
                                    </div>
                                </li>
                            ))}
                        </ul>
                        {closed.length > 0 && (
                            <details className="border-t border-gray-200 px-5 py-3 text-sm">
                                <summary className="cursor-pointer font-semibold text-gray-800">Recently closed ({closed.length})</summary>
                                <p className="mt-2 text-xs text-gray-500">An alert closes when the condition clears or the check no longer applies.</p>
                                {closed.map(row => (
                                    <div key={row.id} className="mt-2 flex flex-wrap justify-between gap-2">
                                        <Link className="break-all text-brand-primary hover:underline" href={traces(row)}>
                                            {row.job}{row.campaign_id ? ' · Campaign ' + row.campaign_id : ''} · {row.reason.replaceAll('_', ' ')}
                                        </Link>
                                        <span className="text-gray-500">{time(row.started)} – {time(row.closed)}</span>
                                    </div>
                                ))}
                            </details>
                        )}
                    </section>

                    <section className="overflow-hidden rounded-xl border border-gray-200 bg-white shadow-sm">
                        <div className="px-5 py-4">
                            <div className="flex flex-wrap items-center gap-3">
                                <h2 className="font-semibold text-gray-950">Job types ({visible.length})</h2>
                                {filter && <button type="button" className="text-sm text-brand-primary hover:underline" onClick={() => setFilter('')}>Show all jobs</button>}
                            </div>
                            <p className="mt-1 text-sm text-gray-600">Each job appears once, using its most serious current result. Idle means at least three no-action runs without a known wait. A completed check can simply mean that work was queued.</p>
                        </div>
                        <div className="overflow-x-auto">
                            <table className="min-w-full divide-y divide-gray-200 text-left text-sm" aria-label="Job results">
                                <thead className="bg-gray-50 text-xs font-medium uppercase tracking-wide text-gray-600">
                                    <tr>{['Job / scope', 'Health', 'Latest result', 'Warnings', 'Errors', 'Recent runs'].map(h => <th key={h} className="px-4 py-3">{h}</th>)}</tr>
                                </thead>
                                <tbody className="divide-y divide-gray-100">
                                    {visible.map(j => (
                                        <tr key={j.job}>
                                            <td className="px-4 py-3">
                                                <Link className="font-medium text-gray-900 hover:underline" href={traces(j)}>{j.job}</Link>
                                                <div className="mt-1 text-xs text-gray-500">
                                                    {[j.scope, j.campaign_count > 1 ? j.campaign_count + ' campaigns checked for health' : '',
                                                        j.expected_gap ? 'Max gap ' + j.expected_gap + 'h' : j.health === 'standby' ? '' : 'No fixed deadline'].filter(Boolean).join(' · ')}
                                                </div>
                                            </td>
                                            <td className="px-4 py-3">{badge(j.health)}
                                                {j.note && <p className="mt-1 min-w-32 text-xs text-gray-600">{j.note}</p>}
                                            </td>
                                            <td className="px-4 py-3 text-gray-700" title={time(j.last_run_at)}>
                                                {RESULT[j.last_status] || j.last_status}
                                                <span className="block text-xs text-gray-500">{ago(j.age_hours)}</span>
                                            </td>
                                            <td className="px-4 py-3 tabular-nums">{j.warnings ?? '—'}</td>
                                            <td className="px-4 py-3 tabular-nums">{j.errors ?? '—'}</td>
                                            <td className="px-4 py-3">
                                                <div className="flex gap-1">
                                                    {[...(j.recent || [])].reverse().map((r, i) => (
                                                        <span key={i} title={[time(r.at), RESULT[r.status] || r.status].join(' · ')}
                                                            className={'h-3 w-2 rounded-sm ' + (STATES[RECENT[r.status]] || STATES.standby).dot} />
                                                    ))}
                                                </div>
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    </section>
                </main>
            </div>
        </AuthenticatedLayout>
    );
}
