import { useEffect, useState } from 'react';
import { router, useForm } from '@inertiajs/react';
import { ClipboardDocumentIcon, KeyIcon } from '@heroicons/react/24/outline';
import { bookingDayExample } from '@/utils/bookingDay';
import { FIELD, Field, SUBMIT } from '@/Components/Forms';

const KINDS = { provider: 'Sales or booking provider', website: 'Website events', performance: 'Performance account' };
const EXAMPLES = {
    provider: { reference: 'B123', status: 'confirmed', amount_cents: 10000, refunded_cents: 2500 },
    website: { reference: 'B123', event_id: 'V321', kind: 'confirmation' },
    performance: { spend_cents: 15000, clicks: 75, conversions: 2.5 },
};
const INSTRUCTIONS = {
    provider: 'Use a unique reference and a status of confirmed, pending or cancelled. Record cumulative refunds in cents on the original sale day. Optional source and campaign_id codes link spend to outcomes.',
    website: 'Keep the provider reference across referral, enquiry, booking and confirmation events. Use a unique event ID each time. Include source and campaign_id on the first event when known.',
    performance: 'Send one row per account per day with spend in cents, clicks and attributed conversions. Match source and campaign_id to your booking or sales data. Avoid accounts already covered by a native feed.',
};
const ACTION = 'rounded py-2 text-sm font-semibold text-brand-darker hover:underline disabled:opacity-50';
const CONFIRM = {
    rotate: { action: 'Confirm rotation', message: 'Rotating immediately invalidates the current token. Update the integration with the new one.' },
    revoke: { action: 'Confirm revoke', message: 'Revoking stops imports permanently. Assignments using this source will need a replacement.' },
    schedule: { action: 'Confirm stop', message: 'Saved data stays available. To resume scheduled imports, your team will need to run the import command again.' },
};
const endpoint = (id) => window.location.origin + '/api/agent-sources/' + id + '/days';

function Secret({ source, token, dismiss }) {
    const [visible, reveal] = useState(false);
    const [status, setStatus] = useState('');
    async function copy() {
        try {
            await navigator.clipboard.writeText(token);
            setStatus('Copied');
        } catch {
            reveal(true);
            setStatus('Select and copy the token below.');
        }
    }

    return <section className="mt-5 space-y-2 rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-950">
        <h3 className="flex items-start gap-2 font-semibold"><KeyIcon className="h-5 w-5 shrink-0" /><span className="break-all">Token for {source.name}</span></h3>
        <p>Save this token in your integration’s secret store now. Once you leave this screen you’ll need to rotate it to get a new one.</p>
        <p className="break-all font-mono text-xs">{endpoint(source.uuid)}</p>
        <div className="flex flex-wrap items-center gap-x-4">
            <button type="button" className={ACTION + ' inline-flex items-center gap-1'} onClick={copy}>
                <ClipboardDocumentIcon className="h-4 w-4" />Copy token
            </button>
            <button type="button" className={ACTION} onClick={() => reveal(!visible)}>{visible ? 'Hide token' : 'Reveal token'}</button>
            <button type="button" className={ACTION + ' ml-auto'} onClick={dismiss}>Done</button>
        </div>
        {status && <p role="status">{status}</p>}
        {visible && <code className="block select-all break-all rounded bg-white p-3">{token}</code>}
    </section>;
}

