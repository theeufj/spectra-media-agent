import { ReadHealth } from './BusinessFeeds';
import { Head, Link, useForm } from '@inertiajs/react';
import { ArrowRightIcon, UserPlusIcon } from '@heroicons/react/24/outline';
import { useState } from 'react';
import AgentLayout from '@/Layouts/AgentLayout';
import { Field, SUBMIT } from '@/Components/Forms';
import AgentSelection from '@/Components/AgentConnections/AgentSelection';

const attention = { waiting_for_data: 'Waiting for data', failed: 'Failed', awaiting_approval: 'Needs approval' };

function Exceptions({ exceptions }) {
    return <section className="mt-8">
        <h2 className="text-lg font-semibold">Needs attention ({exceptions.length})</h2>
        <p className="mt-1 text-sm text-slate-600">Deadlines are shown in your local time.</p>
        <ul className="mt-4 max-h-[28rem] divide-y divide-amber-200 overflow-y-auto rounded-2xl border border-amber-200 bg-amber-50">
            {exceptions.map((item, i) => <li key={i}>
                <Link href={route('admin.agents.show', item.business) + '#hire-' + item.hire}
                    className="flex flex-wrap items-center gap-4 rounded-2xl p-5 text-sm hover:bg-amber-100">
                    <div className="mr-auto min-w-0 flex-1 basis-64">
                        <h3 className="break-words font-semibold">{item.name} · {item.role}{item.period && ' · ' + item.period}</h3>
                        <p className="mt-1 break-words text-amber-950">{item.issue}</p>
                    </div>
                    <div className="text-amber-950">
                        <p className="font-semibold">{attention[item.status] || 'Overdue'}</p>
                        {item.deadline && <time dateTime={item.deadline} className="text-xs">
                            Due {new Date(item.deadline).toLocaleString('en-AU', { dateStyle: 'medium', timeStyle: 'short' })}
                        </time>}
                    </div>
                    <ArrowRightIcon className="h-5 w-5 text-slate-500" />
                </Link>
            </li>)}
        </ul>
    </section>;
}

function InviteBusiness({ roles, onCancel, onManual }) {
    const { data, setData, errors, processing, post } = useForm({ email: '', agents: [] });
    const agentError = errors.agents || Object.entries(errors).find(([key]) => key.startsWith('agents.'))?.[1];
    const canSend = !processing && !!data.email.trim() && data.agents.length > 0;

    return (
        <form className="mt-7 space-y-5 rounded-2xl border border-stone-200 bg-white p-5 sm:p-6" onSubmit={(event) => {
            event.preventDefault();
            if (canSend) post(route('admin.agents.invitations.store'));
        }}>
            <div>
                <h2 className="text-xl font-semibold">Invite a business</h2>
                <p className="mt-1 text-sm text-slate-600">The owner signs in with Google and chooses which tools to share. Access starts read-only.</p>
            </div>
            <div className="max-w-md">
                <Field label="Owner email" id="email" type="email" autoComplete="off" placeholder="owner@example.com"
                    required maxLength={255} value={data.email} disabled={processing} error={errors.email}
                    onChange={(event) => setData('email', event.target.value)} />
            </div>
            <AgentSelection options={roles} selected={data.agents} setSelected={(agents) => setData('agents', agents)} pending={processing} />
            {agentError && <p role="alert" className="text-sm text-red-700">{agentError}</p>}
            <div className="flex flex-wrap items-center gap-5">
                <div><button className={SUBMIT} disabled={!canSend}>{processing ? 'Sending…' : 'Send invitation'}</button></div>
                {onCancel && <button type="button" disabled={processing} onClick={onCancel}>Cancel</button>}
                <button type="button" disabled={processing} onClick={onManual} className="text-sm text-slate-600 underline sm:ml-auto">
                    Create a workspace without inviting
                </button>
            </div>
        </form>
    );
}

function TrackClient({ business, tracked }) {
    const { post, processing } = useForm({ track: !tracked });
    return <button type="button" disabled={processing}
        aria-label={(tracked ? 'Stop tracking ' : 'Track client ') + business.name}
        className="mx-5 mb-4 shrink-0 rounded-lg border border-stone-300 px-3 py-2 text-sm font-medium hover:bg-stone-50 disabled:opacity-60 sm:mb-0"
        onClick={() => post(route('admin.agents.pilot', business.uuid), { preserveScroll: true })}>
        {tracked ? 'Stop tracking' : 'Track client'}
    </button>;
}

const ownerStages = { accepted: 'Owner verified', missing: 'No owner', expired: 'Invitation expired', invited: 'Owner invited' };

const onboardingSteps = {
    retry: 'Check the last run and retry',
    waiting_for_data: 'Review missing data',
    awaiting_approval: 'Follow up with the owner for approval',
    blocked: 'Check action permissions',
    setup: 'Ask the owner to connect sources',
    run: 'Start the first report',
    paused: 'Review paused assignment',
    queued: 'Check queued report',
    running: 'Check report in progress',
    reported: 'View report',
};

