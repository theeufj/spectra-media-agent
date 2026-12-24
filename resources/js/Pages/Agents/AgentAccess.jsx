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
const funnels = {
    lead: 'Visit → Form start → Submit',
    shop: 'View item → Cart → Checkout → Purchase',
    signup: 'Visit → Sign up',
};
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
    clarity: <><a className="font-medium underline" href="https://clarity.microsoft.com/" target="_blank" rel="noopener noreferrer">Open Microsoft Clarity</a> as a project admin. Choose your project, then Settings → Data Export → Generate new API token. Paste the token below.</>,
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

function sharedWith(tool, expanded) {
    return expanded ? [...tool.agents, ...(tool.insightAgents ?? [])] : tool.agents;
}

function ResourceChoice({ business, choices, tool }) {
    const { data, setData, post, processing, errors } = useForm({ resource_id: '', selection: choices.selection });
    const adImport = ads.includes(tool.key);
    const label = adImport ? tool.name + ' account' : { ga4: 'GA4 property', gtm: 'GTM container', search_console: 'Search Console site' }[tool.key];
    const recipients = sharedWith(tool, choices.insights);
    return <form className="mt-4 space-y-3 rounded-xl bg-stone-50 p-4" onSubmit={(event) => {
        event.preventDefault();
        post(route(adImport ? 'agents.ads.select' : 'agents.google.select', [business.uuid, tool.key]));
    }}>
        <label htmlFor="resource_id" className="block text-sm font-medium">{label}</label>
        <select id="resource_id" required className={FIELD} value={data.resource_id} onChange={(event) => setData('resource_id', event.target.value)}>
            <option value="">{adImport ? 'Choose an ad account' : 'Choose one resource'}</option>
            {choices.resources.map(({ name, id }) => <option key={id} value={id}>{name}{!adImport && id !== name && ' · ' + id}</option>)}
        </select>
        {[errors.resource_id, errors.selection, errors.account, errors.insights, errors.funnel].filter(Boolean).map((error) =>
            <p key={error} role="alert" className="text-sm text-red-800">{error}</p>)}
        <p className="text-sm font-medium">{recipients.length
            ? <>{adImport && 'Share reports with '}{recipients.join(' · ')}</>
            : 'Save this resource to your business. No agents will have access.'}</p>
        {choices.insights && <p className="text-sm text-slate-700">Expanded read-only insights
            {choices.funnel && <> · {funnels[choices.funnel]}</>}
        </p>}
        <p className="text-sm text-slate-600">{adImport
            ? <>SiteToSpend will request reports only for the selected account.{tool.resource && ' Saving replaces your existing ' + tool.name + ' connection.'}</>
            : 'SiteToSpend uses only this resource. Google grants read access across the account for this tool.'}</p>
        <div className="sm:w-fit"><button className={SUBMIT} disabled={processing || !data.resource_id}>
            {!recipients.length ? 'Save connection' : adImport ? 'Share reports' : 'Share read-only access'}
        </button></div>
    </form>;
}

