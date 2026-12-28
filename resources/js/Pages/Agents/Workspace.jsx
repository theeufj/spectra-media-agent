import { ChangeReview, DeliveryEvidence, OwnerMonitor, PagesChecked } from './SiteMonitoring';
import { useRef, useState } from 'react';
import { flushSync } from 'react-dom';
import { Head, Link, router, useForm, usePage, usePoll } from '@inertiajs/react';
import {
    ArrowPathIcon, ArrowTrendingUpIcon, BookOpenIcon, CalendarDaysIcon, ChartBarIcon, CheckCircleIcon, ChevronRightIcon, ClockIcon,
    CircleStackIcon, ClipboardDocumentListIcon, DocumentArrowDownIcon, DocumentChartBarIcon, ExclamationTriangleIcon, LinkIcon, MagnifyingGlassIcon, PaintBrushIcon, PlusIcon,
    ScaleIcon, TagIcon, UserPlusIcon,
} from '@heroicons/react/24/outline';
import { reportViewed } from '@/utils/portalAnalytics';
import PilotBrief from './PilotBrief';
import AgentLayout from '@/Layouts/AgentLayout';
import { Field, SUBMIT } from '@/Components/Forms';
import { Citation } from '@/Components/Agents/KnowledgeSources';
import OwnerReviews from '@/Components/Agents/OwnerReviews';
import AssignmentForm from './AssignmentForm';
import DataSources from './DataSources';
import AgentAccess from './AgentAccess';
import ActionPlan, { PlanSummary } from './ActionPlan';
import MarketingManager from './MarketingManager';

const ICONS = {
    seo_auditor: MagnifyingGlassIcon, paid_media_manager: ArrowTrendingUpIcon, tag_manager: TagIcon,
    conversion_manager: CheckCircleIcon, reporting_analyst: ChartBarIcon, competitor_analyst: ScaleIcon,
    ad_creative_producer: PaintBrushIcon, crm_lifecycle_manager: UserPlusIcon,
    social_media_manager: CalendarDaysIcon, content_marketing_manager: BookOpenIcon,
};
const BUTTON = 'inline-flex min-h-10 items-center justify-center gap-2 rounded-lg border border-stone-300 bg-white px-4 py-2 text-sm font-semibold text-slate-800 hover:bg-stone-50 disabled:opacity-50';
const PRIMARY = 'inline-flex min-h-10 items-center justify-center gap-2 rounded-lg bg-brand-dark px-4 py-2 text-sm font-semibold text-white hover:bg-brand-darker disabled:opacity-50';
const PANEL = 'min-w-0 rounded-2xl border border-stone-200 bg-white p-5 shadow-sm sm:p-6';
const LABELS = { awaiting_approval: 'Needs approval', waiting_for_data: 'Waiting for data', active: 'Active', queued: 'Queued', running: 'Running', failed: 'Failed', cancelled: 'Cancelled', paused: 'Paused', completed: 'Completed', pending: 'Pending' };
const waiting = (item) => ['queued', 'running', 'awaiting_approval', 'waiting_for_data'].includes(item.status);
const running = (item) => ['queued', 'running'].includes(item.status);
const periodHint = { daily: 'an earlier day', weekly: 'an earlier Sunday', monthly: 'the last day of an earlier month' };
const version = (item) => [item.period, item.revision ? 'Version ' + item.revision : ''].filter(Boolean).join(' · ');
const timestamp = (value, timezone, timeStyle = 'short') => value ? new Date(value).toLocaleString('en-AU', { timeZone: timezone || 'UTC', dateStyle: 'medium', timeStyle }) : '';
const activityTime = (item) => (item.report && item.finished) || item.requested;
const TITLES = { publish_tag: 'Live GTM change', audit: 'SEO audit', recheck: 'SEO recheck', inspect: 'Tag check', report: 'Performance report', draft: 'Ad draft', compare: 'Competitor comparison', review: 'Budget review', reconcile: 'Conversion check', review_pipeline: 'Pipeline review', plan_social: 'Social calendar', plan_content: 'Editorial brief' };
const RUN = { audit: 'Run audit', recheck: 'Recheck page', inspect: 'Check tags', report: 'Create report', draft: 'Draft ads', compare: 'Compare pages', review: 'Review spend', reconcile: 'Check conversions', review_pipeline: 'Review pipeline', plan_social: 'Draft social posts', plan_content: 'Create editorial brief' };

function ProgressUpdates({ frequency, withManager, withChecks }) {
    usePoll(frequency, { only: ['hires', 'enabled', 'canApprove', ...(withManager ? ['manager'] : []), ...(withChecks ? ['tools'] : [])] });
    return null;
}

function WebsiteWarnings({ tools, onReview }) {
    const excluded = tools.filter(tool => tool.website_check?.status === 'mismatch');
    const mixed = tools.filter(tool => tool.website_check?.status === 'mixed');
    const first = excluded[0] ?? mixed[0];
    if (!first) return null;
    return <div className="mb-5 flex flex-wrap items-center justify-between gap-3 rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm leading-6 text-amber-950">
        <div role="status" className="min-w-0 flex-1 basis-60">
            <p className="flex items-center gap-2 font-semibold"><ExclamationTriangleIcon className="h-5 w-5" aria-hidden="true" />Check your website connections</p>
            {!!excluded.length && <p>Agents exclude {excluded.map(tool => tool.name).join(', ')} from new reports because the website doesn’t match.</p>}
            {!!mixed.length && <p>Data may include other websites or apps · {mixed.map(tool => tool.name).join(', ')}</p>}
        </div>
        <button className={BUTTON} onClick={() => onReview(first.key)}>Review sources</button>
    </div>;
}

function AgentIcon({ role }) {
    const Icon = ICONS[role] || DocumentChartBarIcon;
    return <span className="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-orange-50 text-brand-darker"><Icon className="h-5 w-5" aria-hidden="true" /></span>;
}