function NewSource({ business }) {
    const { data, setData, post, reset, processing, errors } = useForm({ name: '', kind: 'provider', currency: 'AUD' });
    return <form className="mt-5 grid items-start gap-3 sm:grid-cols-[minmax(0,1fr)_7rem]" onSubmit={(event) => {
        event.preventDefault();
        post(route('admin.agents.sources.store', business.uuid), { preserveScroll: true, onSuccess: () => reset('name') });
    }}>
        <div>
            <label className="text-sm font-medium text-slate-700" htmlFor="kind">Source type</label>
            <select className={FIELD + ' mt-1.5'} id="kind" value={data.kind} onChange={(event) => setData('kind', event.target.value)}>
                {Object.entries(KINDS).map(([kind, name]) => <option key={kind} value={kind}>{name}</option>)}
            </select>
        </div>
        <div>
            <label className="text-sm font-medium text-slate-700" htmlFor="currency">Currency</label>
            <select className={FIELD + ' mt-1.5'} id="currency" value={data.currency} onChange={(event) => setData('currency', event.target.value)}>
                {['AUD', 'NZD', 'USD', 'CAD', 'GBP', 'EUR', 'SGD', 'HKD'].map((currency) => <option key={currency}>{currency}</option>)}
            </select>
        </div>
        <Field id="name" label="Source name" maxLength={80} required value={data.name} error={errors.name} placeholder="e.g. Online bookings"
            onChange={(event) => setData('name', event.target.value)} />
        <button type="submit" className={SUBMIT + ' sm:mt-[26px]'} disabled={processing}>Add source</button>
        {Object.keys(errors).filter((field) => field !== 'name').map((field) =>
            <p key={field} role="alert" className="text-sm text-red-800 sm:col-span-2">{errors[field]}</p>)}
    </form>;
}

function MetaAds({ business, bound }) {
    const { configured, currency, account } = business.metaAds;
    const { data, setData, post, processing, errors } = useForm({
        meta_account: account || '', meta_goal: bound?.metaGoal || 'lead', meta_confirmed: false,
    });
    return <details className="mt-5 rounded-xl border border-stone-200 bg-stone-50 p-4 text-sm">
        <summary className="cursor-pointer font-semibold text-brand-darker">Meta Ads reporting · {bound ? 'Refresh account' : 'Add managed account'}</summary>
        {!configured ? <p className="mt-2 text-slate-700">Enable Facebook Ads and configure the SiteToSpend Business Manager and system user before importing.</p>
            : <form className="mt-3 space-y-3" onSubmit={(event) => {
                event.preventDefault();
                post(route('admin.agents.sources.meta', business.uuid), {
                    preserveScroll: true, onSuccess: () => setData('meta_confirmed', false),
                });
            }}>
                <p className="text-slate-700">Import the last 28 complete days for this business in {currency}, {business.timezone || 'UTC'}. We check campaign costs against the account total. Page publishing access is separate.</p>
                <div className="grid gap-3 sm:grid-cols-2">
                    <Field id="meta_account" label="Managed ad account ID" value={data.meta_account} required readOnly={!!account}
                        maxLength={29} placeholder="act_123456789" onChange={(event) => setData('meta_account', event.target.value)} />
                    <div>
                        <label className="text-sm font-medium text-slate-700" htmlFor="meta_goal">Website pixel conversion</label>
                        <select id="meta_goal" className={FIELD + ' mt-1.5'} value={data.meta_goal} disabled={!!bound} onChange={(event) => setData('meta_goal', event.target.value)}>
                            <option value="lead">Lead</option><option value="signup">Completed registration</option><option value="purchase">Purchase</option>
                        </select>
                    </div>
                </div>
                <p className="text-slate-700">Daily refresh runs at 6 am when a permitted recurring agent uses this source. The business owner selects agents in Business feeds.</p>
                <label className="flex items-start gap-2">
                    <input className="mt-0.5 rounded border-stone-300 text-brand-darker" type="checkbox" checked={data.meta_confirmed} required
                        onChange={(event) => setData('meta_confirmed', event.target.checked)} />
                    <span>I verified this ad account belongs to {business.name} and have permission to import it for reporting.</span>
                </label>
                {Object.entries(errors).map(([name, error]) => <p key={name} role="alert" className="text-red-800">{error}</p>)}
                <button className={SUBMIT} type="submit" disabled={processing || !data.meta_confirmed || !data.meta_account}>
                    {processing ? 'Checking Meta Ads…' : bound ? 'Refresh and enable daily imports' : 'Verify and import Meta Ads'}
                </button>
            </form>}
    </details>;
}

