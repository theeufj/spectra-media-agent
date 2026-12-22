import { Head, Link, useForm } from '@inertiajs/react';
import { ArrowRightIcon, UserPlusIcon } from '@heroicons/react/24/outline';
import { useState } from 'react';
import AgentLayout from '@/Layouts/AgentLayout';
import { Field, SUBMIT } from '@/Components/Forms';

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
            <fieldset disabled={processing}>
                <legend className="text-sm font-medium">Choose agents</legend>
                <div className="mt-2 grid gap-2 sm:grid-cols-2">
                    {roles.map(({ key, name, description }) => {
                        const selected = data.agents.includes(key);
                        return (
                            <label key={key} className={'flex cursor-pointer items-start gap-3 rounded-xl border p-3 ' +
                                (selected ? 'border-brand-dark bg-orange-50' : 'border-stone-200 hover:border-brand-dark')}>
                                <input type="checkbox" value={key} aria-label={name} checked={selected}
                                    className="mt-0.5 rounded border-stone-300 text-brand-dark focus:ring-brand-dark"
                                    onChange={(event) => setData('agents', event.target.checked
                                        ? [...data.agents, key] : data.agents.filter((id) => id !== key))} />
                                <span>
                                    <span className="block text-sm font-semibold">{name}</span>
                                    <span className="mt-0.5 block text-sm text-slate-600">{description}</span>
                                </span>
                            </label>
                        );
                    })}
                </div>
                {agentError && <p role="alert" className="mt-2 text-sm text-red-700">{agentError}</p>}
            </fieldset>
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

export default function Operations({ businesses, exceptions = [], roles = [] }) {
    const [creating, setCreating] = useState(businesses.length ? null : 'invite');
    const [search, setSearch] = useState('');
    const { data, setData, post, processing, errors } = useForm({
        name: '', website: '', timezone: Intl.DateTimeFormat().resolvedOptions().timeZone || 'UTC',
    });
    const input = (id) => ({ id, value: data[id], onChange: (event) => setData(id, event.target.value), required: true, error: errors[id] });
    const matches = businesses.filter((business) => (business.name + ' ' + (business.website || '')).toLowerCase().includes(search.trim().toLowerCase()));

    return (
        <AgentLayout>
            <Head title="Agent workspaces" />
            <div className="flex flex-wrap items-center justify-between gap-5">
                <div>
                    <Link className="text-sm font-medium text-brand-darker hover:underline" href={route('admin.revenue.index')}>← Admin console</Link>
                    <h1 className="mt-3 text-4xl font-semibold tracking-tight">Agent workspaces</h1>
                </div>
                {!creating && <button onClick={() => setCreating('invite')} className="flex items-center gap-2 rounded-xl bg-brand-dark px-5 py-3 font-semibold text-white hover:bg-brand-darker">
                    <UserPlusIcon className="h-5 w-5" /> Invite a business
                </button>}
            </div>
            {creating === 'invite' && <InviteBusiness roles={roles} onManual={() => setCreating('manual')}
                onCancel={businesses.length ? () => setCreating(null) : null} />}
            {creating === 'manual' && <form className="mt-7 space-y-5 rounded-2xl border border-stone-200 bg-white p-6" onSubmit={(e) => { e.preventDefault(); post(route('admin.agents.store')); }}>
                <h2 className="text-xl font-semibold">Create a private workspace</h2>
                <p className="text-sm text-slate-600">Assign agents and check their work before inviting the business. No email will be sent yet.</p>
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
            {exceptions.length > 0 && <Exceptions exceptions={exceptions} />}
            {businesses.length > 0 && <>
                <div className="mt-10 flex flex-wrap items-center justify-between gap-3">
                    <h2 className="text-lg font-semibold">Businesses ({businesses.length})</h2>
                    <input type="search" aria-label="Search businesses" value={search} onChange={(event) => setSearch(event.target.value)}
                        placeholder="Search name or website" className="w-full rounded-lg border-stone-300 text-sm sm:max-w-xs" />
                </div>
                <div className="mt-4 divide-y divide-stone-200 rounded-2xl border border-stone-200 bg-white">
                    {!matches.length && <p className="p-5">No matching businesses.</p>}
                    {matches.map((business) => (
                        <Link key={business.uuid} href={route('admin.agents.show', business.uuid)}
                            className="flex flex-wrap items-center gap-4 rounded-xl p-5 hover:bg-stone-50">
                            <div className="mr-auto min-w-0 flex-1 basis-60">
                                <h3 className="break-words font-semibold">{business.name}</h3>
                                <p className="mt-1 truncate text-sm text-slate-600">{business.website || (business.agent_invite_only ? 'Awaiting business setup' : '')}</p>
                            </div>
                            <span className="text-sm text-slate-600">{business.users_count} members</span>
                            <span className="rounded-full bg-stone-100 px-3 py-1.5 text-sm font-medium">{business.active_count} active</span>
                            <ArrowRightIcon className="h-5 w-5 text-brand-dark" />
                        </Link>
                    ))}
                </div>
            </>}
        </AgentLayout>
    );
}
