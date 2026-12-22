import { useState } from 'react';
import { Link, router, useForm, usePage } from '@inertiajs/react';
import { CheckCircleIcon, LockClosedIcon, PaintBrushIcon } from '@heroicons/react/24/outline';
import { Field, FIELD, SUBMIT } from '@/Components/Forms';

const button = 'rounded-lg border border-stone-300 bg-white px-4 py-2.5 text-sm font-semibold text-slate-800 hover:bg-stone-50 disabled:opacity-50';
const panel = 'rounded-2xl border border-stone-200 bg-white p-5 shadow-sm sm:p-6';
const google = ['ga4', 'search_console', 'gtm'];
const fields = {
    competitor: ['competitor_url', 'Competitor page', 'url', 'https://example.com'],
    budget: ['daily_budget', 'Daily spend target', 'number', '100.00'],
    brief: ['brief', 'Brief and brand guidelines', 'textarea', 'What are you promoting, to whom, and what should the ad say?'],
    performance: ['performance_csv', 'Daily performance CSV', 'textarea', 'date,spend,clicks,conversions\n2026-12-01,100.00,45,3'],
    events: ['events_csv', 'Anonymous references CSV', 'textarea', 'source,reference\nprovider,ABC123\nwebsite,ABC123'],
    clarity: ['tool_token', 'Project API token', 'password', ''],
    hubspot: ['tool_token', 'Private app token', 'password', ''],
};
const instructions = {
    clarity: 'In Clarity, open Settings → Data Export and generate a token for this project.',
    hubspot: 'Use a dedicated HubSpot token with only the crm.objects.deals.read permission.',
    events: 'Use anonymous codes only. Leave out names, emails and other personal details.',
    performance: 'Paste one row per date, including the header. An export takes precedence over a managed account until removed.',
    brief: 'Start with the offer name on a line of its own (5–30 characters). Include approved claims only. Your brief may be processed by an AI provider to create a draft.',
};

function ConfirmWebsite({ business, hires }) {
    const { data, setData, post, processing, errors } = useForm({
        name: '', website: '', timezone: Intl.DateTimeFormat().resolvedOptions().timeZone || 'UTC',
    });
    return <section className={panel}>
        <h2 className="text-xl font-semibold">Confirm your website</h2>
        <p className="mt-2 text-sm leading-6 text-slate-600">{hires.map((hire) => hire.name).join(' · ')}</p>
        <p className="mt-3 text-sm text-slate-600">Your agents can start public checks on this site. You’ll choose which private tools to share next.</p>
        <form className="mt-5 space-y-5" onSubmit={(event) => {
            event.preventDefault();
            post(route('agents.setup', business.uuid));
        }}>
            <Field id="website" label="Business website" value={data.website} required placeholder="https://example.com"
                onChange={(event) => setData('website', event.target.value)} error={errors.website} autoComplete="url" />
            <details open={errors.name || errors.timezone ? true : undefined}>
                <summary className="cursor-pointer text-sm text-slate-600">Business name and time zone · {data.timezone}</summary>
                <div className="mt-3 grid gap-4 sm:grid-cols-2">
                    <Field id="name" label="Business name (optional)" value={data.name} placeholder="Use website name"
                        onChange={(event) => setData('name', event.target.value)} error={errors.name} autoComplete="organization" />
                    <Field id="timezone" label="Time zone" required list="business-zones" value={data.timezone}
                        onChange={(event) => setData('timezone', event.target.value)} error={errors.timezone} />
                    <datalist id="business-zones">{(Intl.supportedValuesOf?.('timeZone') || ['UTC']).map((zone) => <option key={zone} value={zone} />)}</datalist>
                </div>
            </details>
            <div className="sm:w-fit"><button className={SUBMIT} disabled={processing}>Confirm and continue</button></div>
        </form>
    </section>;
}