function Source({ source, business, disabled }) {
    const [confirm, setConfirm] = useState(null);
    const [error, setError] = useState('');
    const [busy, setBusy] = useState(false);
    const timezone = business.timezone || 'UTC';

    function change() {
        setBusy(true);
        setError('');
        const url = route('admin.agents.sources.' + confirm, [business.uuid, source.uuid]);
        const options = {
            preserveScroll: true,
            onFinish: () => { setBusy(false); setConfirm(null); },
            onError: (errors) => setError(Object.values(errors)[0]),
        };
        if (confirm === 'rotate') router.post(url, {}, options);
        else router.delete(url, options);
    }

    return <li className="py-5 text-sm last:pb-0">
        <div className="flex flex-wrap items-center gap-x-4 gap-y-2">
            <div className="mr-auto min-w-0">
                <h3 className="break-words text-base font-semibold">{source.name}</h3>
                <p className="text-slate-600">{KINDS[source.kind]} · {source.currency}</p>
            </div>
            <span className={'rounded-full px-3 py-1 text-xs font-semibold ' + (source.revoked_at ? 'bg-stone-100 text-slate-500'
                : source.last_day ? 'bg-emerald-50 text-emerald-900' : 'bg-amber-50 text-amber-900')}>
                {source.revoked_at ? 'Revoked' : source.last_day ? 'Latest day · ' + source.last_day : 'No data yet'}
            </span>
        </div>
        {!source.revoked_at && <>
            {source.native ? <p className="mt-3 text-slate-600">SiteToSpend imports this source directly. <code className="break-all text-xs">{source.uuid}</code></p> : <details className="mt-3 text-slate-700">
                <summary className="cursor-pointer font-semibold text-brand-darker">Integration instructions</summary>
                <div className="mt-2 space-y-3 rounded-xl bg-stone-50 p-4 leading-6">
                    <p>From a secure server, send a complete day in {business.timezone || 'UTC'} once that day has ended.</p>
                    <code className="block break-all text-xs leading-5">POST {endpoint(source.uuid)}<br />Authorization: Bearer &lt;token&gt;<br />Content-Type: application/json</code>
                    <p>{INSTRUCTIONS[source.kind]} Use anonymous identifiers only. Never include personal details or put the token in browser code.</p>
                    <pre className="whitespace-pre-wrap break-words text-xs leading-5">{JSON.stringify({
                        day: '2026-01-12', revision: 1, rows: [EXAMPLES[source.kind]],
                    }, null, 2)}</pre>
                    <p>Send an empty rows array to confirm zero activity. For a correction, send the entire day again with a higher revision.</p>
                    {source.kind === 'performance' && !source.last_day && <p>To import previously saved daily performance, run <code>agents:sync-performance</code> before sending any data. The first successful import disables the token.</p>}
                </div>
            </details>}
            {source.next_import && <p className="mt-2 text-slate-600">
                Next import · <time dateTime={source.next_import}>{new Date(source.next_import).toLocaleString('en-AU', {
                    timeZone: timezone, dateStyle: 'medium', timeStyle: 'short',
                })}</time> ({timezone})
            </p>}
            {source.import_issue && <p role="alert" className="mt-2 break-words rounded-lg bg-amber-50 p-3 text-amber-950">{source.import_issue}</p>}
            {confirm && !disabled ? <div className="mt-3 rounded-lg bg-amber-50 p-3">
                <p>{confirm === 'schedule' && source.metaGoal ? 'Existing reports stay available. Resume imports from Meta Ads reporting above.' : CONFIRM[confirm].message}</p>
                <button type="button" className={ACTION + ' mr-5'} onClick={change} disabled={busy}>{CONFIRM[confirm].action}</button>
                <button type="button" className={ACTION} onClick={() => setConfirm(null)} disabled={busy}>Cancel</button>
            </div> : <div className="mt-1 flex flex-wrap gap-x-5">
                {!source.native && <button type="button" className={ACTION} disabled={disabled} onClick={() => setConfirm('rotate')}>Rotate token</button>}
                {source.next_import && <button type="button" className={ACTION} disabled={disabled} onClick={() => setConfirm('schedule')}>Stop scheduled imports</button>}
                <button type="button" className={ACTION + ' text-red-800'} disabled={disabled} onClick={() => setConfirm('revoke')}>Revoke source</button>
            </div>}
            {error && <p role="alert" className="text-red-800">{error}</p>}
        </>}
    </li>;
}