function ConfirmSource({ tool, business, preview, close, permissions }) {
    const [field, label, type, placeholder] = fields[tool.key] || [];
    const recipients = sharedWith(tool, permissions.insights);
    const { data, setData, post, processing, errors } = useForm({
        consent: true,
        ...permissions,
        ...(field ? { [field]: preview.brief || '' } : { account: tool.account }),
    });
    const submit = {
        competitor: 'Compare this page', brief: 'Approve brief and draft', budget: 'Save daily target',
        performance: 'Import performance', events: 'Import references',
    }[tool.key] || (recipients.length ? 'Allow read-only import' : 'Save connection');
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
        {!recipients.length ? <p className="text-sm font-medium">Save this connection to your business. No agents will have access.</p>
            : !!tool.insightIds?.length && <p className="break-words text-sm font-medium">Share read-only data with {recipients.join(' · ')}</p>}
        {type === 'textarea' ? <label className="block text-sm font-medium">{label}
            <textarea className="mt-2 block w-full rounded-lg border-stone-300 text-sm" rows={5} placeholder={placeholder}
                required value={data[field]} onChange={(event) => setData(field, event.target.value)} />
        </label> : field ? <Field id={tool.key + '-' + field} label={label} type={type} required value={data[field]}
            autoComplete={type === 'password' ? 'new-password' : 'off'} placeholder={placeholder}
            {...(type === 'number' ? { min: '0.01', step: '0.01' } : {})} onChange={(event) => setData(field, event.target.value)} />
            : <p className="break-words text-sm">Allow reporting access to {tool.name} account {tool.account}?</p>}
        {Object.values(errors).map((error) => <p key={error} role="alert" className="text-sm text-red-800">{error}</p>)}
        <div className="flex flex-wrap items-center gap-3">
            <div><button className={SUBMIT} disabled={processing || (field && !data[field].trim())}>{submit}</button></div>
            <button type="button" className={button} disabled={processing} onClick={close}>Cancel</button>
        </div>
    </form>;
}

function InsightOptions({ tool, expanded, setExpanded, funnel, setFunnel, disabled, dual }) {
    const additional = tool.insightAgents ?? [];
    return <div className="mt-3 text-sm text-slate-700">
        <label className="flex items-start gap-2 font-medium">
            <input type="checkbox" className="mt-0.5 rounded border-stone-300 text-brand-dark focus:ring-brand-dark"
                aria-label={'Expanded read-only insights for ' + tool.name} aria-describedby={'scope-' + tool.key}
                checked={expanded} disabled={disabled || (dual && tool.current && tool.insights)}
                onChange={(event) => {
                    setExpanded(event.target.checked);
                    if (!event.target.checked) setFunnel('');
                }} />
            Expanded read-only insights
        </label>
        <div id={'scope-' + tool.key} className="ml-6 mt-1 space-y-1 text-xs leading-5 text-slate-600">
            {!!additional.length && <p>{tool.agents.length ? 'Also share with ' : 'Share with '}{additional.join(' · ')}</p>}
            {tool.key === 'clarity' && <p>Include aggregate signs of friction such as dead clicks and rage clicks. Recordings and heatmaps stay in Clarity.</p>}
            {tool.key === 'ga4' && <p>Compare the last two weeks and optionally include aggregate counts and drop-offs at each funnel step.</p>}
            {dual && <p>{tool.current && tool.insights
                ? 'Remove one account before reducing access on the other.'
                : 'To share both ad accounts, select Expanded read-only insights here too.'}
                {' '}Reports keep providers separate. Budget pacing needs a single account.</p>}
        </div>
        {tool.key === 'ga4' && expanded && <label className="mt-2 block max-w-md font-medium">
            Conversion funnel (optional)
            <select className={FIELD + ' mt-1'} value={funnel} disabled={disabled} onChange={(event) => setFunnel(event.target.value)}>
                <option value="">No funnel analysis</option>
                {Object.entries(funnels).map(([value, label]) => <option key={value} value={value}>{label}</option>)}
            </select>
        </label>}
    </div>;
}

