import { useRef, useState } from 'react';
import { useForm } from '@inertiajs/react';
import { ArrowUpTrayIcon, CalendarDaysIcon } from '@heroicons/react/24/outline';
import { monitorFields, MonitorFields } from './SiteMonitoring';
import { Field, FIELD, SUBMIT } from '@/Components/Forms';

const INPUTS = {
    tag_manager: ['container_id'],
    competitor_analyst: ['competitor_url'],
    ad_creative_producer: ['brief'],
    reporting_analyst: ['performance_csv'],
    paid_media_manager: ['daily_budget', 'performance_csv'],
    conversion_manager: ['events_csv'],
};

const SCHEDULED_WORK = { audit: 'audits', inspect: 'tag checks', compare: 'comparisons', report: 'reports', review: 'budget reviews', reconcile: 'checks' };
const SCHEDULE_TIME = { daily: 'Each day', weekly: 'Each Monday', monthly: 'On the first day of each month' };

const LONG_TEXT = {
    brief: {
        label: 'Creative brief', max: 3000,
        example: 'Bicycle servicing\nFor Sydney commuters. Includes brake and gear checks. Invite people to request a quote.',
        hint: 'Start with the offer name alone on the first line (5–30 characters). Add the audience, verified benefits and next step.',
    },
    performance_csv: {
        label: 'Daily performance CSV (optional)', max: 50000,
        example: 'date,spend,clicks,conversions\n2026-12-01,75.50,52,3',
        hint: 'Use one currency and one total per day, up to 366 days. Leave blank only if this business already has saved performance data.',
    },
    events_csv: {
        label: 'Conversion events CSV', max: 100000,
        example: 'source,reference\nprovider,A123\nwebsite,A123\nprovider,A124',
        hint: 'Use anonymous, case-sensitive IDs only. Include confirmed provider records and website events, up to 5,000 rows.',
    },
};

function scheduleRestriction(data) {
    if (data.role === 'ad_creative_producer') return 'Request a draft when the brief is ready.';
    if (data.input_mode !== 'connected' && (data.role === 'conversion_manager' || data.performance_csv?.trim())) {
        return 'CSV reports run on request. Replace the export for each new period.';
    }
    if (Object.values(data.actions)[0] === 'blocked') return 'Enable the first action to schedule work.';
    return null;
}

function initialData(business, role, hire) {
    const fields = INPUTS[role.key] ?? [];
    const settings = hire?.settings;
    const data = {
        role: role.key,
        hire: hire?.uuid ?? null,
        version: hire?.version ?? null,
        url: settings?.url ?? business.website ?? '',
        actions: Object.fromEntries(role.actions.map((action) => [action, hire ? hire.modes?.[action] ?? 'blocked' : 'automatic'])),
        ...(settings?.monitor ? monitorFields(role.key, settings) : {}),
        ...(settings?.input_mode === 'connected'
            ? { input_mode: 'connected', source_ids: settings.source_ids, period: settings.period }
            : Object.fromEntries(fields.map((field) => [field, settings?.[field] ?? '']))),
    };
    return { ...data, weekly: Boolean(hire?.weekly) && !scheduleRestriction(data) };
}