function AssignAgent({ business, roles, onAssigned }) {
    const [saving, setSaving] = useState(null);
    const [error, setError] = useState('');
    function assign(role) {
        if (saving) return;
        setSaving(role);
        setError('');
        router.post(route('admin.agents.assign', business.uuid), { role }, {
            onSuccess: () => onAssigned(role),
            onError: (errors) => setError(Object.values(errors)[0] || 'Could not assign this agent. Try again.'),
            onFinish: () => setSaving(null),
        });
    }
    return <section>
        <h2 className="text-2xl font-semibold tracking-tight">Assign an agent</h2>
        <p className="mt-2 text-sm leading-6 text-slate-600">Choose an agent. The business owner connects its sources in their workspace.</p>
        {error && <p role="alert" className="mt-3 text-sm text-red-800">{error}</p>}
        <div className="mt-5 grid gap-3 sm:grid-cols-2">
            {roles.map((role) => <button key={role.key} type="button" onClick={() => assign(role.key)}
                aria-label={'Assign ' + role.name} disabled={!!saving}
                className="flex flex-col items-start rounded-xl border border-stone-200 bg-white p-5 text-left hover:border-brand-dark hover:shadow-sm disabled:opacity-60">
                <span className="flex w-full items-center justify-between gap-3">
                    <AgentIcon role={role.key} />
                    <span className="inline-flex items-center gap-1 text-sm font-semibold text-brand-darker">
                        {saving === role.key ? 'Assigning…' : <><PlusIcon aria-hidden="true" className="h-4 w-4" />Assign</>}
                    </span>
                </span>
                <span className="mt-3 font-semibold">{role.name}</span>
                <span className="mt-1 text-sm leading-6 text-slate-600">{role.description}</span>
            </button>)}
        </div>
    </section>;
}

function Access({ business, contacts, teamMembers, invitations, enabled }) {
    const { data, setData, post, processing, errors, reset } = useForm(teamMembers ? { email: '', role: 'member' } : { email: '' });
    const member = data.role === 'member';
    return (
        <section className={PANEL}>
            <h2 className="text-xl font-semibold tracking-tight">Business access</h2>
            <p className="mt-2 text-sm leading-6 text-slate-600">{member ? 'Team members can see all workspace reports and give feedback on drafts shared with them. Owners manage connections and approvals.' : 'Owners can connect sources, view reports and respond to approval requests.'}</p>
            {enabled && <form className={'my-6 grid items-start gap-3 ' + (teamMembers ? 'sm:grid-cols-[auto_1fr_auto]' : 'sm:grid-cols-[1fr_auto]')} onSubmit={(e) => {
                e.preventDefault();
                post(route('admin.agents.invite', business.uuid), { preserveScroll: true, onSuccess: () => reset() });
            }}>
                {teamMembers && <label className="text-sm font-medium">Workspace role
                    <select className="mt-1.5 block w-full rounded-lg border-stone-300" value={data.role} onChange={(e) => setData('role', e.target.value)}>
                        <option value="member">Team member</option>
                        <option value="owner">Owner</option>
                    </select>
                    {errors.role && <span role="alert" className="text-red-700">{errors.role}</span>}
                </label>}
                <Field id="email" label={member ? 'Team member email' : 'Owner email'} type="email" required value={data.email} onChange={(e) => setData('email', e.target.value)} error={errors.email} />
                <div className="sm:pt-[26px]"><button className={SUBMIT} disabled={processing}>Send invitation</button></div>
            </form>}
            <p className="text-sm text-slate-600">Links expire after seven days. Sending a new link to the same address replaces the old one.</p>
            {invitations.map((invitation) => <div key={invitation.id} className="mt-4 flex flex-wrap items-center gap-3 border-t border-stone-100 pt-4 text-sm">
                <span className="mr-auto break-all">{invitation.email}</span>
                <span>{invitation.member ? 'Team member' : 'Owner'}</span>
                <span className="font-medium text-amber-800">{invitation.expired ? 'Expired' : 'Invited'}</span>
                <button type="button" className={BUTTON} onClick={() => router.delete(route('admin.agents.revoke', [business.uuid, invitation.id]), { preserveScroll: true })}>Revoke</button>
            </div>)}
            {contacts.map((email) => {
                const person = teamMembers?.find((item) => item.email === email);
                return <div key={email} className="mt-4 flex flex-wrap items-center justify-between gap-3 border-t border-stone-100 pt-4 text-sm">
                    <span className="mr-auto break-all">{email}</span>
                    {teamMembers && <span>{person ? 'Team member' : 'Owner'}</span>}
                    <span className="font-medium text-emerald-800">Joined</span>
                    {person && <button type="button" className={BUTTON} onClick={() => {
                        if (window.confirm('Remove ' + email + ' from this business and withdraw their creative reviews?')) {
                            router.delete(route('admin.agents.members.remove', [business.uuid, person.uuid]), { preserveScroll: true });
                        }
                    }}>Remove member</button>}
                </div>;
            })}
        </section>
    );
}

function BusinessRecommendations({ knowledge }) {
    const { guidance = [], warning } = knowledge ?? {};
    if (!guidance.length && !warning) return null;

    return <section aria-label="Business Knowledge" className="mt-5 rounded-xl border border-stone-200 bg-stone-50 p-4 text-sm leading-6">
        <h4 className="flex items-center gap-2 font-semibold">
            <BookOpenIcon aria-hidden="true" className="h-5 w-5 shrink-0 text-brand-dark" />
            {guidance.length ? 'Recommendations from Business Knowledge' : 'Business Knowledge'}
        </h4>
        {warning && <p role="status" className="mt-2 text-amber-900">{warning}</p>}
        {guidance.map((entry, i) => <div key={i} className="mt-3 break-words border-t border-stone-200 pt-3">
            <h5 className="font-semibold">{entry.title}</h5>
            <p className="text-slate-600">{entry.detail}</p>
            <p className="mt-1 font-medium">{entry.recommendation}</p>
            {!!entry.sources?.length && <ul aria-label="Sources" className="mt-2 space-y-1 text-xs leading-5 text-slate-600">
                {entry.sources.map((source, index) => <li key={index}><Citation source={source} /></li>)}
            </ul>}
        </div>)}
    </section>;
}