function nextStep(business, { owner, agents }) {
    if (owner === 'expired') return ['Resend the expired invitation in Business access'];
    if (owner === 'missing') return ['Invite an owner in Business access'];
    if (owner !== 'accepted') return ['Follow up on the owner invitation'];
    if (!business.website) return ['Ask the owner to finish website setup'];
    if (!agents.length) return ['Assign the first agent'];
    for (const [status, step] of Object.entries(onboardingSteps)) {
        const agent = agents.find(candidate => candidate.status === status);
        if (agent) return [step + ' · ' + agent.name, agent.uuid];
    }
    return ['Review assignments'];
}

function ClientOnboarding({ businesses, pilot }) {
    const target = 5;
    const clients = businesses.filter(business => pilot[business.uuid]).map(business => {
        const { owner, agents } = pilot[business.uuid];
        const ready = agents.filter(agent => !['setup', 'paused', 'blocked'].includes(agent.status)).length;
        const reported = agents.filter(agent => agent.status === 'reported').length;
        const onboarded = owner === 'accepted' && !!business.website && reported > 0;
        const [step, hire] = nextStep(business, pilot[business.uuid]);
        return { business, agents, ready, reported, onboarded, step, hire, owner };
    }).sort((a, b) => Number(a.onboarded) - Number(b.onboarded));
    const total = clients.filter(client => client.onboarded).length;
    const signed = clients.filter(client => pilot[client.business.uuid].baseline === 'accepted').length;
    const stages = { unbriefed: 'Create pilot brief', waiting: 'Check baseline evidence', review: 'Awaiting owner sign-off', accepted: 'Baseline accepted', recheck: 'New sign-off required' };

    return <section className="mt-8 overflow-hidden rounded-2xl border border-stone-200 bg-white">
        <div className="p-5 sm:p-6">
            <div className="flex flex-wrap items-center justify-between gap-2">
                <h2 className="text-lg font-semibold">Client onboarding</h2>
                <span className="font-semibold text-emerald-800">{total} of {target} clients onboarded</span>
            </div>
            <div role="progressbar" aria-label="Client onboarding goal" aria-valuenow={Math.min(target, total)}
                aria-valuemin={0} aria-valuemax={target} className="my-3 h-2 overflow-hidden rounded-full bg-stone-100">
                <div className="h-full rounded-full bg-emerald-600" style={{ width: Math.min(100, total * 100 / target) + '%' }} />
            </div>
            <p className="text-sm leading-6 text-slate-600">
                <strong className="mb-1 block text-slate-950">{signed} of {target} baselines accepted</strong>
                Choose <strong>Track client</strong> below for each new business. Onboarding tracks technical setup and a usable report. Only the named owner can accept the agreed outcome and next action. Tracking never changes access or sends email.
            </p>
        </div>
        {clients.map(({ business, agents, ready, reported, onboarded, step, hire, owner }) => (
            <div key={business.uuid} className="flex flex-wrap items-center gap-4 border-t border-stone-200 p-5 text-sm sm:px-6">
                <Link href={route('admin.agents.show', business.uuid) + (hire ? '#hire-' + hire : '')}
                    className="group flex min-w-0 flex-1 basis-96 flex-wrap items-center gap-3">
                    <div className="mr-auto min-w-0 flex-1 basis-72">
                        <h3 className="break-words text-base font-semibold">{business.name}</h3>
                        <p className="mt-1 text-slate-600">
                            {ownerStages[owner]} · {agents.length} assigned · {ready} set up · {reported} reporting
                        </p>
                    </div>
                    {onboarded && <span className="rounded-full bg-emerald-50 px-3 py-1 font-semibold text-emerald-800">Onboarded</span>}
                    <span className="flex items-center gap-2 font-semibold text-brand-dark group-hover:underline">{step} <ArrowRightIcon className="h-4 w-4 shrink-0" /></span>
                </Link>
                <Link href={route('admin.agents.weekly-review', business.uuid)}
                    className="rounded-lg border border-stone-300 px-3 py-2 font-medium hover:bg-stone-50">
                    Weekly review <span className="sr-only">for {business.name}</span>
                </Link>
                {pilot[business.uuid].baseline && <div className="flex w-full flex-wrap items-start justify-between gap-3">
                    <Link href={route('admin.agents.show', business.uuid) + '#pilot-brief'} className="font-semibold text-brand-darker hover:underline">
                        {stages[pilot[business.uuid].baseline]}<span className="sr-only"> for {business.name}</span>
                    </Link>
                    {pilot[business.uuid].sources?.length ? <details className="min-w-0 grow basis-80">
                        <summary className="cursor-pointer font-semibold">Shared sources · {pilot[business.uuid].sources.length}</summary>
                        {pilot[business.uuid].sources.map(source => <div key={source.name} className="mt-3 break-words rounded-xl bg-stone-50 p-4">
                            <p className="font-semibold">{source.name} · {source.resource}</p>
                            <p>Owner · {source.person}</p>
                            <div className="flex flex-wrap gap-x-3">{source.recipients.map(agent =>
                                <Link className="font-medium text-brand-dark underline" key={agent.uuid} href={route('admin.agents.show', business.uuid) + '#hire-' + agent.uuid}>{agent.name}</Link>)}</div>
                            <ReadHealth health={source.health} feeds={source.feeds} upload={source.upload} active={source.active} person={source.person} operator />
                        </div>)}
                    </details> : <p className="text-slate-600">No tools shared with agents</p>}
                </div>}
            </div>
        ))}
    </section>;
}