function GoogleChoice({ business, choices, tool }) {
    const { data, setData, post, processing, errors } = useForm({ resource_id: '', selection: choices.selection });
    const label = { ga4: 'GA4 property', gtm: 'GTM container', search_console: 'Search Console site' }[tool.key];
    return <form className="mt-4 space-y-3 rounded-xl bg-stone-50 p-4" onSubmit={(event) => {
        event.preventDefault();
        post(route('agents.google.select', [business.uuid, tool.key]));
    }}>
        <label htmlFor="resource_id" className="block text-sm font-medium">{label}</label>
        <select id="resource_id" required className={FIELD} value={data.resource_id} onChange={(event) => setData('resource_id', event.target.value)}>
            <option value="">Choose one resource</option>
            {choices.resources.map(({ name, id }) => <option key={id} value={id}>{name}{id !== name && ' · ' + id}</option>)}
        </select>
        {errors.resource_id && <p role="alert" className="text-sm text-red-800">{errors.resource_id}</p>}
        <p className="text-sm text-slate-600">SiteToSpend limits these agents to this resource. Google grants read access across the account for this tool.</p>
        <div className="sm:w-fit"><button className={SUBMIT} disabled={processing || !data.resource_id}>Share read-only access</button></div>
    </form>;
}

function ShareInput({ tool, business, close }) {
    const [field, label, type, placeholder] = fields[tool.key] || [];
    const { data, setData, post, processing, errors } = useForm({ consent: true, ...(field ? { [field]: '' } : { account: tool.account }) });
    return <form className="mt-4 space-y-3 rounded-xl bg-stone-50 p-4" onSubmit={(event) => {
        event.preventDefault();
        post(route('agents.tools.share', [business.uuid, tool.key]), { preserveScroll: true, onSuccess: close });
    }}>
        {instructions[tool.key] && <p className="text-sm text-slate-700">{instructions[tool.key]}</p>}
        {type === 'textarea' ? <label className="block text-sm font-medium">{label}
            <textarea className="mt-2 block w-full rounded-lg border-stone-300 text-sm" rows={5} placeholder={placeholder}
                required value={data[field]} onChange={(event) => setData(field, event.target.value)} />
        </label> : field ? <Field id={tool.key + '-' + field} label={label} type={type} required value={data[field]}
            autoComplete={type === 'password' ? 'new-password' : 'off'} placeholder={placeholder}
            {...(type === 'number' ? { min: '0.01', step: '0.01' } : {})} onChange={(event) => setData(field, event.target.value)} />
            : <p className="text-sm">Allow the listed agents to read reporting data for Google Ads account {tool.account}?</p>}
        {Object.values(errors).map((error) => <p key={error} role="alert" className="text-sm text-red-800">{error}</p>)}
        <div className="flex flex-wrap items-center gap-3">
            <div><button className={SUBMIT} disabled={processing}>{['clarity', 'hubspot', 'google_ads'].includes(tool.key) ? 'Share read-only access' : 'Share with agents'}</button></div>
            <button type="button" className={button} disabled={processing} onClick={close}>Cancel</button>
        </div>
    </form>;
}

function Tool({ business, tool, choices }) {
    const [editing, setEditing] = useState(false);
    const [removing, setRemoving] = useState(false);
    const [busy, setBusy] = useState(false);
    const isGoogle = google.includes(tool.key);
    const unavailable = tool.key === 'google_ads' && !tool.account;
    const selecting = choices?.tool === tool.key;
    const start = () => {
        if (!isGoogle) return setEditing(true);
        setBusy(true);
        router.post(route('agents.google.start', [business.uuid, tool.key]), {}, { onFinish: () => setBusy(false) });
    };
    return <li className="py-5">
        <div className="flex flex-wrap items-start justify-between gap-3">
            <div className="min-w-0 flex-1 basis-60">
                <h3 className="font-semibold">{tool.name}</h3>
                <p className="mt-1 text-sm leading-5 text-slate-600">{unavailable ? 'SiteToSpend needs to verify your managed account first. You can share a daily export below.' : tool.reason}</p>
                <p className="mt-2 text-xs font-medium text-slate-500">{tool.agents.join(' · ')}</p>
                {tool.resource && <p className={'mt-2 flex items-center gap-1.5 break-all text-sm ' + (tool.current ? 'text-emerald-800' : 'text-amber-800')}>
                    {tool.current && <CheckCircleIcon className="h-5 w-5 shrink-0" />}{tool.resource}{!tool.current && ' · Review access'}
                </p>}
            </div>
            <div className="flex flex-wrap items-center gap-3">
                {!unavailable && !editing && !!tool.agents.length && <button className={button} disabled={busy} onClick={start}
                    aria-label={(isGoogle ? 'Choose access for ' : 'Share ') + tool.name}>
                    {selecting ? 'Change Google account' : tool.resource ? 'Update' : isGoogle ? 'Choose in Google' : 'Share'}
                </button>}
                {tool.resource && !removing && <button className="text-sm font-medium text-red-700" disabled={busy}
                    aria-label={'Remove ' + tool.name} onClick={() => setRemoving(true)}>Remove</button>}
            </div>
        </div>
        {selecting && <GoogleChoice key={choices.selection} business={business} tool={tool} choices={choices} />}
        {editing && <ShareInput tool={tool} business={business} close={() => setEditing(false)} />}
        {removing && <div className="mt-3 space-y-3 rounded-lg bg-red-50 p-4 text-sm">
            <p>Remove {tool.name} from this workspace? Agents will lose access. Previous reports will stay available.</p>
            <button disabled={busy} className="mr-4 font-semibold text-red-800" onClick={() => {
                setBusy(true);
                router.delete(route('agents.tools.disconnect', [business.uuid, tool.key]), {
                    preserveScroll: true, onFinish: () => { setRemoving(false); setBusy(false); },
                });
            }}>Confirm removal</button>
            <button disabled={busy} onClick={() => setRemoving(false)}>Cancel</button>
        </div>}
    </li>;
}

