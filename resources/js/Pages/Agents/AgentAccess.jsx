import { useState } from 'react';
import { Link, router, useForm, usePage } from '@inertiajs/react';
import { ArrowPathIcon, CheckCircleIcon, LockClosedIcon, PaintBrushIcon } from '@heroicons/react/24/outline';
import { Field, FIELD, SUBMIT } from '@/Components/Forms';
import { fetchJson } from '@/utils/http';

const button = 'rounded-lg border border-stone-300 bg-white px-4 py-2.5 text-sm font-semibold text-slate-800 hover:bg-stone-50 disabled:opacity-50';
const panel = 'rounded-2xl border border-stone-200 bg-white p-5 shadow-sm sm:p-6';
const google = ['ga4', 'search_console', 'gtm'];
const ads = ['google_ads', 'microsoft_ads'];
const manual = ['performance', 'events', 'budget'];
const web = {
    competitor: { route: 'agents.import.competitors', action: 'Find competitors', manual: 'Enter a URL',
        reason: 'When you select Find competitors, we send your domain, offer and location from your public website to an AI provider for suggestions. We check the suggested sites for shared terms. You choose which page to compare.' },
    brief: { route: 'agents.import.brief', action: 'Import from website', manual: 'Write a brief',
        reason: 'Start with the offer on your website. Review and edit the brief before creating a draft.' },
};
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
    clarity: 'In Microsoft Clarity, open Settings → Data Export. Generate a token for this project so the agent can import session totals directly.',
    hubspot: 'Use a dedicated HubSpot token with only the crm.objects.deals.read permission.',
    events: 'Use anonymous codes only. Leave out names, emails and other personal details.',
    performance: 'Paste one row per date, including the header. Agents use your connected ad account first.',
    brief: 'Start with the offer name on a line of its own (5–30 characters). Include approved claims only. Your brief may be processed by an AI provider to create a draft.',
};

