import { useState } from 'react';
import { useForm } from '@inertiajs/react';
import { Field, FIELD, SUBMIT } from '@/Components/Forms';
import { BUTTON, CHECKBOX, Errors, LINK, StudioDialog, TEXTAREA } from '@/Components/CreativeStudio/StudioControls';

const headings = { note: 'Add note', document: 'Upload document', rate: 'Add rate' };
const emptyRate = { offer: '', amount: '', currency: 'AUD', valid_from: '', valid_until: '', terms: '' };
const creative = 'ad_creative_producer';
const internalOnly = (category) => ['targets', 'measurement'].includes(category);

function TargetHelp() {
    return <div className="mt-1 rounded-xl bg-stone-50 p-3 text-xs leading-5 text-slate-600">
        <p>For numeric checks, the entire note must contain only targets, one per line. Leave out explanations and conditions.</p>
        <details className="mt-2">
            <summary className="cursor-pointer font-semibold text-brand-darker">Target formats by agent</summary>
            <p className="mt-2">Copy a line and change the whole number. Agents check targets only when the report includes the matching metric.</p>
            <dl className="mt-2 space-y-2">
                <div>
                    <dt className="font-semibold">Reporting Analyst</dt>
                    <dd><code>Weekly conversions target: 20</code></dd>
                </div>
                <div>
                    <dt className="font-semibold">Paid Media Manager</dt>
                    <dd><code>Maximum weekly budget used: 90%</code></dd>
                </div>
                <div>
                    <dt className="font-semibold">Conversion Manager</dt>
                    <dd><code>Maximum missing website events: 0</code></dd>
                    <dd><code>Maximum duplicate rows: 0</code></dd>
                </div>
                <div>
                    <dt className="font-semibold">Reporting Analyst and Conversion Manager</dt>
                    <dd><code>Weekly GA4 key events target: 15</code></dd>
                    <dd><code>Weekly HubSpot won deals target: 5</code></dd>
                </div>
            </dl>
        </details>
    </div>;
}

function RateFields({ rate, change }) {
    const input = (key) => ({
        id: 'rate-' + key, value: rate[key] ?? '',
        onChange: (event) => change({ ...rate, [key]: key === 'currency' ? event.target.value.toUpperCase() : event.target.value }),
    });
    return <>
        <Field {...input('offer')} required label="Offer name" maxLength={100}
            hint="For Creative Studio, use 5–30 characters and put this exact name on the first line of your brief." />
        <div className="grid grid-cols-2 gap-3">
            <Field {...input('amount')} required type="number" inputMode="decimal" min="0.01" step="0.01" label="Amount" />
            <Field {...input('currency')} required label="Currency" pattern="[A-Z]{3}" maxLength={3} />
            <Field {...input('valid_from')} required type="date" label="Valid from" />
            <Field {...input('valid_until')} required type="date" label="Valid until" min={rate.valid_from} />
        </div>
        <Field {...input('terms')} label="Terms (optional)" maxLength={400} placeholder="Per person, weekdays only" />
    </>;
}

export function DeleteSource({ source, close }) {
    const form = useForm({ version: source.version });
    return <StudioDialog title="Delete source?" close={close} busy={form.processing}>
        <p className="break-words text-sm leading-6">Agents will lose access to “{source.title}”.
            {source.cloud && ' Syncing will stop. The original document stays in ' + source.cloud.name + '.'} Existing work will stay in your workspace. You can’t undo this.</p>
        <Errors errors={form.errors} />
        <div className="flex justify-end gap-3">
            <button className={BUTTON} disabled={form.processing} onClick={close}>Cancel</button>
            <button className="rounded-lg bg-red-700 px-4 text-sm font-semibold text-white hover:bg-red-800" disabled={form.processing}
                onClick={() => form.delete(source.deleteUrl, { preserveScroll: true, onSuccess: close })}>Delete source</button>
        </div>
    </StudioDialog>;
}