function reveal(element) {
    element?.focus({ preventScroll: true });
    element?.scrollIntoView?.({ block: 'start' });
}

function RelatedInvestigations({ investigations, hire, item, timezone, onOpen }) {
    if (item.outdated || !item.uuid) return null;
    const related = investigations.filter((run) => run.tasks.some((task) =>
        task.status === 'completed' && task.agent_uuid === hire.uuid && task.work_uuid === item.uuid));
    if (!related.length) return null;

    return <div className="mt-4 rounded-xl bg-stone-50 px-4 py-2 text-sm">
        <p className="pt-1 text-xs font-semibold text-slate-600">Used by Marketing Manager</p>
        <ul aria-label="Related investigations" className="divide-y divide-stone-200">
            {related.map((run) => <li key={run.uuid}>
                <button type="button" className="flex min-h-10 w-full flex-wrap items-center gap-x-2 py-1 text-left font-semibold text-brand-darker hover:underline"
                    onClick={() => onOpen(run.uuid)}>
                    <span>View investigation · {run.label}</span>
                    <span className="ml-auto flex items-center gap-1">
                        <time className="text-xs font-normal text-slate-600" dateTime={run.created_at}>{timestamp(run.created_at, timezone, 'medium')}</time>
                        <ChevronRightIcon className="h-4 w-4" aria-hidden="true" />
                    </span>
                </button>
            </li>)}
        </ul>
    </div>;
}

function Report({ item, timezone, owner, reportRef, onBack, children }) {
    const report = item.report;
    return (
        <article id="agent-report" ref={reportRef} tabIndex={-1} aria-labelledby="agent-report-title" aria-describedby="agent-report-time"
            className={PANEL + ' scroll-mt-6 focus-visible:outline-brand-dark'}>
            <div className="mb-4 flex flex-wrap items-center justify-between gap-2 text-xs font-semibold text-slate-500">
                {item.outdated
                    ? <span className="flex items-center gap-1.5 text-amber-800"><ExclamationTriangleIcon className="h-4 w-4" /> Earlier version</span>
                    : <span className="flex items-center gap-1.5 text-emerald-800"><CheckCircleIcon className="h-4 w-4" /> Completed</span>}
                <time id="agent-report-time" dateTime={activityTime(item)}>{timestamp(activityTime(item), timezone, 'medium')}</time>
                <button type="button" className="py-1 text-sm text-brand-darker hover:underline" onClick={onBack}>Back to activity</button>
            </div>
            {item.outdated && <p role="status" className="mb-4 rounded-lg bg-amber-50 p-3 text-sm text-amber-950">Source data or the published report has changed. Check for a corrected version before using these figures.</p>}
            <div className="flex flex-wrap items-start justify-between gap-3">
                <div>
                    <h3 id="agent-report-title" className="text-2xl font-semibold tracking-tight">{report.title}</h3>
                    {item.period && <p className="mt-1 text-sm font-semibold text-slate-600">{version(item)}</p>}
                </div>
                {item.pdf_url && <a className={BUTTON} href={item.pdf_url} download>
                    <DocumentArrowDownIcon aria-hidden="true" className="h-4 w-4" />Download PDF
                </a>}
            </div>
            <p className="mt-2 break-all text-xs text-slate-500">{item.target}</p>
            <p className="mt-3 break-words leading-7 text-slate-700">{report.summary}</p>
            {children}
            {!!report.metrics?.length && <dl className="mt-5 grid gap-2 [grid-template-columns:repeat(auto-fit,minmax(min(100%,8rem),1fr))]">
                {report.metrics.map((metric, i) => <div key={i} className="rounded-xl bg-stone-50 p-4">
                    <dt className="text-xs font-medium text-slate-600">{metric.label}</dt>
                    <dd className="mt-1 break-words text-xl font-semibold tracking-tight tabular-nums">{metric.value}</dd>
                </div>)}
            </dl>}
            {owner && <BusinessRecommendations knowledge={report.knowledge} />}
            {!!report.pages?.length && <PagesChecked pages={report.pages} />}
            <ul className="mt-5 divide-y divide-stone-200">
                {report.findings?.map((finding, i) => {
                    const warn = ['critical', 'warning'].includes(finding.severity);
                    const Icon = warn ? ExclamationTriangleIcon : finding.severity === 'good' ? CheckCircleIcon : ChevronRightIcon;
                    return <li key={i} className="flex items-start gap-3 py-5 last:pb-0">
                        <Icon aria-label={finding.severity} className={'mt-0.5 h-5 w-5 shrink-0 ' + (warn ? 'text-amber-700' : finding.severity === 'good' ? 'text-emerald-700' : 'text-brand-dark')} />
                        <div className="min-w-0 break-words">
                            <h4 className="font-semibold">{finding.title}</h4>
                            <p className="mt-1 whitespace-pre-line text-sm leading-6 text-slate-600">{finding.detail}</p>
                            {finding.recommendation && <p className="mt-2 text-sm font-medium leading-6">{finding.recommendation}</p>}
                        </div>
                    </li>;
                })}
            </ul>
        </article>
    );
}

function StaffTime({ business, item, enabled }) {
    const { data, setData, post, reset, processing, errors } = useForm({ minutes: '' });
    const [editing, edit] = useState(false);
    return <div className="flex w-full flex-wrap items-center gap-x-3 gap-y-1 text-xs text-slate-600">
        <span>{item.staff_minutes || 0} min of staff time</span>
        {enabled && !editing && <button className="py-1 font-semibold text-brand-darker hover:underline" onClick={() => edit(true)}>Log time</button>}
        {enabled && editing && <form className="flex flex-wrap items-center gap-3" onSubmit={(event) => {
            event.preventDefault();
            post(route('admin.agents.minutes', [business.uuid, item.uuid]), {
                preserveScroll: true, onSuccess: () => { reset(); edit(false); },
            });
        }}>
            <input required type="number" min={1} max={1440} step={1} value={data.minutes} aria-label="Minutes to add"
                className="w-24 rounded-lg border-stone-300 text-sm" onChange={(event) => setData('minutes', event.target.value)} />
            <button className="font-semibold text-brand-darker" disabled={processing}>Add minutes</button>
            <button type="button" className="font-medium" disabled={processing} onClick={() => edit(false)}>Cancel</button>
            {errors.minutes && <span role="alert" className="text-red-800">{errors.minutes}</span>}
        </form>}
    </div>;
}