const needs = {
    conversion_manager: 'Share GA4, HubSpot or a booking export to start.',
    reporting_analyst: 'Share GA4, HubSpot or ad performance to start.',
    paid_media_manager: 'Share a daily budget and ad performance to start.',
    competitor_analyst: 'Choose a competitor page to start.',
    ad_creative_producer: 'Share a creative brief to start.',
};

export default function AgentAccess({ business, tools, choices, hires, studioUrl, onDone }) {
    const { errors = {} } = usePage().props;
    const studio = studioUrl && <div className="mb-5 flex flex-wrap items-center justify-between gap-3 rounded-xl border border-orange-100 bg-orange-50 p-4">
        <div>
            <h2 className="font-semibold">Ad Creative Producer</h2>
            <p className="mt-1 text-sm text-slate-700">Create images now or share a brief for ad copy.</p>
        </div>
        <div><Link className={SUBMIT + ' gap-2'} href={studioUrl}><PaintBrushIcon className="h-4 w-4" />Open Creative Studio</Link></div>
    </div>;
    if (!business.website) return <>{studio}<ConfirmWebsite business={business} hires={hires} /></>;
    const selected = tools.find((tool) => tool.key === choices?.tool);
    const pending = hires.filter((hire) => hire.status === 'pending' && needs[hire.role] && !(studioUrl && hire.role === 'ad_creative_producer'));
    const ordered = selected ? [selected, ...tools.filter((tool) => tool !== selected)] : tools;
    return <section className={panel}>
        {studio}
        <div className="flex flex-wrap items-center justify-between gap-3">
            <h2 className="text-xl font-semibold">Choose what to share</h2>
            <span className="inline-flex items-center gap-1.5 rounded-full bg-emerald-50 px-3 py-1 text-xs font-semibold text-emerald-800">
                <LockClosedIcon className="h-4 w-4" />Read-only access
            </span>
        </div>
        <p className="mt-2 max-w-2xl text-sm leading-6 text-slate-600">Your agents start when they have enough information. You can skip tools or remove access later. Any live change needs your separate approval.</p>
        {tools.some((tool) => google.includes(tool.key)) && <p className="mt-3 max-w-2xl text-sm leading-6 text-slate-600">
            Google grants read access across the account for each tool you choose. We list the resources so you can select one.
            Only the listed agents use it for ongoing checks. Workspace members and authorised SiteToSpend administrators can
            view reports. Removing access stops future checks with that tool and keeps past reports.{' '}
            <a className="font-medium underline" href={route('privacy') + '#google-data'} target="_blank" rel="noopener noreferrer">How we use Google data</a>
        </p>}
        {pending.length > 0 && <ul className="mt-4 space-y-1 rounded-xl bg-stone-50 p-4 text-sm">{pending.map((hire) =>
            <li key={hire.uuid}><strong>{hire.name}</strong> · {needs[hire.role]}</li>)}</ul>}
        {errors.google_access && <p role="alert" className="mt-4 rounded-lg bg-red-50 p-3 text-sm text-red-900">{errors.google_access}</p>}
        <ul className="mt-3 divide-y divide-stone-200">{ordered.map((tool) =>
            <Tool key={tool.key} tool={tool} choices={choices} business={business} />)}</ul>
        <button onClick={onDone} className={button}>View agent work</button>
    </section>;
}