function SourcePicker({ data, sources, update }) {
    const conversion = data.role === 'conversion_manager';
    const providers = sources.filter((source) => source.kind === 'provider');
    const provider = providers.find((source) => data.source_ids.includes(source.uuid));
    const inputs = sources.filter((source) => source.kind === (conversion ? 'website' : 'performance') && source.currency === provider?.currency);
    const selected = inputs.filter((source) => data.source_ids.includes(source.uuid)).map((source) => source.uuid);
    const option = (source) => <option key={source.uuid} value={source.uuid}>{source.name} · {source.currency}</option>;
    const choose = (ids) => update('source_ids', [provider.uuid, ...ids.filter(Boolean)]);

    return <div className="space-y-4 rounded-xl border border-stone-200 p-4">
        <div className="grid gap-4 sm:grid-cols-2">
            <label className="text-sm font-medium text-slate-700">
                Sales or booking provider
                <select className={FIELD + ' mt-1.5'} required value={provider?.uuid ?? ''}
                    onChange={(event) => update('source_ids', [event.target.value].filter(Boolean))}>
                    <option value="">Choose a provider</option>
                    {providers.map(option)}
                </select>
            </label>
            {conversion ? <label className="text-sm font-medium text-slate-700">
                Website events
                <select className={FIELD + ' mt-1.5'} required disabled={!provider} value={selected[0] ?? ''}
                    onChange={(event) => choose([event.target.value])}>
                    <option value="">Choose a website</option>
                    {inputs.map(option)}
                </select>
            </label> : <label className="text-sm font-medium text-slate-700">
                Reporting period
                <select className={FIELD + ' mt-1.5'} value={data.period} onChange={(event) => update('period', event.target.value)}>
                    <option value="weekly">Weekly · Monday to Sunday</option>
                    <option value="monthly">Monthly · calendar month</option>
                </select>
            </label>}
        </div>
        {!conversion && !!inputs.length && <fieldset className="space-y-2">
            <legend className="text-sm font-medium text-slate-700">Performance accounts</legend>
            {inputs.map((source) => <label key={source.uuid} className="flex cursor-pointer items-center gap-3 text-sm">
                <input type="checkbox" className="rounded border-stone-400 text-brand-dark focus:ring-brand-dark"
                    checked={selected.includes(source.uuid)}
                    onChange={(event) => choose(event.target.checked ? [...selected, source.uuid] : selected.filter((id) => id !== source.uuid))} />
                <span className="min-w-0 break-words">{source.name} · {source.currency}</span>
            </label>)}
        </fieldset>}
        {data.source_ids.some((id) => !sources.some((source) => source.uuid === id)) && <p role="alert" className="text-sm text-amber-800">
            A saved source has been revoked. Select the sources again before saving.
        </p>}
        <p className="text-sm leading-6 text-slate-600">
            {!providers.length ? 'Add a provider in Data sources first.'
                : provider && !inputs.length ? 'In Data sources, add ' + (conversion ? 'a website' : 'a performance account') + ' in ' + provider.currency + '.'
                    : conversion ? 'Select two sources in the same currency to match confirmed sales to website events each day.'
                        : 'Choose all accounts to include in the provider’s currency. The report waits for every selected source.'}
        </p>
    </div>;
}