function ConfirmWebsite({ business, hires }) {
    const { data, setData, post, processing, errors } = useForm({
        name: '', website: '', timezone: Intl.DateTimeFormat().resolvedOptions().timeZone || 'UTC',
    });
    return <section className={panel}>
        <h2 className="text-xl font-semibold">Confirm your website</h2>
        <p className="mt-2 text-sm leading-6 text-slate-600">{hires.map((hire) => hire.name).join(' · ')}</p>
        <p className="mt-3 text-sm text-slate-600">Your agents can start public checks on this site. Next, choose the services your agents can read.</p>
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

function ConfirmSource({ tool, business, preview, close }) {
    const [field, label, type, placeholder] = fields[tool.key] || [];
    const { data, setData, post, processing, errors } = useForm({
        consent: true,
        ...(field ? { [field]: preview.brief || '' } : { account: tool.account }),
    });
    const submit = {
        competitor: 'Compare this page', brief: 'Approve brief and draft', budget: 'Save daily target',
        performance: 'Import performance', events: 'Import references',
    }[tool.key] || 'Allow read-only import';
    return <form className="mt-4 space-y-3 rounded-xl bg-stone-50 p-4" onSubmit={(event) => {
        event.preventDefault();
        post(route('agents.tools.share', [business.uuid, tool.key]), { preserveScroll: true, onSuccess: close });
    }}>
        {preview.competitors && <fieldset className="min-w-0 space-y-2">
            <legend className="text-sm font-semibold">Choose a possible competitor or enter another URL</legend>
            {preview.competitors.map(({ name, url, matches }) => <button key={url} type="button"
                className="block w-full rounded-lg border border-stone-200 bg-white p-3 text-left text-sm hover:border-brand-dark aria-pressed:border-brand-dark aria-pressed:bg-orange-50"
                aria-pressed={data.competitor_url === url} onClick={() => setData(field, url)}>
                <span className="block break-words font-medium">{name}</span>
                <span className="block break-all text-xs text-slate-600">{url}</span>
                {!!matches?.length && <span className="mt-1 block break-words text-xs text-slate-700">
                    <span className="font-medium">Shared terms</span> · {matches.join(' · ')}
                </span>}
            </button>)}
        </fieldset>}
        {instructions[tool.key] && <p className="text-sm text-slate-700">{instructions[tool.key]}</p>}
        {type === 'textarea' ? <label className="block text-sm font-medium">{label}
            <textarea className="mt-2 block w-full rounded-lg border-stone-300 text-sm" rows={5} placeholder={placeholder}
                required value={data[field]} onChange={(event) => setData(field, event.target.value)} />
        </label> : field ? <Field id={tool.key + '-' + field} label={label} type={type} required value={data[field]}
            autoComplete={type === 'password' ? 'new-password' : 'off'} placeholder={placeholder}
            {...(type === 'number' ? { min: '0.01', step: '0.01' } : {})} onChange={(event) => setData(field, event.target.value)} />
            : <p className="break-words text-sm">Allow the listed agents to read reporting data for {tool.name} account {tool.account}?</p>}
        {Object.values(errors).map((error) => <p key={error} role="alert" className="text-sm text-red-800">{error}</p>)}
        <div className="flex flex-wrap items-center gap-3">
            <div><button className={SUBMIT} disabled={processing || (field && !data[field].trim())}>{submit}</button></div>
            <button type="button" className={button} disabled={processing} onClick={close}>Cancel</button>
        </div>
    </form>;
}

function Source({ business, tool, choices, connectedAd }) {
    const [preview, setPreview] = useState(null);
    const [removing, setRemoving] = useState(false);
    const [busy, setBusy] = useState(null);
    const [error, setError] = useState('');
    const { key, name, current, resource } = tool;
    const suggestion = web[key];
    const isGoogle = google.includes(key);
    const isHubSpotOAuth = key === 'hubspot' && tool.oauth;
    const live = !suggestion && !manual.includes(key);
    const selecting = choices?.tool === key;
    const adImport = ads.includes(key);
    const exportBlocked = key === 'performance' && connectedAd?.current;
    const blocked = exportBlocked || (adImport && (!tool.account || (connectedAd && connectedAd.key !== key)));
    let action = live ? 'Connect' : key === 'budget' ? 'Set target' : 'Enter data';
    if (resource) action = 'Update';
    if (suggestion) action = suggestion.action;
    if (selecting) action = 'Change Google account';
    const fallback = suggestion?.manual || (isHubSpotOAuth && 'Use a private app token');
    let reason = suggestion?.reason || tool.reason;
    if (key === 'hubspot') reason = 'Read deals across your selected HubSpot account to import won-deal counts without contact details.';
    if (adImport && blocked) reason = !tool.account
        ? 'Ask SiteToSpend to link your managed account for read-only reporting.'
        : 'Remove ' + connectedAd.name + ' first to switch ad accounts.';
    if (key === 'budget' && connectedAd?.current) reason = 'Optional. Set a target to compare daily spend with your budget.';
    if (exportBlocked) reason = 'Agents use ' + connectedAd.name + ' for ad performance. Remove that connection to use a CSV.';

    const requestOptions = (label) => {
        setBusy(label);
        setError('');
        return {
            preserveScroll: true,
            onError: (errors) => {
                if (!errors.google_access && !errors.hubspot_access) setError(Object.values(errors)[0] || 'Please try again.');
            },
            onFinish: () => setBusy(null),
        };
    };
    const start = async () => {
        setError('');
        if (isGoogle || isHubSpotOAuth) {
            const url = isGoogle ? route('agents.google.start', [business.uuid, key]) : route('agents.hubspot.start', business.uuid);
            router.post(url, {}, requestOptions('Connecting…'));
            return;
        }
        if (!suggestion) return setPreview({});
        setBusy(key === 'brief' ? 'Reading website…' : 'Checking possible competitors…');
        try {
            const result = await fetchJson(route(suggestion.route, business.uuid), { method: 'POST' });
            if (key === 'competitor' && !result?.competitors?.length) {
                setError('No matching sites found. Enter a page to compare instead.');
            } else if (key === 'brief' && !result?.brief?.trim()) {
                setError('No offer found. Write your own brief instead.');
            } else {
                setPreview(result);
            }
        } catch (err) {
            setError(err.body?.errors?.[key]?.[0] || 'Import unavailable. Try again or enter the details yourself.');
        } finally {
            setBusy(null);
        }
    };
    return <li className="py-5">
        <div className="flex flex-wrap items-start justify-between gap-3">
            <div className="min-w-0 flex-1 basis-60">
                <h3 className="font-semibold">{name}</h3>
                {resource && <p className={'mt-1 flex items-center gap-1.5 break-all text-sm ' + (current ? 'text-emerald-800' : 'text-amber-800')}>
                    {current && <CheckCircleIcon className="h-5 w-5 shrink-0" />}{resource}{!current && ' · Review access'}
                </p>}
                <p className="mt-1 text-sm leading-5 text-slate-600">{reason}</p>
                {!!tool.agents.length && <p className="mt-2 text-xs font-medium text-slate-600">{tool.agents.join(' · ')}</p>}
            </div>
            {!preview && !removing && <div className="flex flex-wrap items-center gap-3 sm:flex-col sm:items-end sm:gap-2">
                {busy && <p role="status" className="py-2.5 text-sm font-medium">{busy}</p>}
                {!busy && !blocked && !!tool.agents.length && <>
                    {current && live && !selecting && <button className={button + ' inline-flex items-center gap-2'}
                        aria-label={'Refresh ' + name} onClick={() => {
                            const url = route('agents.tools.refresh', [business.uuid, key]);
                            router.post(url, {}, requestOptions('Refreshing…'));
                        }}><ArrowPathIcon className="h-4 w-4" />Refresh now</button>}
                    <button className={live && current ? 'text-sm font-semibold text-brand-darker hover:underline' : button}
                        aria-label={isGoogle ? 'Choose access for ' + name : suggestion ? action : action + ' ' + name}
                        onClick={start}>{action}</button>
                    {fallback && <button className="text-sm text-slate-600 underline" onClick={() => {
                        setError('');
                        setPreview({});
                    }}>{fallback}</button>}
                </>}
                {!busy && resource && <button className="text-sm font-medium text-red-700 hover:underline"
                    aria-label={'Remove ' + name} onClick={() => setRemoving(true)}>Remove</button>}
            </div>}
        </div>
        {error && <p role="alert" className="mt-3 text-sm text-red-800">{error}</p>}
        {selecting && <GoogleChoice key={choices.selection} business={business} tool={tool} choices={choices} />}
        {preview && <ConfirmSource key={tool.account} tool={tool} business={business} preview={preview} close={() => setPreview(null)} />}
        {removing && <div className="mt-3 space-y-3 rounded-lg bg-red-50 p-4 text-sm">
            <p>Remove {name} from this workspace? Agents will lose access. Previous reports will stay available.</p>
            <button disabled={!!busy} className="mr-4 font-semibold text-red-800" onClick={() => {
                const url = route('agents.tools.disconnect', [business.uuid, key]);
                router.delete(url, { ...requestOptions('Removing…'), onSuccess: () => setRemoving(false) });
            }}>Confirm removal</button>
            <button disabled={!!busy} onClick={() => setRemoving(false)}>Cancel</button>
        </div>}
    </li>;
}

const needs = {
    conversion_manager: 'Connect Analytics, HubSpot or Clarity for activity totals.',
    reporting_analyst: 'Connect Analytics, HubSpot or an ad account.',
    paid_media_manager: 'Connect a managed ad account or add a daily report and budget.',
    competitor_analyst: 'Choose a suggested competitor or enter a page to compare.',
    ad_creative_producer: 'Import and approve a brief from your website.',
};

export default function AgentAccess({ business, tools, choices, hires, studioUrl, onDone }) {
    const { errors = {} } = usePage().props;
    const studio = studioUrl && <Link className="inline-flex items-center gap-2 text-sm font-semibold text-brand-darker hover:underline"
        href={studioUrl}><PaintBrushIcon className="h-4 w-4" />Open Creative Studio</Link>;
    if (!business.website) return <><ConfirmWebsite business={business} hires={hires} />{studio}</>;

    const pending = hires.filter((hire) => hire.status === 'pending' && needs[hire.role]);
    const imports = tools.filter(({ key }) => !manual.includes(key) && !web[key]);
    const connectedAd = imports.find((tool) => ads.includes(tool.key) && (tool.resource || tool.current));
    const priority = (tool) => {
        if (tool.key === choices?.tool) return 0;
        if (tool.resource) return 1;
        return ads.includes(tool.key) && !tool.account ? 3 : 2;
    };
    imports.sort((first, second) => priority(first) - priority(second));
    const suggestions = tools.filter(({ key }) => web[key]);
    const extras = tools.filter(({ key }) => manual.includes(key));
    const list = (sources) => <ul className="divide-y divide-stone-200">{sources.map((tool) =>
        <Source key={tool.key} tool={tool} choices={choices} business={business} connectedAd={connectedAd} />)}</ul>;

    return <div className="space-y-5">
        <section className={panel}>
            <div className="flex flex-wrap items-center justify-between gap-3">
                <h2 className="text-xl font-semibold">Connect your data</h2>
                <span className="inline-flex items-center gap-1.5 rounded-full bg-emerald-50 px-3 py-1 text-xs font-semibold text-emerald-800">
                    <LockClosedIcon className="h-4 w-4" />Read-only access
                </span>
            </div>
            <p className="mt-2 text-sm leading-6 text-slate-600">Choose the sources your agents can read. Each connection covers the agents listed below it. You can remove access anytime. Live changes need separate approval.</p>
            {pending.length > 0 && <details className="mt-4 rounded-xl bg-stone-50 p-4 text-sm">
                <summary className="cursor-pointer font-semibold">{pending.length === 1 ? '1 agent needs input' : pending.length + ' agents need input'}</summary>
                <ul className="mt-3 space-y-2">{pending.map((hire) =>
                    <li key={hire.uuid}><strong>{hire.name}</strong> · {needs[hire.role]}</li>)}</ul>
            </details>}
            {imports.some((tool) => google.includes(tool.key)) && <p className="mt-4 text-sm leading-6 text-slate-600">
                Google grants read access across the account for each tool you choose. Select one resource for the listed agents.
                Workspace members and authorised SiteToSpend administrators can view reports. Removing access stops future checks with that tool and keeps past reports.{' '}
                <a className="font-medium underline" href={route('privacy') + '#google-data'} target="_blank" rel="noopener noreferrer">How we use Google data</a>
            </p>}
            {[errors.google_access, errors.hubspot_access].filter(Boolean).map((error) =>
                <p key={error} role="alert" className="mt-4 rounded-lg bg-red-50 p-3 text-sm text-red-900">{error}</p>)}
            {imports.some((tool) => tool.current) && <p className="mt-3 text-sm text-slate-600">
                <strong>Refresh now</strong> requests a new run for each active agent using that source.
            </p>}
            {imports.length > 0 && list(imports)}
        </section>
        {(suggestions.length > 0 || studio) && <section className={panel}>
            <div className="flex flex-wrap items-center justify-between gap-2">
                <h2 className="text-lg font-semibold">Website research</h2>
                {studio}
            </div>
            {list(suggestions)}
        </section>}
        {extras.length > 0 && <details className={panel} open={extras.some((tool) => tool.resource) || undefined}>
            <summary className="cursor-pointer font-semibold">Manual inputs and exports</summary>
            <p className="mt-2 text-sm text-slate-600">Use these for a budget target, individual booking matches or data you can’t import directly.</p>
            {list(extras)}
        </details>}
        <button onClick={onDone} className={button}>View agent work</button>
    </div>;
}
