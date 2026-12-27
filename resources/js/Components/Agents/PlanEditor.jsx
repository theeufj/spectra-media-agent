import { useState } from 'react';
import { router } from '@inertiajs/react';
import { PlusIcon, TrashIcon } from '@heroicons/react/24/outline';
import AgentSelection from '@/Components/AgentConnections/AgentSelection';
import { Field, FIELD } from '@/Components/Forms';
import { BUTTON, CHECKBOX, Errors, LINK } from '@/Components/CreativeStudio/StudioControls';
import { ChannelIcon, PRIMARY } from '@/Components/ContentStudio/Controls';
import { initialPermissions, PermissionEditor, permissionInput, restrictPermissions } from './PlanPermissions';

export const weekdays = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'];
export const channels = { facebook: 'Facebook', instagram: 'Instagram', google_business_profile: 'Google Business Profile' };
export const hourLabel = (hour) => (hour % 12 || 12) + (hour < 12 ? ' am' : ' pm');

const canDraft = (channel, team) => team.some(agent => agent.role === 'ad_creative_producer')
    && (channel !== 'google_business_profile' || team.some(agent => agent.role === 'seo_auditor'));

function Promotions({ items, onChange }) {
    const edit = (index, patch) => onChange(items.map((item, i) => index === i ? { ...item, ...patch } : item));
    return <fieldset className="space-y-3">
        <legend className="font-semibold">Promotion dates</legend>
        {items.map((item, i) => <div key={i} className="flex flex-wrap items-end gap-3">
            <div className="min-w-0 flex-1 basis-56">
                <Field id={'promotion-' + i} label={'Promotion ' + (i + 1)} maxLength={100} required value={item.title}
                    placeholder="Summer service offer" onChange={e => edit(i, { title: e.target.value })} />
            </div>
            <Field id={'date-' + i} label="Date" type="date" required value={item.date}
                onChange={e => edit(i, { date: e.target.value })} />
            <button type="button" className={BUTTON} aria-label={'Remove promotion ' + (i + 1)}
                onClick={() => onChange(items.filter((_, index) => index !== i))}>
                <TrashIcon aria-hidden="true" className="h-4 w-4" />
            </button>
        </div>)}
        {items.length < 12 && <button className={LINK + ' flex min-h-10 items-center gap-1'} type="button"
            onClick={() => onChange([...items, { title: '', date: '' }])}>
            <PlusIcon aria-hidden="true" className="h-4 w-4" /> Add promotion
        </button>}
    </fieldset>;
}