export default function AssignmentForm({ business, role, hire, onClose, sources = [] }) {
    const { data, setData, errors, clearErrors, processing, post } = useForm(initialData(business, role, hire));
    const [fileError, setFileError] = useState(null);
    const [reading, setReading] = useState(false);
    const text = INPUTS[role.key]?.find((field) => LONG_TEXT[field]);
    const isCsv = text?.endsWith('_csv');
    const connected = data.input_mode === 'connected';
    const active = sources.filter((source) => !source.revoked_at);
    const missing = connected && (data.source_ids.length < 2 || data.source_ids.some((id) => !active.some((source) => source.uuid === id)));
    const restriction = scheduleRestriction(data);
    const draft = useRef({});
    const busy = processing || reading;
    const generalErrors = Object.keys(errors).filter((field) =>
        field !== 'url' && !INPUTS[role.key]?.includes(field) && !role.actions.some((name) => field === 'actions.' + name));

    function update(field, value) {
        clearErrors(field);
        if (field === text) setFileError(null);
        const next = { ...data, [field]: value };
        if (scheduleRestriction(next)) next.weekly = false;
        setData(next);
    }

    function switchMonitor(enabled) {
        clearErrors();
        if (enabled) {
            setData({ ...data, ...monitorFields(role.key, draft.current.monitor) });
        } else {
            draft.current.monitor = data;
            const keys = Object.keys(monitorFields(role.key));
            setData(Object.fromEntries(Object.entries(data).filter(([key]) => !keys.includes(key))));
        }
    }

    // Only submit the chosen inputs. Preserve a pasted export if the operator switches back.
    function switchMode(mode) {
        clearErrors();
        const { [text]: csv, input_mode, source_ids, period, ...base } = data;
        draft.current[input_mode || 'legacy'] = connected ? { input_mode, source_ids, period } : { [text]: csv };
        if (!connected) draft.current.error = fileError;
        const initial = mode === 'connected'
            ? { input_mode: mode, source_ids: [], period: role.key === 'conversion_manager' ? 'daily' : 'weekly' }
            : { [text]: '' };
        setFileError(mode === 'connected' ? null : draft.current.error);
        setData({ ...base, weekly: false, ...(draft.current[mode] || initial) });
    }

    // Read the file locally so the operator can inspect the exact text before saving.
    async function readCsv(event) {
        const file = event.target.files?.[0];
        if (!file) return;
        event.target.value = '';
        const limit = LONG_TEXT[text].max;
        const tooLarge = 'Choose a CSV with up to ' + limit.toLocaleString() + ' characters.';
        if (file.size > 4 * limit) return setFileError(tooLarge);
        setReading(true);
        try {
            const value = await file.text();
            if (value.length > limit) return setFileError(tooLarge);
            if (!value.trim() || /[\u0000\uFFFD]/.test(value)) {
                return setFileError('Choose a non-empty UTF-8 CSV file.');
            }
            update(text, value);
        } catch {
            setFileError('Could not read this file. Paste its contents instead.');
        } finally {
            setReading(false);
        }
    }

    function submit(event) {
        event.preventDefault();
        if (!busy && !fileError && !missing) post(route('admin.agents.assign', business.uuid), { preserveScroll: true, onSuccess: onClose });
    }

    function inputProps(field) {
        return { id: field, value: data[field], error: errors[field], onChange: (event) => update(field, event.target.value) };
    }

    return (
        <form aria-labelledby="assignment-title" onSubmit={submit} className="min-w-0 rounded-2xl border border-stone-200 bg-white shadow-sm">
            <header className="border-b border-stone-200 px-5 py-5 sm:px-6">
                <p className="break-words text-sm font-medium text-brand-darker">{business.name}</p>
                <h2 id="assignment-title" className="mt-1 text-2xl font-semibold tracking-tight">{hire ? 'Edit' : 'Assign'} {role.name}</h2>
                <p className="mt-1 text-sm leading-6 text-slate-600">{role.description}</p>
            </header>
            <fieldset disabled={busy} className="min-w-0 space-y-5 px-5 py-5 sm:px-6">
                <div className="grid gap-4 [grid-template-columns:repeat(auto-fit,minmax(min(100%,15rem),1fr))]">
                    <Field {...inputProps('url')} label="Public page URL" type="url" required maxLength={2048} placeholder="https://example.com/service" />
                    {role.key === 'competitor_analyst' && <Field {...inputProps('competitor_url')} label="Competitor page URL" type="url"
                        required maxLength={2048} placeholder="https://competitor.com/service" />}
                    {role.key === 'tag_manager' && <Field {...inputProps('container_id')} label="Expected tag ID (optional)"
                        maxLength={40} placeholder="GTM-XXXX" spellCheck={false} />}
                    {role.key === 'paid_media_manager' && <Field {...inputProps('daily_budget')} label="Daily budget" type="number"
                        inputMode="decimal" min="0.01" step="0.01" max="999999999.99" required placeholder="100.00" />}
                </div>

                {['seo_auditor', 'tag_manager'].includes(role.key) && <MonitorFields data={data} update={update} onMode={switchMonitor} />}
                {['reporting_analyst', 'conversion_manager'].includes(role.key) && <label className="block text-sm font-medium text-slate-700">
                    Data input
                    <select className={FIELD + ' mt-1.5'} value={connected ? 'connected' : 'legacy'} onChange={(event) => switchMode(event.target.value)}>
                        <option value="legacy">{role.key === 'conversion_manager' ? 'Conversion events CSV' : 'Performance CSV or saved data'}</option>
                        <option value="connected">Connected sources</option>
                    </select>
                </label>}
                {connected && <SourcePicker data={data} sources={active} update={update} />}
                {text && !connected && <div>
                    <div className="mb-1.5 flex flex-wrap items-center justify-between gap-x-4">
                        <label htmlFor={text} className="text-sm font-medium text-slate-700">{LONG_TEXT[text].label}</label>
                        {isCsv && <label className="inline-flex cursor-pointer items-center gap-1.5 rounded py-2 text-sm font-semibold text-brand-darker hover:underline focus-within:ring-2 focus-within:ring-brand-dark">
                            <ArrowUpTrayIcon aria-hidden="true" className="h-4 w-4" />
                            {reading ? 'Reading…' : 'Choose CSV'}
                            <input type="file" accept=".csv,text/csv" className="sr-only" onChange={readCsv} />
                        </label>}
                    </div>
                    <textarea id={text} value={data[text]} rows={4} onChange={(event) => update(text, event.target.value)}
                        required={text !== 'performance_csv'} maxLength={LONG_TEXT[text].max} spellCheck={!isCsv}
                        placeholder={LONG_TEXT[text].example} aria-describedby={text + '-hint'} aria-invalid={!!(fileError || errors[text])}
                        className={'block w-full rounded-lg border-gray-300 text-sm shadow-sm focus:border-brand-dark focus:ring-brand-dark ' + (isCsv ? 'font-mono' : '')} />
                    <p id={text + '-hint'} className="mt-1.5 text-xs leading-5 text-slate-600">{LONG_TEXT[text].hint}</p>
                    {(fileError || errors[text]) && <p role="alert" className="mt-1 text-sm text-red-700">{fileError || errors[text]}</p>}
                </div>}

                <div className="space-y-3 border-t border-stone-200 pt-4">
                    <h3 className="text-sm font-semibold">Action permissions</h3>
                    {role.actions.map((action) => <div key={action}>
                        <div className="flex flex-wrap items-center justify-between gap-2">
                            <label className="text-sm text-slate-700" htmlFor={'mode-' + action}>{action.charAt(0).toUpperCase() + action.slice(1)}</label>
                            <select className={FIELD + ' max-w-[14rem]'} id={'mode-' + action} value={data.actions[action]}
                                onChange={(event) => update('actions', { ...data.actions, [action]: event.target.value })}>
                                <option value="automatic">Run on request</option>
                                <option value="approval">Business approval</option>
                                <option value="blocked">Off</option>
                            </select>
                        </div>
                        {errors['actions.' + action] && <p role="alert" className="text-sm text-red-700">{errors['actions.' + action]}</p>}
                    </div>)}
                    {Object.values(data.actions).includes('approval') && <p className="text-xs leading-5 text-slate-600">The business must approve each request for that action before it runs.</p>}
                    {restriction ? <p className="text-sm text-slate-600">{restriction}</p>
                        : <label className="flex cursor-pointer items-start gap-3 rounded-xl bg-stone-50 p-3">
                            <input type="checkbox" checked={data.weekly} onChange={(event) => update('weekly', event.target.checked)}
                                className="mt-0.5 rounded border-stone-400 text-brand-dark focus:ring-brand-dark" />
                            <span className="min-w-0 flex-1">
                                <span className="block text-sm font-semibold">Schedule {data.period || data.monitor_frequency || 'weekly'} {SCHEDULED_WORK[role.actions[0]] || 'work'}</span>
                                <span className="mt-1 block text-xs leading-5 text-slate-600">{connected
                                    ? SCHEDULE_TIME[data.period] + ' at 08:00 in ' + (business.timezone || 'UTC') + ' for the previous period.'
                                    : (data.monitor_frequency === 'daily' ? 'Starts one day after ' : 'Starts one week after ') + (hire?.status === 'paused' ? 'resuming' : 'saving') + ' at the same local time in ' + (business.timezone || 'UTC') + '.'}</span>
                            </span>
                            <CalendarDaysIcon aria-hidden="true" className="h-5 w-5 shrink-0 text-slate-500" />
                        </label>}
                </div>
                {generalErrors.map((field) => <p role="alert" key={field} className="text-sm text-red-700">{errors[field]}</p>)}
            </fieldset>
            <footer className="flex flex-wrap items-center gap-4 rounded-b-2xl border-t border-stone-200 bg-[#faf9f6] px-5 py-4 sm:px-6">
                <p className="min-w-[min(100%,14rem)] flex-1 text-xs leading-5 text-slate-600">
                    {hire ? 'Saving replaces these settings and cancels pending work. ' : ''}No work starts when you save.
                </p>
                <div className="flex w-full items-center justify-end gap-4 sm:w-auto">
                    <button type="button" onClick={onClose} disabled={busy} className="h-11 text-sm font-medium text-slate-700 hover:underline">Cancel</button>
                    <button type="submit" disabled={busy || !!fileError || missing} className={SUBMIT + ' sm:w-auto'}>{processing ? 'Saving…' : hire ? 'Save changes' : 'Assign agent'}</button>
                </div>
            </footer>
        </form>
    );
}