function Source({ business, tool, choices, connectedAds }) {
    const [preview, setPreview] = useState(null);
    const [removing, setRemoving] = useState(false);
    const [busy, setBusy] = useState(null);
    const [error, setError] = useState('');
    const { key, name, current, resource } = tool;
    const suggestion = web[key];
    const isGoogle = google.includes(key);
    const isHubSpotOAuth = key === 'hubspot' && tool.oauth;
    const live = !suggestion && !manual.includes(key);
    const connected = tool.connected ?? current;
    const canExpand = live && !!tool.insightIds?.length;
    const adImport = ads.includes(key);
    const directSignIn = adImport && tool.directAvailable;
    const provider = key === 'google_ads' ? 'Google' : 'Microsoft';
    const unavailable = adImport && !directSignIn && !tool.account;
    const otherAd = adImport && connectedAds.find((ad) => ad.key !== key && ad.hasRecipients !== false);
    const sharingBoth = !!(otherAd && tool.agents.length);
    const dual = !!(canExpand && otherAd?.insights);
    const selecting = choices?.tool === key && (!adImport || directSignIn) && (!sharingBoth || (dual && choices.insights));
    const approved = !!(canExpand && current && tool.insights);
    const [expanded, setExpanded] = useState(selecting ? !!choices.insights : approved);
    const [funnel, setFunnel] = useState((selecting ? choices.funnel : approved && tool.funnel) || '');
    const permissions = canExpand && expanded ? {
        insights: true, insightIds: tool.insightIds, ...(key === 'ga4' && funnel ? { funnel } : {}),
    } : { recipientIds: tool.recipientIds };
    const recipients = sharedWith(tool, permissions.insights);
    const losingAccess = connected ? (tool.sharedWith ?? []).filter((agent) => !recipients.includes(agent)) : [];
    const activeAds = connectedAds.filter((ad) => (ad.connected ?? ad.current) && ad.hasRecipients !== false);
    const exportBlocked = key === 'performance' && activeAds.length > 0;
    const blocked = exportBlocked || (sharingBoth && !dual)
        || (key === 'budget' && activeAds.length > 1);
    const eligible = live || tool.agents.length > 0;
    const needsConsent = sharingBoth && dual && !permissions.insights;
    const changed = current && !selecting && (approved !== expanded || (expanded && funnel !== (tool.funnel || '')));
    const canShare = connected && tool.connection && recipients.length > 0 && !selecting && (!current || changed);
    let action = live ? 'Connect' : key === 'budget' ? 'Set target' : 'Enter data';
    if (resource) action = 'Update';
    if (suggestion) action = suggestion.action;
    if (directSignIn) action = (tool.direct ? 'Reconnect with ' : 'Sign in with ') + provider;
    if (selecting) action = 'Change ' + (adImport ? provider : 'Google') + ' account';
    const fallback = suggestion?.manual || (isHubSpotOAuth && 'Use a private app token')
        || (directSignIn && tool.account && !selecting && 'Use managed account ' + tool.account);
    let reason = suggestion?.reason || tool.reason;
    if (key === 'hubspot') reason = 'Read deals across your selected HubSpot account to import won-deal counts without contact details.';
    if (directSignIn) reason = 'Choose one account for daily spend, clicks and conversion reports.';
    if (unavailable) reason = 'Direct sign-in for ' + name + ' is unavailable. Ask SiteToSpend to enable it.';
    else if (adImport && blocked) reason = 'Remove ' + otherAd.name + ' first to switch ad accounts.'
        + (canExpand ? ' To use both, turn on Expanded read-only insights for ' + otherAd.name
            + ' and confirm access there, then repeat for ' + name + '.' : '');
    if (key === 'budget' && activeAds.length) reason = activeAds.length > 1
        ? 'Budget pacing requires one connected ad account.'
        : 'Optional. Set a target to compare daily spend with your budget.';
    if (exportBlocked) reason = 'Agents use ' + activeAds.map((ad) => ad.name).join(' and ') + ' for ad performance. Remove connected accounts to use a CSV.';

    const requestOptions = (label) => {
        setBusy(label);
        setError('');
        return {
            preserveScroll: true,
            onError: (errors) => {
                if (!errors.google_access && !errors.hubspot_access && !errors.ads_access) setError(Object.values(errors)[0] || 'Please try again.');
            },
            onFinish: () => setBusy(null),
        };
    };
    const start = async () => {
        setError('');
        if (directSignIn) {
            router.post(route('agents.ads.start', [business.uuid, key]), { ...permissions, consent: true }, requestOptions('Connecting…'));
            return;
        }
        if (isGoogle || isHubSpotOAuth) {
            const url = isGoogle ? route('agents.google.start', [business.uuid, key]) : route('agents.hubspot.start', business.uuid);
            // Google confirms standard access when the owner selects a property.
            const access = isGoogle && tool.agents.length && !permissions.insights ? {} : permissions;
            router.post(url, access, requestOptions('Connecting…'));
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
                {resource && <p className={'mt-1 flex items-center gap-1.5 break-all text-sm ' + (connected ? 'text-emerald-800' : 'text-amber-800')}>
                    {connected && <CheckCircleIcon className="h-5 w-5 shrink-0" />}{connected && live && (tool.direct ? 'Connected directly · ' : 'Connected · ')}{resource}{!connected && ' · Review access'}
                </p>}
                <p className="mt-1 text-sm leading-5 text-slate-600">{reason}</p>
                {directSignIn && !blocked && !preview && !removing && <p id={'permissions-' + key} className="mt-2 text-sm leading-5 text-slate-700">
                    If you can edit campaigns, {provider} may grant edit permissions too. SiteToSpend only lists accounts and reads reports.
                    {' '}For read-only access enforced by {provider}, sign in as a <strong>{key === 'google_ads' ? 'Google Ads Read-only user' : 'Microsoft Advertising Viewer'}</strong>.
                </p>}
                {connected && live && <p className="mt-2 text-sm text-slate-700">
                    {tool.sharedWith?.length ? 'Shared with ' + tool.sharedWith.join(' · ') : 'Saved to this business. No agent access.'}
                </p>}
                {!selecting && !canShare && (!connected || !live || !current) && !!tool.agents.length && <p className="mt-2 text-xs font-medium text-slate-600">{tool.agents.join(' · ')}</p>}
                {canExpand && (!unavailable || tool.connection) && !blocked && (!otherAd || dual) && !selecting && !removing && <>
                    <InsightOptions tool={tool} expanded={expanded} setExpanded={setExpanded} funnel={funnel}
                        setFunnel={setFunnel} disabled={!!busy || !!preview} dual={dual} />
                    {changed && !preview && !canShare && <p role="status" className="mt-2 text-sm text-amber-800">
                        {needsConsent ? 'Select Remove to stop sharing this source.' : 'Select ' + action + ' to confirm this change.'} Your existing access is still active.
                    </p>}
                </>}
                {canShare && !blocked && !needsConsent && !removing && !preview && <p className="mt-2 text-sm font-semibold text-slate-800">
                    Share read-only data with {recipients.join(' · ')}
                </p>}
                {!connected && (canExpand || directSignIn) && !blocked && !unavailable && !recipients.length && !selecting && !preview && <p className="mt-2 text-sm text-slate-600">
                    You can connect this source without sharing it with any agents.
                </p>}
                {!blocked && !needsConsent && !removing && losingAccess.length > 0 && <p className="mt-2 text-sm text-amber-800">
                    Updating this connection will remove access for {losingAccess.join(' · ')}.
                </p>}
            </div>
            {!preview && !removing && <div className="flex flex-wrap items-center gap-3 sm:flex-col sm:items-end sm:gap-2">
                {busy && <p role="status" className="py-2.5 text-sm font-medium">{busy}</p>}
                {!busy && !blocked && eligible && <>
                    {canShare && !needsConsent && <button className="rounded-lg bg-brand-dark px-4 py-2.5 text-sm font-semibold text-white hover:bg-brand-darker"
                        aria-label={'Share ' + name + ' with agents'} onClick={() => {
                            setError('');
                            router.post(route('agents.tools.authorize', [business.uuid, key]), {
                                connection: tool.connection, consent: true, ...permissions,
                            }, requestOptions('Sharing…'));
                        }}>Share with agents</button>}
                    {current && live && tool.canRefresh !== false && !selecting && !changed && <button className={button + ' inline-flex items-center gap-2'}
                        aria-label={'Refresh ' + name} onClick={() => {
                            const url = route('agents.tools.refresh', [business.uuid, key]);
                            router.post(url, {}, requestOptions('Refreshing…'));
                        }}><ArrowPathIcon className="h-4 w-4" />Refresh now</button>}
                    {!unavailable && <button className={live && connected ? 'text-sm font-semibold text-brand-darker hover:underline disabled:opacity-50' : button}
                        aria-label={isGoogle ? 'Choose access for ' + name : suggestion || directSignIn ? action : action + ' ' + name}
                        aria-describedby={directSignIn ? 'permissions-' + key : undefined}
                        disabled={needsConsent} onClick={start}>{action}</button>}
                    {fallback && <button disabled={needsConsent} className="text-sm text-slate-600 underline disabled:opacity-50" onClick={() => {
                        setError('');
                        setPreview({});
                    }}>{fallback}</button>}
                </>}
                {!busy && resource && <button className="text-sm font-medium text-red-700 hover:underline"
                    aria-label={'Remove ' + name} onClick={() => setRemoving(true)}>Remove</button>}
            </div>}
        </div>
        {error && <p role="alert" className="mt-3 text-sm text-red-800">{error}</p>}
        {selecting && !removing && <ResourceChoice key={choices.selection} business={business} tool={tool} choices={choices} />}
        {preview && !blocked && eligible && !needsConsent && <ConfirmSource key={tool.account} tool={tool} business={business} preview={preview}
            permissions={permissions} close={() => setPreview(null)} />}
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
    conversion_manager: 'Connect Google Analytics, Microsoft Clarity or HubSpot. One is enough to start.',
    reporting_analyst: 'Connect Analytics, HubSpot or an ad account, or share expanded insights from Clarity.',
    paid_media_manager: 'Connect an ad account or add a daily report and budget.',
    competitor_analyst: 'Choose a suggested competitor or enter a page to compare.',
    ad_creative_producer: 'Import and approve a brief from your website.',
};

function WebsiteSource({ business, hire }) {
    const { post, processing, errors } = useForm({ website: business.website, consent: true });
    return <li className="flex flex-wrap items-center justify-between gap-3 py-5">
        <div className="min-w-0 flex-1 basis-60">
            <h3 className="font-semibold">{hire.name}</h3>
            <p className="mt-1 break-words text-sm text-slate-600">Run weekly public checks on {business.website}.</p>
            {errors.website && <p role="alert" className="mt-2 text-sm text-red-800">{errors.website}</p>}
        </div>
        <button className={button} disabled={processing} aria-label={'Use website for ' + hire.name}
            onClick={() => post(route('agents.website', [business.uuid, hire.uuid]))}>
            {processing ? 'Connecting…' : 'Use website'}
        </button>
    </li>;
}

export default function AgentAccess({ business, tools, choices, hires, studioUrl, onDone }) {
    const { errors = {} } = usePage().props;
    const studio = studioUrl && <Link className="inline-flex items-center gap-2 text-sm font-semibold text-brand-darker hover:underline"
        href={studioUrl}><PaintBrushIcon className="h-4 w-4" />Open Creative Studio</Link>;
    if (!business.website) return <><ConfirmWebsite business={business} hires={hires} />{studio}</>;

    const pending = hires.filter((hire) => hire.status === 'pending' && needs[hire.role]);
    const websiteChecks = hires.filter((hire) => hire.ownerSetup && hire.status === 'pending' && ['seo_auditor', 'tag_manager'].includes(hire.role));
    const needsConversion = pending.some((hire) => hire.role === 'conversion_manager');
    const imports = tools.filter(({ key }) => !manual.includes(key) && !web[key]);
    const directAds = imports.some((tool) => tool.directAvailable || tool.direct);
    const googleTools = imports.some((tool) => google.includes(tool.key));
    const connectedAds = imports.filter((tool) => ads.includes(tool.key) && (tool.resource || tool.current));
    const adAccess = connectedAds.map((ad) => [ad.key, ad.current, ad.insights, ad.hasRecipients]);
    const noAgents = !imports.some((tool) => tool.agents.length || tool.insightIds?.length);
    const priority = (tool) => {
        if (tool.key === choices?.tool) return 0;
        if (needsConversion && ['ga4', 'clarity', 'hubspot'].includes(tool.key)) return 1;
        if (tool.resource) return 2;
        return ads.includes(tool.key) && !tool.account && !tool.directAvailable ? 4 : 3;
    };
    imports.sort((first, second) => priority(first) - priority(second));
    const suggestions = tools.filter(({ key }) => web[key]);
    const extras = tools.filter(({ key }) => manual.includes(key));
    // Discard unsubmitted choices if the recipients or available permissions change.
    const accessKey = (tool) => [
        business.uuid, tool.key, tool.connection, tool.connected, tool.current, tool.insights, tool.funnel, tool.insightIds, tool.recipientIds, tool.account,
        tool.directAvailable, tool.direct, choices?.tool === tool.key && choices.selection, [...ads, 'performance', 'budget'].includes(tool.key) && adAccess,
    ].join(':');
    const list = (sources) => <ul className="divide-y divide-stone-200">{sources.map((tool) =>
        <Source key={accessKey(tool)} tool={tool} choices={choices} business={business} connectedAds={connectedAds} />)}</ul>;

    return <div className="space-y-5">
        <section className={panel}>
            <div className="flex flex-wrap items-center justify-between gap-3">
                <h2 className="text-xl font-semibold">Connect your data</h2>
                <span className="inline-flex items-center gap-1.5 rounded-full bg-emerald-50 px-3 py-1 text-xs font-semibold text-emerald-800">
                    <LockClosedIcon className="h-4 w-4" />{directAds ? 'Read-only reporting' : 'Read-only access'}
                </span>
            </div>
            <p className="mt-2 text-sm leading-6 text-slate-600">
                {noAgents ? 'Connect sources now, even without active agents. New connections stay with this business until you approve agent access. No work starts when you connect.'
                    : 'Connect a source for your business. Only the agents listed for that source get access. Expanded insights let additional agents use the data in reports. AI apps connected to those agents can read their new reports.'}
                {' '}You can remove access anytime. Live changes need separate approval.
            </p>
            {pending.length === 1 && <p className="mt-4 rounded-xl bg-stone-50 p-4 text-sm">
                <strong>{pending[0].name}</strong> · {needs[pending[0].role]}
            </p>}
            {pending.length > 1 && <details className="mt-4 rounded-xl bg-stone-50 p-4 text-sm">
                <summary className="cursor-pointer font-semibold">{pending.length} agents need input</summary>
                <ul className="mt-3 space-y-2">{pending.map((hire) =>
                    <li key={hire.uuid}><strong>{hire.name}</strong> · {needs[hire.role]}</li>)}</ul>
            </details>}
            {(googleTools || directAds) && <p className="mt-4 text-sm leading-6 text-slate-600">
                {googleTools && 'For Analytics, Search Console and Tag Manager, Google grants read access across the account for each tool you choose. Select one resource for this business. '}
                Workspace members and authorised SiteToSpend administrators can view reports. Removing access stops future checks with that tool and keeps past reports.{' '}
                {(googleTools || imports.some((tool) => tool.key === 'google_ads')) && <a className="font-medium underline"
                    href={route('privacy') + '#google-data'} target="_blank" rel="noopener noreferrer">How we use Google data</a>}
            </p>}
            {[errors.google_access, errors.hubspot_access, errors.ads_access, errors.recipientIds, errors.connection, errors.insights].filter(Boolean).map((error) =>
                <p key={error} role="alert" className="mt-4 rounded-lg bg-red-50 p-3 text-sm text-red-900">{error}</p>)}
            {imports.some((tool) => tool.current && tool.canRefresh !== false) && <p className="mt-3 text-sm text-slate-600">
                <strong>Refresh now</strong> requests a new run for each active agent using that source. Agents can reuse expanded summaries for up to 30 minutes for Clarity and five minutes for other tools.
            </p>}
            {!!websiteChecks.length && !choices && <ul className="divide-y divide-stone-200">
                {websiteChecks.map((hire) => <WebsiteSource key={hire.uuid} hire={hire} business={business} />)}
            </ul>}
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
        {onDone && <button onClick={onDone} className={button}>View agent work</button>}
    </div>;
}