export default function PlanEditor({ business, agents, goals, plan, planUrl, budgetTarget, replacementRevision, onClose }) {
    const available = agents.filter(agent => agent.available && agent.ref);
    const options = available.map(agent => ({ uuid: agent.ref, name: agent.name, description: agent.task }));
    const previous = plan?.settings;
    // Never grant a revised assignment the consent given to its predecessor.
    const [data, setData] = useState(() => {
        const approved = available.filter(agent => !previous || previous.team.includes(agent.ref));
        const { automation, budget_guard, ...saved } = previous ?? {};
        return {
            objective: '', period: 'monthly', goal: 'overview', weekday: 1, hour: 9, promotions: [],
            ...saved, team: approved.map(agent => agent.ref),
            channels: previous?.channels.filter(channel => canDraft(channel, approved)) ?? [],
        };
    });
    const [pending, setPending] = useState(false);
    const [errors, setErrors] = useState({});
    const update = patch => setData({ ...data, ...patch });
    const members = available.filter(agent => data.team.includes(agent.ref));
    const [permissions, setPermissions] = useState(() => initialPermissions(previous, members, budgetTarget));
    const selectTasks = permissions.automatic && !permissions.actions.length;
    const goal = goals.find(option => option.key === data.goal);
    const validTeam = members.length > 0 && members.length === data.team.length;
    const covered = goal && members.some(agent => goal.roles.includes(agent.role));
    const select = team => {
        const next = available.filter(agent => team.includes(agent.ref));
        setPermissions(restrictPermissions(permissions, next, budgetTarget));
        update({ team, channels: data.channels.filter(channel => canDraft(channel, next)) });
    };
    const changed = plan?.access_changed || previous?.team.some(ref => !available.some(agent => agent.ref === ref));
    function submit(event) {
        event.preventDefault();
        if (pending || !validTeam || !covered || !data.objective.trim() || selectTasks) return;
        setPending(true);
        setErrors({});
        router.post(planUrl, {
            ...data, revision: plan?.revision ?? replacementRevision ?? 0,
            ...permissionInput(permissions),
            channels: data.channels.filter(channel => canDraft(channel, members)),
        }, { onSuccess: onClose, onError: setErrors, onFinish: () => setPending(false) });
    }

    return <form onSubmit={submit} className="mx-auto max-w-3xl rounded-2xl border border-stone-200 bg-white p-5 text-sm shadow-sm sm:p-7">
        <fieldset disabled={pending} className="min-w-0 space-y-5">
            <Field id="objective" label="What do you want to achieve?" maxLength={240} required value={data.objective}
                placeholder="Generate 30 qualified enquiries for commercial services this month"
                onChange={e => update({ objective: e.target.value })} />
            <label className="block font-medium">Weekly focus
                <select className={FIELD + ' mt-1.5'} value={data.goal} onChange={e => update({ goal: e.target.value })}>
                    {goals.map(item => <option key={item.key} value={item.key}>{item.label}</option>)}
                </select>
            </label>
            <div className="grid gap-3 sm:grid-cols-3">
                <label className="font-medium">Planning period
                    <select className={FIELD + ' mt-1.5'} value={data.period} onChange={e => update({ period: e.target.value })}>
                        <option value="monthly">Monthly</option><option value="quarterly">Quarterly</option>
                    </select>
                </label>
                <label className="font-medium">Weekly check
                    <select className={FIELD + ' mt-1.5'} value={data.weekday} onChange={e => update({ weekday: Number(e.target.value) })}>
                        {weekdays.map((day, i) => <option key={day} value={i + 1}>{day}</option>)}
                    </select>
                </label>
                <label className="font-medium">Start time
                    <select className={FIELD + ' mt-1.5'} value={data.hour} onChange={e => update({ hour: Number(e.target.value) })}>
                        {Array.from({ length: 24 }, (_, i) => <option key={i} value={i}>{hourLabel(i)}</option>)}
                    </select>
                </label>
            </div>
            <p className="leading-6 text-slate-600">Times in {business.timezone}. Each period starts with the whole selected team.
                {data.goal === 'overview' ? ' The manager then rotates through specialist topics.' : ' Later weeks focus on your question.'}
            </p>
            <details open={changed || !validTeam} className="rounded-xl border border-stone-200 p-4">
                <summary className="cursor-pointer font-semibold">Choose agents · {members.length} selected</summary>
                {changed && <p className="mt-3 text-amber-900">Some assignments changed. Review the current team before saving.</p>}
                {!!available.length && <AgentSelection options={options} selected={data.team} setSelected={select} pending={pending} />}
                {available.length < agents.length && <p className="mt-3 text-slate-600">Unavailable · {agents.filter(agent => !agent.available || !agent.ref).map(agent => agent.name).join(', ')}</p>}
            </details>
            {!available.length ? <p className="text-amber-900">You need an active agent with access to its tools. Check access in your workspace.</p>
                : !validTeam ? <p className="text-amber-900">Select at least one available agent.</p>
                    : !covered &&
                    <p className="text-amber-900">Your selected agents don’t cover this question. Choose a different focus or team.</p>}
            <details open={!!(previous?.promotions.length || previous?.offer || previous?.budget || previous?.margin_percent)}
                onInvalid={e => { e.currentTarget.open = true; }} className="rounded-xl border border-stone-200 p-4">
                <summary className="cursor-pointer font-semibold">Offer, budget and promotion dates <span className="font-normal text-slate-600">· Optional</span></summary>
                <div className="mt-4 space-y-4">
                    <Field id="offer" label="Product or offer" value={data.offer ?? ''} maxLength={200} onChange={e => update({ offer: e.target.value })} />
                    <div className="grid gap-3 sm:grid-cols-2">
                        <Field id="budget" label={'Monthly budget (' + business.currency + ')'} type="number" inputMode="decimal" min="0" max="99999999.99"
                            step="0.01" value={data.budget ?? ''} onChange={e => update({ budget: e.target.value })} />
                        <Field id="margin" label="Margin (%)" type="number" inputMode="decimal" min="0" max="100" step="0.01"
                            value={data.margin_percent ?? ''} onChange={e => update({ margin_percent: e.target.value })} />
                    </div>
                    <p className="text-slate-600">The monthly budget guides planning. It doesn’t authorise or limit ad spend.</p>
                    <Promotions items={data.promotions} onChange={promotions => update({ promotions })} />
                </div>
            </details>
            <fieldset>
                <legend className="font-semibold">Private drafts in Content Studio <span className="font-normal text-slate-600">· Optional</span></legend>
                <p className="mt-1 leading-6 text-slate-600">Drafts use fresh copy from Ad Creative Producer. Google Business Profile also needs SEO Auditor.</p>
                <div className="mt-2 flex flex-wrap gap-2">
                    {Object.entries(channels).map(([key, name]) => {
                        const enabled = canDraft(key, members);
                        return <label key={key} className={BUTTON + (enabled ? ' cursor-pointer' : ' opacity-60')}>
                            <input type="checkbox" className={CHECKBOX} checked={enabled && data.channels.includes(key)} disabled={!enabled}
                                onChange={e => update({ channels: e.target.checked ? [...data.channels, key] : data.channels.filter(value => value !== key) })} />
                            <ChannelIcon channel={key} />{name}
                        </label>;
                    })}
                </div>
            </fieldset>
            <PermissionEditor members={members} value={permissions} target={budgetTarget} onChange={setPermissions} />
            <Errors errors={errors} />
            <div className="flex flex-wrap items-center gap-3 border-t border-stone-200 pt-4">
                <p className="min-w-0 flex-1 basis-52 text-slate-600">{plan?.status === 'active'
                    ? 'Saving stops the current schedule and cancels outstanding plan checks. Review and activate the new draft to restart.' : 'Save a draft for review. No work starts yet.'}</p>
                {plan && <button type="button" className={BUTTON} onClick={onClose}>Cancel</button>}
                <button className={PRIMARY} disabled={!validTeam || !covered || !data.objective.trim() || selectTasks}>{pending ? 'Saving…' : 'Save and preview'}</button>
            </div>
        </fieldset>
    </form>;
}
