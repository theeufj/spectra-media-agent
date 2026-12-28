import { useState } from 'react';
import { Field } from '@/Components/Forms';
import { CHECKBOX, LINK, TEXTAREA } from '@/Components/CreativeStudio/StudioControls';

const paid = members => members.some(agent => agent.role === 'paid_media_manager' && agent.mode === 'automatic');
const eligible = members => members.filter(agent => agent.mode === 'automatic' && agent.actions?.length);
const terms = value => value.split('\n').map(line => line.trim()).filter(Boolean);

// Removing a hire or changing the bound advertiser must also remove the corresponding permission.
export function restrictPermissions(value, members, target) {
    const available = eligible(members).flatMap(agent => agent.actions.map(action => action.id));
    const actions = value.actions.filter(id => available.includes(id));
    const keepPause = paid(members) && target && value.budget_target === target.ref;
    return {
        ...value, actions,
        automatic: value.automatic && (!value.actions.length || !!actions.length) && !!available.length,
        budget_target: keepPause ? target.ref : null,
        pause_above: keepPause ? value.pause_above : '',
    };
}

export function initialPermissions(settings, members, target) {
    const rules = settings?.automation;
    return restrictPermissions({
        automatic: !!rules?.actions?.length,
        actions: rules?.actions ?? [],
        max_follow_ups: rules?.max_follow_ups ?? 5,
        blocked_terms: rules?.blocked_terms?.join('\n') ?? '',
        required_terms: rules?.required_terms?.join('\n') ?? '',
        budget_target: settings?.budget_guard?.ref,
        pause_above: settings?.budget_guard?.pause_above,
    }, members, target);
}

export function permissionInput(value) {
    const { actions, max_follow_ups, budget_target, pause_above } = value;
    const blocked_terms = terms(value.blocked_terms);
    const required_terms = terms(value.required_terms);
    return {
        ...(actions.length || blocked_terms.length || required_terms.length ? {
            automation: { actions, ...(actions.length ? { max_follow_ups } : {}), blocked_terms, required_terms },
        } : {}),
        ...(budget_target ? { budget_target, pause_above } : {}),
    };
}

function TaskGroup({ agent, selected, onChange }) {
    const ids = agent.actions.map(action => action.id);
    const count = ids.filter(id => selected.includes(id)).length;
    const all = count === ids.length;
    const other = selected.filter(id => !ids.includes(id));
    return <details className="border-t border-stone-200">
        <summary className="cursor-pointer py-3 font-medium">
            {agent.name} <span className="ml-1 text-xs text-slate-600">· {count} of {ids.length}</span>
        </summary>
        <fieldset className="pb-3">
            <legend className="sr-only">{agent.name} follow-ups</legend>
            {ids.length > 1 && <button type="button" className={LINK + ' min-h-10'}
                onClick={() => onChange(all ? other : [...other, ...ids])}>
                {all ? 'Clear' : 'Select all'} {agent.name} tasks
            </button>}
            {agent.actions.map(({ id, description }) => <label key={id} className="flex min-h-11 cursor-pointer items-start gap-3 py-2 leading-6 text-slate-700">
                <input type="checkbox" className={CHECKBOX + ' mt-1 shrink-0'} checked={selected.includes(id)}
                    onChange={e => onChange(e.target.checked ? [...selected, id] : selected.filter(value => value !== id))} />
                {description}
            </label>)}
        </fieldset>
    </details>;
}

function Campaign({ target }) {
    return <span className="block break-words">Google Ads account {target.account} · Campaign {target.campaign}</span>;
}