function Request({ item, timezone, canApprove, busy, post, inspecting }) {
    if (item.status === 'awaiting_approval') return <section id={'request-' + item.uuid} tabIndex={-1} className="scroll-mt-6 rounded-2xl border border-amber-200 bg-amber-50 p-5">
        <h3 className="font-semibold">{TITLES[item.action]} needs business approval</h3>
        {item.period && <p className="mt-2 text-sm font-semibold">{version(item)}</p>}
        <p className="mt-2 break-all text-sm">{item.target}</p>
        {item.replaced && <p className="mt-2 text-sm font-semibold">The source data changed. This new request needs a fresh decision.</p>}
        {item.action === 'publish_tag' ? <div className="mt-3">
            {item.proposal ? <ChangeReview plan={item.proposal} /> : <p>Change details unavailable. Request a fresh inspection.</p>}
            {inspecting && <p className="mt-3">Finish or decline the pending inspection before approving publication.</p>}
            <p className="mt-3 font-semibold">Approval authorises publication to the live container. The request expires {timestamp(item.deadline, timezone)}.</p>
        </div> : <p className="mt-2 text-sm leading-6 text-amber-950">This request produces a report or draft only. Approval expires {timestamp(item.deadline, timezone)}.</p>}
        {canApprove && <div className="mt-4 flex flex-wrap gap-3">
            <button disabled={busy || (item.action === 'publish_tag' && (!item.proposal || inspecting))} className={PRIMARY} onClick={() => post('agents.decide', item.uuid, { approve: true })}>{item.action === 'publish_tag' ? 'Approve live change' : 'Approve once'}</button>
            <button disabled={busy} className={BUTTON} onClick={() => post('agents.decide', item.uuid, { approve: false })}>Decline</button>
        </div>}
    </section>;
    if (item.status === 'waiting_for_data') return <div role="status" className="rounded-xl bg-amber-50 p-5 text-sm text-amber-950">
        <p className="font-semibold">Waiting for data · {version(item)}</p>
        <p className="mt-1 leading-6">{item.failure || 'One or more sources have yet to send a complete day.'}</p>
        {item.deadline && <p className="mt-1 text-xs">Retrying until {timestamp(item.deadline, timezone)} ({timezone}).</p>}
    </div>;
    return <div role="status" className="flex items-center gap-3 rounded-xl bg-stone-100 p-5 text-sm">
        <ArrowPathIcon className="h-5 w-5 shrink-0 motion-safe:animate-spin" />
        {[TITLES[item.action], version(item), LABELS[item.status]].filter(Boolean).join(' · ')}
        {item.scan && <span>· {item.scan.checked} checked · {item.scan.pending ? item.scan.pending + ' queued' : 'Preparing report'}</span>}
    </div>;
}