function BookingGuide({ sources, business }) {
    const [providerId, selectProvider] = useState('');
    const [websiteId, selectWebsite] = useState('');
    const active = sources.filter(row => !row.native && !row.revoked_at);
    const providers = active.filter(row => row.kind === 'provider');
    const provider = providers.find(row => row.uuid === providerId);
    const websites = active.filter(row => row.kind === 'website' && row.currency === provider?.currency);
    const website = websites.find(row => row.uuid === websiteId);
    return <details className="mt-4 rounded-xl border border-stone-200 p-4 text-sm leading-6">
        <summary className="cursor-pointer font-semibold text-brand-dark">Send CRM or booking data with website events</summary>
        <p className="mt-3">For a sales or booking export alone, add a provider above and use its integration instructions. To submit two complete feeds together, add a provider and a website in the same currency and store both tokens on your server.</p>
        <div className="my-3 grid gap-3 sm:grid-cols-2">
            <label>Booking or CRM feed
                <select className={FIELD + ' mt-1'} value={provider?.uuid ?? ''} onChange={event => {
                    selectProvider(event.target.value);
                    selectWebsite('');
                }}>
                    <option value="">Choose a provider</option>
                    {providers.map(row => <option key={row.uuid} value={row.uuid}>{row.name} · {row.currency}</option>)}
                </select>
            </label>
            <label>Website feed
                <select className={FIELD + ' mt-1'} disabled={!websites.length} value={website?.uuid ?? ''} onChange={event => selectWebsite(event.target.value)}>
                    <option value="">{provider && !websites.length ? 'Add a website feed in ' + provider.currency : 'Choose a website'}</option>
                    {websites.map(row => <option key={row.uuid} value={row.uuid}>{row.name}</option>)}
                </select>
            </label>
        </div>
        {website && provider && <div className="space-y-3 rounded-lg bg-stone-50 p-4">
            <p>Send a complete closed day in {business.timezone || 'UTC'}. Use anonymous references and only events actually recorded on the website. A blank list confirms zero activity.</p>
            <code className="block break-all text-xs leading-5">POST {window.location.origin}/api/agent-sources/{provider.uuid}/booking-days/{website.uuid}<br />
                Authorization: Bearer &lt;provider-token&gt;.&lt;website-token&gt;<br />Content-Type: application/json</code>
            <pre className="whitespace-pre-wrap break-words text-xs leading-5">{JSON.stringify(bookingDayExample('2026-01-12', provider.currency), null, 2)}</pre>
            <p>For an amendment or cancellation, resend both complete lists on the original day with a higher revision. Use pending, confirmed or cancelled. Report refunds cumulatively on confirmed sales.</p>
            <p>Save both feeds privately in Business feeds and compare seven days against your own records before sharing with agents.</p>
        </div>}
    </details>;
}

export default function DataSources({ business, sources, sourceToken }) {
    const [secret, setSecret] = useState(null);
    const updated = sources.find((source) => source.uuid === secret?.uuid && !source.revoked_at);
    useEffect(() => {
        if (!sourceToken) return;
        // Keep the one-time credential out of browser history and future Inertia visits.
        setSecret(sourceToken);
        router.replaceProp('sourceToken', null);
    }, [sourceToken]);

    return <section className="min-w-0 rounded-2xl border border-stone-200 bg-white p-5 shadow-sm sm:p-6">
        <div className="flex flex-wrap items-center justify-between gap-3">
            <h2 className="text-xl font-semibold tracking-tight">Data sources</h2>
            {!!sources.length && <button className={ACTION} onClick={() => router.reload({ only: ['sources'] })}>Refresh sources</button>}
        </div>
        <p className="mt-2 text-sm leading-6 text-slate-600">
            Add one source per account. Use a token to send complete daily records from your system. The owner selects sources and agents in Connect your data → Business feeds.
        </p>
        {!updated && business.metaAds && <MetaAds business={business} bound={sources.find((source) => source.metaGoal && !source.revoked_at)} />}
        {updated ? <Secret source={updated} token={secret.token} dismiss={() => setSecret(null)} /> : <NewSource business={business} />}
        {!updated && <BookingGuide business={business} sources={sources} />}
        <ul className="mt-6 divide-y divide-stone-200 border-t border-stone-200">
            {sources.map((source) => <Source key={source.uuid} source={source} business={business} disabled={!!updated} />)}
        </ul>
    </section>;
}