export default function KnowledgeDialog({ kind, source, categories, agents, store, close, cloud = source?.cloud, changeFile }) {
    const eligible = (roles, key) => agents.map((agent) => agent.role)
        .filter((role) => roles.includes(role) && !(role === creative && internalOnly(key)));
    const suggested = (key) => {
        const roles = categories.find((category) => category.key === key)?.roles ?? [];
        return eligible(roles, key);
    };
    const topics = categories.filter((category) => category.key !== 'pricing');
    const defaultTopic = suggested('brand').length ? 'brand' : topics.find((topic) => suggested(topic.key).length)?.key ?? topics[0]?.key;
    const category = source?.category ?? (kind === 'rate' ? 'pricing' : defaultTopic);
    const initialRoles = source ? eligible(source.roles, category) : cloud ? [] : suggested(category);
    const [manual, setManual] = useState(!!source || !!cloud || !agents.length);
    // A role can be reassigned while the owner is reviewing a document.
    const [hires] = useState(() => new Map(agents.map(({ role, uuid }) => [role, uuid])));
    const { data, setData, transform, processing, post, errors } = useForm({
        kind, title: source?.title ?? Array.from(cloud?.selection?.title ?? '').slice(0, 100).join(''), category,
        enabled: source ? source.enabled && initialRoles.length > 0 : !cloud && agents.length > 0,
        roles: initialRoles,
        ...(source && { version: source.version }),
        ...(kind === 'note' && { body: source?.body ?? '' }),
        ...(kind === 'document' && { semantic: source?.semantic ?? false }),
        ...(kind === 'document' && !cloud && { file: null }),
        ...(kind === 'rate' && { rate: source?.rate ?? emptyRate }),
    });
    const tooBig = data.file?.size > 5 * 1024 * 1024;
    const canAssign = agents.some(({ role }) => role !== creative || !internalOnly(data.category));
    const roles = eligible(data.roles, data.category);
    const enabled = canAssign && data.enabled;
    const needsAgent = enabled && !roles.length;
    const changedHire = cloud && enabled && data.roles.some((role) => !hires.get(role)
        || !agents.some((agent) => agent.role === role && agent.uuid === hires.get(role)));
    const selectCategory = (key) => setData({ ...data, category: key, roles: manual || !enabled ? eligible(roles, key) : suggested(key) });
    const toggleRole = (role, checked) => {
        setManual(true);
        setData('roles', checked ? [...roles, role] : roles.filter((value) => value !== role));
    };
    const enable = <label className="flex items-center gap-2 border-t border-stone-200 pt-4 font-semibold">
        <input type="checkbox" className={CHECKBOX} checked={enabled} disabled={!canAssign} onChange={(event) => {
            if (cloud && !event.target.checked) setData({ ...data, enabled: false, roles: [], semantic: false });
            else setData('enabled', event.target.checked);
        }} />
        Enable for new work
    </label>;
    return <StudioDialog title={source ? 'Edit source' : cloud ? 'Sync document' : headings[kind]} close={close} busy={processing}>
        <form className="space-y-4 text-sm" onSubmit={(event) => {
            event.preventDefault();
            if (processing || tooBig || needsAgent || changedHire) return;
            transform((values) => {
                if (!cloud) return { ...values, roles, enabled };
                const approved = enabled ? roles : [];
                return {
                    ...(cloud.selection ? { selection: cloud.selection.id } : { kind, version: values.version }),
                    title: values.title, category: values.category, enabled, roles: approved,
                    assignments: approved.map((role) => hires.get(role)), semantic: enabled && values.semantic,
                };
            });
            post(source?.updateUrl ?? store, { preserveScroll: true, onSuccess: close });
        }}>
            {cloud && <div className="space-y-2 rounded-xl bg-stone-50 p-3 leading-5">
                <p className="break-words font-semibold">{cloud.name} · {cloud.selection?.title || source?.filename}</p>
                <p className="text-slate-700">SiteToSpend checks this document hourly, even as a private draft. When you enable sharing, the selected agents can use future edits too.</p>
                {changeFile && <button type="button" className={LINK} onClick={changeFile}>Choose another document</button>}
            </div>}
            <Field id="source-title" label="Source title" required maxLength={100} value={data.title}
                onChange={(event) => setData('title', event.target.value)} placeholder={kind === 'rate' ? 'Summer pricing' : 'Brand guidelines'} />
            {kind !== 'rate' && <label className="block font-medium text-gray-700">Category
                <select className={FIELD + ' mt-1.5'} value={data.category} onChange={(event) => selectCategory(event.target.value)}>
                    {topics.map((topic) => <option key={topic.key} value={topic.key}>{topic.label}</option>)}
                </select>
            </label>}
            {kind === 'note' && <div>
                <label className="block font-medium text-gray-700">Note
                    <textarea required className={TEXTAREA + ' font-normal'} rows={4} maxLength={1200} value={data.body}
                        placeholder={data.category === 'targets' ? 'Weekly conversions target: 20' : 'Use Australian spelling. Describe our bicycles as hand-built.'}
                        onChange={(event) => setData('body', event.target.value)} />
                </label>
                <p className="mt-1 text-right text-xs text-slate-600">{data.body.length} / 1200</p>
                {data.category === 'targets' && <TargetHelp />}
            </div>}
            {kind === 'document' && !cloud && <>
                {source && <p className="break-words text-slate-600">Current file · {source.filename}</p>}
                <Field id="source-file" type="file" label={source ? 'Replace document (optional)' : 'Document'} required={!source}
                    accept=".pdf,.txt,.csv,.md" className="p-2" hint="PDF with selectable text, TXT, CSV or Markdown · Up to 5 MB"
                    error={tooBig ? 'Choose a file up to 5 MB.' : null}
                    onChange={(event) => setData('file', event.target.files?.[0] ?? null)} />
                <p className="text-xs leading-5 text-slate-600">This upload is a snapshot. Replace the file here when it changes. For price checks in Creative Studio, add each rate separately.</p>
            </>}
            {cloud && enable}
            {kind === 'document' && <div className="rounded-xl bg-stone-50 p-3">
                <label className="flex items-center gap-2 font-medium">
                    <input type="checkbox" className={CHECKBOX} checked={data.semantic} disabled={!!cloud && !enabled}
                        onChange={(event) => setData('semantic', event.target.checked)} />Search by meaning
                </label>
                {(!cloud || enabled) && <p className="mt-1 text-xs leading-5 text-slate-600">Once you enable this source, this option sends passages from the whole file and search queries to an AI provider for embeddings. Report searches use preset terms. Leave off to use keyword search.</p>}
            </div>}
            {kind === 'rate' && <RateFields rate={data.rate} change={(rate) => setData('rate', rate)} />}
            {cloud && canAssign && !enabled && <p className="text-sm text-slate-600">Sharing is off. Turn on <strong>Enable for new work</strong> to choose agents.</p>}
            <fieldset disabled={!!cloud && !enabled}>
                <legend className="font-semibold">Which agents can use this?</legend>
                <div className="mt-2 grid gap-x-3 gap-y-1 sm:grid-cols-2">
                    {agents.map(({ role, name }) => <label key={role} className="flex items-center gap-2 py-1.5">
                        <input className={CHECKBOX} type="checkbox" checked={roles.includes(role)} disabled={role === creative && internalOnly(data.category)}
                            onChange={(event) => toggleRole(role, event.target.checked)} />{name}
                    </label>)}
                </div>
                {internalOnly(data.category) && agents.some((agent) => agent.role === creative) &&
                    <p className="mt-1 text-xs text-slate-600">Measurement and target data are excluded from Creative Studio.</p>}
                {!canAssign && <p className="mt-1 rounded-xl bg-stone-50 p-3 leading-6 text-slate-700">
                    No agents are available for this source. Saving keeps it private. You can edit it later to select agents and enable sharing.
                </p>}
                {needsAgent && <p className="mt-1 text-xs text-amber-900">{source ? 'Select an agent or disable this source.' : 'Choose at least one agent.'}</p>}
            </fieldset>
            {!cloud && enable}
            <p className="text-xs leading-5 text-slate-600">
                {(!cloud || enabled) && roles.some((role) => role !== creative) && (kind === 'rate'
                    ? 'You can preview rates for any selected agent. Only the Ad Creative Producer checks them during a run. '
                    : 'SiteToSpend uses this source on its own servers to tailor report recommendations. Measured results and tool settings stay unchanged. ')}
                {(!cloud || enabled) && roles.includes(creative) && (kind === 'rate'
                    ? 'The Ad Creative Producer checks prices locally. We don’t add the rate card to prompts. Anything you write in the brief can go to AI providers. '
                    : 'The Ad Creative Producer may send ' + (kind === 'note' ? 'this note' : 'matching passages, including prices in uploaded files,') + ' to AI providers when drafting copy or images. ')}
                Saving leaves existing work unchanged and doesn’t approve or publish ads.
            </p>
            {changedHire && <p role="alert" className="text-red-800">Your agent assignments changed. Reopen the document to review who can use it.</p>}
            <Errors errors={errors} />
            <button className={SUBMIT} disabled={processing || tooBig || needsAgent || changedHire}>
                {processing ? 'Saving…' : !enabled && (!roles.length || cloud) ? 'Save private draft' : source ? 'Save changes' : 'Save source'}
            </button>
        </form>
    </StudioDialog>;
}