export function PermissionEditor({ members, target, value, onChange }) {
    const team = eligible(members);
    const [initialRules] = useState(!!(value.blocked_terms || value.required_terms));
    const update = patch => onChange({ ...value, ...patch });
    return <>
        <fieldset className="min-w-0 rounded-xl border border-stone-200 p-4">
            <label className="flex cursor-pointer items-center gap-3 font-semibold">
                <input type="checkbox" className={CHECKBOX + ' shrink-0'} checked={value.automatic} disabled={!team.length}
                    onChange={e => update({ automatic: e.target.checked, actions: [] })} />
                Run selected follow-ups automatically
            </label>
            <p className="mt-2 leading-6 text-slate-600">{team.length
                ? 'Let the manager assign specific checks and drafts after each investigation. You can still review and assign other tasks yourself.'
                : 'Only agents set to run automatically can take on follow-ups without approval.'}</p>
            {value.automatic && <div className="mt-4">
                <div className="mb-3 flex flex-wrap items-end justify-between gap-2">
                    <Field id="max_follow_ups" type="number" inputMode="numeric" required min="1" max="20" step="1"
                        label="Maximum automatic follow-ups per investigation" value={value.max_follow_ups}
                        onChange={e => update({ max_follow_ups: e.target.value === '' ? '' : Number(e.target.value) })} />
                    <p aria-live="polite" className="py-2 font-medium text-slate-700">{value.actions.length
                        ? value.actions.length + ' selected' : 'Choose at least one task.'}</p>
                </div>
                {team.length < members.length && <p className="mb-3 text-slate-600">
                    Always needs approval · {members.filter(agent => !team.includes(agent)).map(agent => agent.name).join(', ')}
                </p>}
                {team.map(agent => <TaskGroup key={agent.ref} agent={agent} selected={value.actions} onChange={actions => update({ actions })} />)}
                <p className="border-t border-stone-200 pt-3 text-xs leading-5 text-slate-600">
                    The manager assigns the highest priorities first and leaves tasks beyond the limit for review.
                    These follow-ups can’t publish, send email or change a live account.
                </p>
            </div>}
        </fieldset>
        {paid(members) && target && <fieldset className="min-w-0 rounded-xl border border-stone-200 p-4">
            <label className="flex cursor-pointer items-start gap-3 font-semibold">
                <input type="checkbox" className={CHECKBOX + ' mt-0.5 shrink-0'} checked={!!value.budget_target}
                    onChange={e => update({ budget_target: e.target.checked ? target.ref : null, pause_above: '' })} />
                Allow Paid Media Manager to pause this campaign
            </label>
            <div className="mt-2 space-y-3 leading-6 text-slate-700">
                <Campaign target={target} />
                <p>At each weekly investigation, check the average daily budget setting. Pause the campaign only if it exceeds your limit.</p>
                {value.budget_target && <>
                    <Field id="pause_above" label={'Pause above (' + target.currency + ')'} type="number" min="0.01" max="99999999.99" step="0.01"
                        inputMode="decimal" required value={value.pause_above} onChange={e => update({ pause_above: e.target.value })} />
                    <p className="text-amber-900">This can stop live ads. Actual charges can exceed the limit between checks. The manager can’t restart ads or edit the budget.</p>
                </>}
            </div>
        </fieldset>}
        {paid(members) && !target && <p className="text-sm leading-6 text-slate-600">
            Automatic campaign pauses require a verified Google Ads campaign linked through SiteToSpend’s manager account.
            Reporting access alone leaves ads unchanged.
        </p>}
        <details className="rounded-xl border border-stone-200 p-4" open={initialRules}>
            <summary className="cursor-pointer font-semibold">Brand rules for private copy and publishing <span className="font-normal text-slate-600">· Optional</span></summary>
            <p className="mt-3 leading-6 text-slate-600">Enter one phrase per line, up to 20 per list and 100 characters each. Case doesn’t matter.
                The manager checks draft copy, each test headline, search snippets and social captions. While the plan is active, these rules also block non-compliant WordPress edits, Mailchimp sends and social posts.</p>
            <div className="mt-3 grid gap-3 sm:grid-cols-2">
                <label className="block font-medium">Must include
                    <textarea rows={3} className={TEXTAREA} placeholder="Conditions apply" value={value.required_terms}
                        onChange={e => update({ required_terms: e.target.value })} />
                </label>
                <label className="block font-medium">Must avoid
                    <textarea rows={3} className={TEXTAREA} placeholder="Guaranteed results" value={value.blocked_terms}
                        onChange={e => update({ blocked_terms: e.target.value })} />
                </label>
            </div>
        </details>
    </>;
}

export function PermissionReview({ settings, members, reviewing, approvals, setApprovals, busy }) {
    const { automation, budget_guard: guard } = settings;
    const count = automation?.actions?.length ?? 0;
    const confirm = (key, label) => reviewing && <label className="flex min-h-11 cursor-pointer items-start gap-3 py-2 font-semibold leading-6">
        <input type="checkbox" className={CHECKBOX + ' mt-1 shrink-0'} checked={!!approvals[key]} disabled={busy}
            onChange={e => setApprovals({ ...approvals, [key]: e.target.checked })} />
        {label}
    </label>;

    return <>
        {count > 0 ? <section className="space-y-2 rounded-xl border border-stone-200 p-4">
            <h3 className="font-semibold">Automatic follow-ups · Up to {automation.max_follow_ups} per investigation</h3>
            <p className="text-slate-600">Only automatic follow-ups count towards this limit. You can review other recommendations and assign tasks yourself.</p>
            <details open={reviewing}>
                <summary className="cursor-pointer py-1 font-medium">{count} selected {count === 1 ? 'task' : 'tasks'}</summary>
                {members.map(agent => {
                    const tasks = agent.actions?.filter(action => automation.actions.includes(action.id));
                    return tasks?.length ? <div className="mt-3" key={agent.ref}>
                        <p className="font-medium">{agent.name}</p>
                        <ul className="mt-1 list-disc space-y-1 pl-5 leading-6 text-slate-700">
                            {tasks.map(task => <li key={task.id}>{task.description}</li>)}
                        </ul>
                    </div> : null;
                })}
            </details>
            {confirm('approve_automatic', 'Allow these follow-ups to run automatically each week.')}
        </section> : <p className="text-slate-700">Follow-ups need your approval.</p>}
        {(!!automation?.required_terms?.length || !!automation?.blocked_terms?.length) &&
            <section className="space-y-1 rounded-xl bg-stone-50 p-4">
                <h3 className="font-semibold">Brand rules for private copy and publishing</h3>
                {!!automation.required_terms?.length && <p>Must include · {automation.required_terms.join(' · ')}</p>}
                {!!automation.blocked_terms?.length && <p>Must avoid · {automation.blocked_terms.join(' · ')}</p>}
            </section>}
        {guard && <section className="space-y-1 rounded-xl border border-amber-200 bg-amber-50 p-4 leading-6 text-amber-950">
            <h3 className="font-semibold">Pause campaign above {guard.currency} {guard.pause_above}</h3>
            <Campaign target={guard} />
            <p>Each weekly check can pause this live campaign if its average daily budget setting exceeds your limit. You cannot enable it above that limit while this plan is active.
                Actual charges can be higher. The manager can’t restart it or edit the budget.</p>
            {confirm('approve_pause', 'Allow Paid Media Manager to pause this campaign automatically.')}
        </section>}
    </>;
}