export default function Operations({ businesses, exceptions = [], roles = [], pilot = {} }) {
    const [creating, setCreating] = useState(businesses.length ? null : 'invite');
    const [search, setSearch] = useState('');
    const { data, setData, post, processing, errors } = useForm({
        name: '', website: '', timezone: Intl.DateTimeFormat().resolvedOptions().timeZone || 'UTC',
    });
    const input = (id) => ({ id, value: data[id], onChange: (event) => setData(id, event.target.value), required: true, error: errors[id] });
    const matches = businesses.filter((business) => (business.name + ' ' + (business.website || '')).toLowerCase().includes(search.trim().toLowerCase()));

    return (
        <AgentLayout>
            <Head title="Businesses" />
            <div className="flex flex-wrap items-center justify-between gap-5">
                <div>
                    <h1 className="text-4xl font-semibold tracking-tight">Businesses</h1>
                    <p className="mt-2 text-slate-600">Invite businesses, manage their agents and review work that needs attention.</p>
                </div>
                {!creating && <button onClick={() => setCreating('invite')} className="flex items-center gap-2 rounded-xl bg-brand-dark px-5 py-3 font-semibold text-white hover:bg-brand-darker">
                    <UserPlusIcon className="h-5 w-5" /> Invite a business
                </button>}
            </div>
            {creating === 'invite' && <InviteBusiness roles={roles} onManual={() => setCreating('manual')}
                onCancel={businesses.length ? () => setCreating(null) : null} />}
            {creating === 'manual' && <form className="mt-7 space-y-5 rounded-2xl border border-stone-200 bg-white p-6" onSubmit={(e) => { e.preventDefault(); post(route('admin.agents.store')); }}>
                <h2 className="text-xl font-semibold">Create a private workspace</h2>
                <p className="text-sm text-slate-600">Assign agents now and invite the owner later to connect sources. No email will be sent yet.</p>
                <div className="grid gap-4 md:grid-cols-3">
                    <Field label="Business name" {...input('name')} />
                    <Field type="url" label="Website" placeholder="https://example.com" {...input('website')} />
                    <div>
                        <Field label="Business time zone" list="timezones" {...input('timezone')} />
                        <datalist id="timezones">{(Intl.supportedValuesOf?.('timeZone') || ['UTC']).map((zone) => <option key={zone} value={zone} />)}</datalist>
                    </div>
                </div>
                <div className="flex flex-wrap items-center gap-5">
                    <div><button className={SUBMIT} disabled={processing}>Create workspace</button></div>
                    <button type="button" onClick={() => setCreating('invite')}>Back to invitation</button>
                </div>
            </form>}
            {businesses.some(business => business.agent_invite_only) && <ClientOnboarding businesses={businesses} pilot={pilot} />}
            {exceptions.length > 0 && <Exceptions exceptions={exceptions} />}
            {businesses.length > 0 && <>
                <div className="mt-10 flex flex-wrap items-center justify-between gap-3">
                    <h2 className="text-lg font-semibold">Workspaces ({businesses.length})</h2>
                    <input type="search" aria-label="Search businesses" value={search} onChange={(event) => setSearch(event.target.value)}
                        placeholder="Search name or website" className="w-full rounded-lg border-stone-300 text-sm sm:max-w-xs" />
                </div>
                <div className="mt-4 divide-y divide-stone-200 rounded-2xl border border-stone-200 bg-white">
                    {!matches.length && <p className="p-5">No matching businesses.</p>}
                    {matches.map((business) => (
                        <div key={business.uuid} className="sm:flex sm:items-center">
                            <Link href={route('admin.agents.show', business.uuid)}
                                className="flex min-w-0 flex-1 flex-wrap items-center gap-4 rounded-xl p-5 hover:bg-stone-50">
                                <div className="mr-auto min-w-0 flex-1 basis-60">
                                    <h3 className="break-words font-semibold">{business.name}</h3>
                                    <p className="mt-1 truncate text-sm text-slate-600">{business.website || (business.agent_invite_only ? 'Awaiting business setup' : '')}</p>
                                </div>
                                <span className="text-sm text-slate-600">{business.users_count} {business.users_count === 1 ? 'member' : 'members'}</span>
                                <span className="rounded-full bg-stone-100 px-3 py-1.5 text-sm font-medium">{business.active_count} active</span>
                                {business.pending_count > 0 && <span className="text-sm font-medium text-amber-800">{business.pending_count} awaiting setup</span>}
                                <ArrowRightIcon className="h-5 w-5 text-brand-dark" />
                            </Link>
                            {business.agent_invite_only && <TrackClient key={!!pilot[business.uuid]} business={business} tracked={!!pilot[business.uuid]} />}
                        </div>
                    ))}
                </div>
            </>}
        </AgentLayout>
    );
}