function AgentDetails({ business, hire, contentUrl, studioUrl, wordpressUrl, operator, canApprove, enabled, onEdit, requestedWork, sources, ownerWorkspaceUrl, onConnect, investigations, onInvestigation }) {
    const [selected, select] = useState(requestedWork);
    const reportRef = useRef(null);
    const activityRef = useRef(null);
    const showReport = (uuid) => {
        // Render the requested run before moving focus, even when the title stays the same.
        flushSync(() => select(uuid));
        reveal(reportRef.current);
        if (!operator && reportRef.current && hire.items.some(item => item.uuid === uuid && item.report)) {
            reportViewed(uuid);
        }
    };
    const [busy, setBusy] = useState(false);
    const [confirm, setConfirm] = useState(false);
    const [error, setError] = useState('');
    const [periodEnd, setPeriodEnd] = useState('');
    const current = hire.items[0];
    const awaitingOwner = hire.ownerSetup && hire.status === 'pending';
    const pending = hire.items.filter(waiting);
    // The request selected in a brief should precede any unrelated approvals.
    if (requestedWork) pending.sort((a, b) => Number(b.uuid === requestedWork) - Number(a.uuid === requestedWork));
    const report = hire.items.find((item) => item.uuid === selected && item.report) || hire.items.find((item) => item.report);
    const inputs = operator && hire.connected ? sources.filter((source) => hire.settings.source_ids?.includes(source.uuid)) : [];
    const revoked = inputs.some((source) => source.revoked_at);
    const actions = Object.entries(hire.modes || {}).filter(([, mode]) => mode !== 'blocked');
    const changing = pending.some((item) => item.action === 'publish_tag');
    const canInspect = hire.monitored && pending.every((item) => item.action === 'publish_tag' && item.status === 'awaiting_approval');
    const canRun = enabled && !revoked && hire.status === 'active' && hire.managed && (!pending.length || hire.connected || canInspect);
    const post = (name, id, payload) => {
        if (busy) return;
        setError('');
        setBusy(true);
        router.post(route(name, [business.uuid, id]), payload, {
            preserveScroll: true, onFinish: () => setBusy(false),
            onSuccess: (page) => {
                // A decision updates the current plan even while reading an earlier report.
                if (name === 'agents.plan.decide') return;
                // An unchanged backfill reuses the previous release, even outside the ten most recent runs.
                select(page.props.requestedWork ?? null);
                setConfirm(false);
                setPeriodEnd('');
            },
            onError: (errors) => setError(Object.values(errors)[0]),
        });
    };
    const transition = (change) => post('admin.agents.transition', hire.uuid, { version: hire.version, change });

    return (
        <div id={'hire-' + hire.uuid} className="min-w-0 space-y-5">
            <section className={PANEL}>
                <div className="flex flex-wrap items-center gap-3">
                    <h2 className="mr-auto text-2xl font-semibold tracking-tight">{hire.name}</h2>
                    <span className={'rounded-full px-3 py-1 text-xs font-semibold ' + (hire.status === 'active' ? 'bg-emerald-50 text-emerald-800' : 'bg-stone-100 text-stone-700')}>{awaitingOwner ? 'Awaiting setup' : LABELS[hire.status]}</span>
                </div>
                {awaitingOwner ? <div className="mt-3 space-y-3 text-sm text-slate-600">
                    <p>{onConnect ? 'Connect a source to start this agent.' : 'Waiting for the business owner to connect sources.'}</p>
                    {onConnect && <button className={PRIMARY} onClick={onConnect}>Connect sources</button>}
                    {ownerWorkspaceUrl && <Link href={ownerWorkspaceUrl} className={BUTTON}>Open owner workspace</Link>}
                </div> : <p className="mt-2 break-all text-sm text-slate-600">{hire.url}</p>}
                {hire.monitored && hire.monitorScope && <p className="mt-2 break-words text-sm text-slate-600">
                    Up to {hire.monitorScope.page_limit} pages · {hire.monitorScope.paths?.split('\n').join(', ') || 'Starting page only'}
                    {hire.monitorScope.event_name && ' · ' + hire.monitorScope.event_name + ' → ' + hire.monitorScope.destination}
                    {hire.monitorScope.search_console && ' · Search Console'}
                    {hire.monitorScope.rendered && ' · Rendered HTML'}
                    {hire.monitorScope.managed_gtm && ' · ' + hire.monitorScope.container_id}
                </p>}
                {!!inputs.length && <p className="mt-2 break-words text-sm text-slate-600">
                    {hire.settings.currency} · {inputs.map((source) => source.name + (source.revoked_at ? ' (revoked)' : '')).join(' · ')}
                </p>}
                {revoked && hire.status !== 'cancelled' && <p role="alert" className="mt-3 rounded-lg bg-amber-50 p-3 text-sm text-amber-950">
                    Edit this assignment to replace the revoked source before the next run.
                </p>}
                {hire.nextRun && <p className="mt-3 flex items-center gap-2 text-sm text-slate-600"><ClockIcon className="h-4 w-4 shrink-0" /> Next {hire.recurrence || 'weekly'} check · {timestamp(hire.nextRun, hire.timezone)} ({hire.timezone})</p>}
                {!operator && enabled && canApprove && hire.status === 'active' && hire.monitorVersion != null &&
                    <OwnerMonitor key={hire.uuid + hire.monitorVersion} hire={hire} business={business} />}
                {operator && canRun && hire.connected && !!actions.length && <div className="mt-4 rounded-lg bg-stone-50 p-3">
                    <Field id="period-end" label="Period end (optional)" type="date" className="max-w-[15rem]" disabled={busy}
                        value={periodEnd} onChange={(event) => setPeriodEnd(event.target.value)}
                        hint={'Leave blank for the latest closed period or select ' + periodHint[hire.settings.period] + ' to backfill.'} />
                </div>}
                {operator && hire.status !== 'cancelled' && <div className="mt-5 flex flex-wrap gap-2">
                    {canRun && actions.map(([action, mode]) =>
                        <button key={action} className={PRIMARY} disabled={busy}
                            onClick={() => post('admin.agents.run', hire.uuid, {
                                version: hire.version, action, key: hire.requestKey, ...(periodEnd && hire.connected ? { period_end: periodEnd } : {}),
                            })}>
                            {mode === 'approval' ? 'Request approval · ' + TITLES[action] : hire.monitored && action === 'recheck' ? 'Recheck pages' : RUN[action]}
                        </button>)}
                    {enabled && business.website && !hire.ownerSetup && <button className={BUTTON} disabled={busy} onClick={onEdit}>Edit assignment</button>}
                    {hire.managed && hire.status !== 'pending' && (enabled || hire.status === 'active') && <button className={BUTTON} disabled={busy}
                        onClick={() => transition(hire.status === 'active' ? 'pause' : 'resume')}>{hire.status === 'active' ? 'Pause' : 'Resume'}</button>}
                    {hire.managed && !confirm && <button className="min-h-10 px-3 text-sm font-semibold text-red-700" disabled={busy} onClick={() => setConfirm(true)}>End assignment</button>}
                </div>}
                {confirm && <div className="mt-4 space-y-3 rounded-lg bg-red-50 p-4 text-sm">
                    <p>End this assignment and cancel open requests? Previous reports will remain available.</p>
                    <button className={BUTTON} disabled={busy} onClick={() => transition('cancel')}>Confirm end</button>
                    <button className="ml-4 font-semibold" onClick={() => setConfirm(false)}>Keep assignment</button>
                </div>}
                {error && <p className="mt-4 text-sm text-red-800" role="alert">{error}</p>}
            </section>

            {pending.map((item) => <Request key={item.uuid} item={item} timezone={hire.timezone} canApprove={canApprove} busy={busy} post={post} inspecting={pending.some((entry) => entry.action === 'inspect')} />)}
            {current?.status === 'failed' && <div role="alert" className="rounded-xl bg-red-50 p-5 text-sm text-red-800">
                <p className="font-semibold">The latest request failed</p><p className="mt-2">{current.failure}</p>
                {report && <p className="mt-2">The report below is from an earlier run.</p>}
            </div>}
            {hire.plan && <ActionPlan plan={hire.plan} busy={busy}
                formatTime={(value) => timestamp(value, hire.timezone)}
                otherReport={report && report.uuid !== hire.plan.work_uuid}
                canDecide={enabled && !operator && canApprove && hire.status === 'active' && !revoked}
                onDecide={(key, decision) => post('agents.plan.decide', hire.plan.work_uuid, { revision: hire.plan.revision, key, decision })} />}
            {operator && canRun && !changing && report?.proposal && <ChangeReview plan={report.proposal}>
                <button className={BUTTON} disabled={busy} onClick={() => post('admin.agents.change', report.uuid, { version: hire.version })}>
                    Request owner approval
                </button>
            </ChangeReview>}
            {report && <Report item={report} timezone={hire.timezone} owner={!operator && canApprove}
                reportRef={reportRef} onBack={() => reveal(activityRef.current)}>
                {report.report.delivery && <DeliveryEvidence key={report.uuid} item={report} business={business} retest={hire.ownerSetup}
                    canRecord={!operator && enabled && canApprove && hire.status === 'active' && report === current && !report.outdated && report.receiptEligible} />}
                {!operator && enabled && canApprove && hire.status === 'active' && report === current && !report.outdated && <>
                    {hire.role === 'social_media_manager' && contentUrl && <Link className={BUTTON + ' mt-4'} href={contentUrl} data={{ draft: report.uuid }}>
                        <CalendarDaysIcon className="h-4 w-4" />Review captions in Content Studio
                    </Link>}
                    {hire.role === 'content_marketing_manager' && studioUrl && <Link className={BUTTON + ' mt-4 mr-2'} href={studioUrl} data={{ draft: report.uuid }}>
                        <PaintBrushIcon className="h-4 w-4" />Open image brief in Creative Studio
                    </Link>}
                    {hire.role === 'content_marketing_manager' && (wordpressUrl
                        ? <Link className={BUTTON + ' mt-4'} href={wordpressUrl} data={{ draft: report.uuid }}>
                            <BookOpenIcon className="h-4 w-4" />Review WordPress title and excerpt
                        </Link>
                        : <p className="mt-3 text-sm text-slate-600">You can copy these drafts into your editor. WordPress previews require an active SEO Auditor and a verified page connection.</p>)}
                </>}
                <RelatedInvestigations investigations={investigations} hire={hire} item={report} timezone={business.timezone} onOpen={onInvestigation} />
            </Report>}
            {!current && !awaitingOwner && <p className="rounded-xl border border-dashed border-stone-300 p-6 text-sm leading-6 text-slate-600">
                {operator ? 'No runs yet. Use an enabled action above or wait for the next scheduled check.' : 'No reports yet. Your team will share results here after the first run.'}
            </p>}
            {!!hire.items.length && <section className={PANEL}>
                <h3 className="font-semibold">Recent activity</h3>
                <p className="my-2 text-xs text-slate-500">Times in {hire.timezone}</p>
                <ul className="divide-y divide-stone-100">
                    {hire.items.map((item) => <li key={item.uuid} className="flex flex-wrap items-center gap-x-4 gap-y-1 py-3 text-sm">
                        <span className="font-medium">{TITLES[item.action]}{item.period && ' · ' + version(item)}</span>
                        <time id={'run-' + item.uuid} className="mr-auto text-slate-600" dateTime={activityTime(item)}>
                            {timestamp(activityTime(item), hire.timezone, 'medium')}
                        </time>
                        {item.outdated && <span className="text-xs font-semibold text-amber-800">Earlier version</span>}
                        {item.report ? <button type="button" ref={report?.uuid === item.uuid ? activityRef : null}
                            className="scroll-mt-20 py-1 font-semibold text-brand-darker hover:underline aria-current:underline"
                            aria-controls="agent-report" aria-describedby={'run-' + item.uuid}
                            aria-current={report?.uuid === item.uuid ? 'true' : undefined} onClick={() => showReport(item.uuid)}>
                            {report?.uuid === item.uuid ? 'Go to report' : 'View report'}
                        </button> : <span>{LABELS[item.status]}</span>}
                        {item.status === 'failed' && current !== item && <p className="w-full text-xs text-red-800">{item.failure}</p>}
                        {operator && hire.managed && <StaffTime item={item} business={business} enabled={enabled} />}
                    </li>)}
                </ul>
            </section>}
        </div>
    );
}

export default function Workspace({ business, pilotBrief, operator, roles = [], hires, enabled, canApprove, canInvite, invitations = [], contacts = [], teamMembers, sources = [], sourceToken, requestedWork, tools, choices, googleGroupAvailable, studioUrl, creativeReviewsUrl, pendingCreativeReviews = 0, knowledgeUrl, contentUrl, executionUrl, wordpressAvailable, connectionsUrl, weeklyReviewUrl, ownerWorkspaceUrl, ownerReviews, manager }) {
    const { flash = {}, errors = {}, businessFeeds } = usePage().props;
    const showTools = !operator && enabled && canApprove && Array.isArray(tools);
    const withChecks = showTools && tools.some(tool => tool.website_check);
    const [view, setView] = useState(() => {
        if (operator && enabled && sourceToken) return 'sources';
        if (business.website && !choices && !Object.keys(errors).length && hires.some(hire => window.location.hash === '#hire-' + hire.uuid)) return 'work';
        if (!showTools) return 'work';
        const hasInput = tools.some((tool) => tool.current) || hires.some((hire) => hire.status === 'active' && (
            (hire.ownerSetup && ['seo_auditor', 'tag_manager', 'social_media_manager', 'content_marketing_manager'].includes(hire.role))
            || businessFeeds?.agents?.some((agent) => agent.uuid === hire.uuid && agent.shared)
        ));
        if (!business.website || choices || !hasInput
            || !hires.some((hire) => hire.status === 'active') || hires.some((hire) => hire.status === 'pending')
            || errors.google_access || errors.hubspot_access || errors.ads_access || errors.recipientIds || errors.connection || errors.insights
            || errors.feeds || errors.agents || errors.resources || errors.tools || errors.account || errors.selection) return 'tools';
        return 'work';
    });
    const [chosen, setChosen] = useState(() => hires.find((hire) =>
        (requestedWork && hire.items.some((item) => item.uuid === requestedWork)) || window.location.hash === '#hire-' + hire.uuid)?.uuid ?? null);
    const active = hires.filter((hire) => hire.status !== 'cancelled');
    const archived = hires.filter((hire) => hire.status === 'cancelled');
    const selected = hires.find((hire) => hire.uuid === chosen) || active.find((hire) => hire.role === chosen) || active[0] || archived[0];
    const available = roles.filter((role) => !active.some((hire) => hire.role === role.key));
    const editRole = roles.find((role) => role.key === chosen);
    const manualHire = active.find((hire) => hire.role === chosen && !hire.ownerSetup);
    const [brief, selectBrief] = useState(null);
    const [managerTask, setManagerTask] = useState(null);
    const panel = useRef(null);
    const withManager = !!(manager && !operator && enabled && canApprove && business.website);
    const investigations = withManager ? manager.investigations : [];
    const showingManager = withManager && view === 'manager';
    const showingWork = view === 'work' || (view === 'manager' && !withManager);
    const investigating = investigations.some((item) => item.status === 'running');
    const waitingOnTeam = investigations.some((item) => item.status === 'waiting');
    const needsApproval = investigations.some((item) => item.tasks.some((task) => task.status === 'awaiting_approval'));
    const updating = investigating || hires.some((hire) => hire.items.some(running)) ? 4500
        : waitingOnTeam || hires.some((hire) => hire.items.some((item) => item.status === 'waiting_for_data')) ? 60000 : null;
    const pick = (id, task = null) => { setChosen(id); setView('work'); setManagerTask(task); };
    const openManager = (uuid = brief) => {
        flushSync(() => { selectBrief(uuid); setView('manager'); });
        reveal(panel.current);
    };
    const openTask = (task) => {
        flushSync(() => pick(task.agent_uuid, task));
        reveal(panel.current);
    };
    const edit = (role) => { setChosen(role); setView('edit'); };
    const showRoles = operator && enabled && (view === 'add' || (!selected && view === 'work'));
    const row = (hire) => {
        const status = hire.items.find((item) => item.status === 'awaiting_approval')?.status
            || hire.items.find(waiting)?.status || hire.items[0]?.status;
        return <button key={hire.uuid} onClick={() => pick(hire.uuid)}
            aria-pressed={selected?.uuid === hire.uuid && showingWork}
            className="flex w-full items-center gap-3 rounded-xl border border-transparent p-3 text-left hover:bg-white aria-pressed:border-stone-200 aria-pressed:bg-white aria-pressed:shadow-sm">
            <AgentIcon role={hire.role} />
            <span className="min-w-0 flex-1">
                <span className="block text-sm font-semibold">{hire.name}</span>
                <span className={'text-xs ' + (['awaiting_approval', 'failed', 'waiting_for_data'].includes(status) ? 'font-semibold text-amber-800' : 'text-slate-500')}>
                    {hire.status === 'active' && status ? LABELS[status] : LABELS[hire.status]}
                </span>
                {hire.status === 'active' && <PlanSummary plan={hire.plan} />}
            </span>
            <ChevronRightIcon className="h-4 w-4 text-slate-400" />
        </button>;
    };

    return (
        <AgentLayout businessUuid={operator ? undefined : business.uuid}>
            <Head title={business.name} />
            {enabled && (showingWork || showingManager) && updating && <ProgressUpdates key={updating + '-' + withManager + '-' + withChecks}
                frequency={updating} withManager={withManager} withChecks={withChecks} />}
            <header className="mb-8 flex flex-wrap items-end justify-between gap-5 border-b border-stone-200 pb-7">
                <div className="min-w-0">
                    <p className="text-sm font-semibold text-brand-darker">{operator ? 'Manage workspace' : 'Your agent workspace'}</p>
                    <h1 className="mt-2 break-words text-4xl font-semibold tracking-tight">{showTools && !business.website ? 'Welcome to SiteToSpend' : business.name}</h1>
                    {weeklyReviewUrl && <Link href={weeklyReviewUrl} className="mt-3 inline-flex min-h-9 items-center gap-2 text-sm font-semibold text-brand-darker hover:underline">
                        <ChartBarIcon className="h-4 w-4" aria-hidden="true" />Weekly review<ChevronRightIcon className="h-3 w-3" aria-hidden="true" />
                    </Link>}
                    {creativeReviewsUrl && <Link href={creativeReviewsUrl} className="mt-3 inline-flex min-h-9 items-center gap-2 text-sm font-semibold text-brand-darker hover:underline [&:not(:first-of-type)]:ml-5">
                        <PaintBrushIcon className="h-4 w-4" aria-hidden="true" />Creative Review
                        {pendingCreativeReviews > 0 && <span className="rounded-full bg-orange-100 px-2 py-0.5 text-xs">{pendingCreativeReviews} to review</span>}
                        <ChevronRightIcon className="h-3 w-3" aria-hidden="true" />
                    </Link>}
                    <p className="mt-2 break-all text-sm text-slate-600">{business.website}</p>
                </div>
                {!operator && enabled && canApprove && <div className="flex flex-wrap gap-2">
                    {contentUrl && <Link className={BUTTON} href={contentUrl}>
                        <CalendarDaysIcon className="h-4 w-4" />Content Studio
                    </Link>}
                    {executionUrl && <Link className={BUTTON} href={executionUrl}>
                        <ClipboardDocumentListIcon className="h-4 w-4" />Live actions
                    </Link>}
                    {knowledgeUrl && <Link className={BUTTON} href={knowledgeUrl}>
                        <BookOpenIcon className="h-4 w-4" />Business Knowledge
                    </Link>}
                    {connectionsUrl && <Link className={BUTTON} href={connectionsUrl}>
                        <LinkIcon className="h-4 w-4" />Connect your AI
                    </Link>}
                    {showTools && business.website && (hires.length > 0 || view !== 'tools') && <button className={BUTTON} onClick={() => setView(view === 'tools' ? 'work' : 'tools')}>
                        <CircleStackIcon className="h-4 w-4" />{view === 'tools' ? 'View reports' : 'Manage tool access'}
                    </button>}
                    {studioUrl && view === 'work' && <Link className={PRIMARY} href={studioUrl}>
                        <PaintBrushIcon className="h-4 w-4" />Open Creative Studio
                    </Link>}
                </div>}
                {operator && <div className="flex flex-wrap gap-2">
                    {enabled && <button className={BUTTON} onClick={() => setView('sources')}><CircleStackIcon className="h-4 w-4" /> Data sources</button>}
                    {canInvite && <button className={BUTTON} onClick={() => setView('access')}><UserPlusIcon className="h-4 w-4" /> Business access</button>}
                    {enabled && !!available.length && !showRoles && <button className={PRIMARY} onClick={() => setView('add')}><PlusIcon className="h-4 w-4" /> Assign agent</button>}
                </div>}
            </header>
            {flash.success && <p role="status" className="mb-5 rounded-lg bg-emerald-50 p-4 text-sm text-emerald-900">{flash.success}</p>}
            {withChecks && business.website && !choices && view !== 'tools' && <WebsiteWarnings tools={tools} onReview={key => {
                flushSync(() => setView('tools'));
                reveal(document.getElementById('source-' + key));
            }} />}
            {!enabled && <p className="mb-5 rounded-lg bg-amber-50 p-4 text-sm">New work is paused. Previous reports are available below.</p>}
            {pilotBrief && enabled && !choices && <PilotBrief key={business.uuid + ':' + pilotBrief.version} business={business} pilot={pilotBrief} operator={operator} />}
            {ownerReviews && !operator && enabled && canApprove && business.website && !choices && <OwnerReviews
                counts={ownerReviews} hires={active} investigations={investigations} contentUrl={contentUrl} executionUrl={executionUrl}
                onRequest={(hire, work) => {
                    flushSync(() => pick(hire));
                    reveal(document.getElementById('request-' + work));
                }} />}
            {showTools && (view === 'tools' || !business.website) ? <div className="mx-auto max-w-3xl">
                <AgentAccess key={business.uuid} tools={tools} choices={choices}
                    googleGroupAvailable={googleGroupAvailable} hires={active} business={business} studioUrl={studioUrl} onDone={hires.length ? () => setView('work') : null} />
            </div> : <div className="grid min-w-0 gap-6 lg:grid-cols-[17rem_minmax(0,1fr)] lg:gap-10">
                <nav aria-label="Assigned agents" className="min-w-0 space-y-1">
                    {withManager && <button onClick={() => openManager()} aria-pressed={showingManager}
                        className="mb-4 flex w-full items-center gap-3 rounded-xl border border-stone-200 bg-white p-3 text-left hover:border-brand-dark aria-pressed:border-brand-dark aria-pressed:shadow-sm">
                        <span className="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-brand-dark text-white">
                            <ClipboardDocumentListIcon aria-hidden="true" className="h-5 w-5" />
                        </span>
                        <span className="min-w-0 flex-1">
                            <span className="block text-sm font-semibold">Marketing Manager</span>
                            <span className="text-xs text-slate-600">{needsApproval ? 'Needs approval'
                                : investigating ? 'Investigating' : waitingOnTeam ? 'Waiting for data'
                                : investigations.length ? 'View investigations' : 'Start an investigation'}</span>
                        </span>
                        <ChevronRightIcon className="h-4 w-4 text-slate-400" aria-hidden="true" />
                    </button>}
                    <h2 className="mb-3 px-3 text-sm font-semibold text-slate-600">Assigned agents · {active.length}</h2>
                    {active.map(row)}
                    {!active.length && <p className="px-3 text-sm leading-6 text-slate-500">No active assignments yet.</p>}
                    {!!archived.length && <details className="pt-4"><summary className="cursor-pointer p-3 text-sm font-semibold text-slate-600">Past assignments</summary>{archived.map(row)}</details>}
                </nav>
                <div ref={panel} tabIndex={-1} className="min-w-0 scroll-mt-6 focus:outline-none">
                    {!showingWork && !showingManager && <button onClick={() => setView('work')} className="mb-4 text-sm font-semibold text-brand-darker hover:underline">← Back to workspace</button>}
                    {showingManager && <MarketingManager key={business.uuid} manager={manager} business={business}
                        selected={brief} onSelect={selectBrief} onOpen={openTask} onConnect={showTools ? () => setView('tools') : null}
                        onStarted={() => { selectBrief(null); reveal(panel.current); }}
                        formatTime={(value) => timestamp(value, business.timezone)} />}
                    {withManager && showingWork && managerTask && <button className="mb-4 text-sm font-semibold text-brand-darker hover:underline"
                        onClick={() => openManager()}>← Back to Marketing Manager</button>}
                    {showRoles && <AssignAgent business={business} roles={available} onAssigned={pick} />}
                    {view === 'edit' && editRole && manualHire && <AssignmentForm key={business.uuid + chosen} business={business} role={editRole}
                        sources={sources} hire={manualHire} onClose={() => pick(chosen)} />}
                    {view === 'sources' && operator && enabled && <DataSources key={business.uuid} business={business} sources={sources} sourceToken={sourceToken} />}
                    {view === 'access' && operator && canInvite && <Access business={business} teamMembers={teamMembers} invitations={invitations} contacts={contacts} enabled={enabled} />}
                    {!showRoles && showingWork && (selected ? <AgentDetails key={selected.uuid} hire={selected} business={business}
                        enabled={enabled} operator={operator} canApprove={canApprove} requestedWork={managerTask ? managerTask.work_uuid : requestedWork}
                        contentUrl={contentUrl} studioUrl={studioUrl} wordpressUrl={wordpressAvailable ? executionUrl : null}
                        sources={sources} onEdit={() => edit(selected.role)} ownerWorkspaceUrl={ownerWorkspaceUrl}
                        investigations={managerTask ? [] : investigations} onInvestigation={openManager}
                        onConnect={showTools ? () => setView('tools') : null} /> :
                        <p className={PANEL}>Your team will add your agents here. You can sign out and return any time.</p>)}
                </div>
            </div>}
        </AgentLayout>
    );
}
