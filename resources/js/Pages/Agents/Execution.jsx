import { CampaignFields, SearchFields, PaidResults } from '@/Components/Agents/PaidCampaign';
import HubSpotDeal from '@/Components/Agents/HubSpotDeal';
import { WordPressFields, WordPressExperiment } from '@/Components/Agents/WordPressLanding';
import ActionRecovery from '@/Components/Agents/ActionRecovery';
import { useEffect, useState } from 'react';
import { Head, Link, useForm, usePoll } from '@inertiajs/react';
import { ArrowLeftIcon, ShieldCheckIcon } from '@heroicons/react/24/outline';
import AgentLayout from '@/Layouts/AgentLayout';
import { BUTTON, Errors, LINK } from '@/Components/CreativeStudio/StudioControls';
import { fetchJson } from '@/utils/http';

const BOX = 'rounded-2xl border border-stone-200 bg-white p-5 shadow-sm sm:p-7';
const LABEL = 'block space-y-2 font-semibold text-slate-800';
const FIELD = 'block w-full rounded-lg border-stone-300 text-base font-normal focus:border-brand-dark focus:ring-brand-dark';
const PRIMARY = 'rounded-lg bg-brand-dark px-5 py-3 font-semibold text-white hover:bg-brand-darker disabled:cursor-not-allowed disabled:opacity-50';
const PROMPTS = {
    hubspot: 'Review one deal at a time. Follow-ups are internal tasks. No email is sent.',
    google_search: 'Create a paused Search campaign. Starting delivery requires a separate campaign connection and approval.',
    google_ads: 'Only the selected campaign can change. Enabling it can start spending immediately at its existing budget.',
    wordpress: 'Enter only the fields you want to change on the published page. The theme controls where the excerpt appears.',
    facebook: 'The text will appear publicly on the selected Facebook Page. Use plain text without links.',
    mailchimp: 'Choose an unscheduled regular draft for your full subscribed audience. Preview checks the draft and recipients. Sending needs separate approval and cannot be undone.',
};
const ACTIONS = { hubspot: 'Apply HubSpot change', google_search: 'Create paused campaign', google_ads: 'Apply campaign change', wordpress: 'Update published page', facebook: 'Publish post', mailchimp: 'Send email' };
const STATUS = {
    review: 'Awaiting your approval', queued: 'Queued', running: 'Verifying provider response', succeeded: 'Verified',
    cancelled: 'Cancelled', expired: 'Expired before execution', blocked: 'Blocked before execution',
    unconfirmed: 'Outcome unknown. Check the provider before any further action.',
    confirmed_applied: 'Confirmed by operator · applied', confirmed_absent: 'Confirmed by operator · no change',
};
const date = value => new Date(value).toLocaleString(undefined, { dateStyle: 'medium', timeStyle: 'short' });

function Updates() {
    usePoll(5000, { only: ['history', 'channels', 'paid', 'landingEnabled'] });
    return null;
}

// Suggestions are editable starting points. Never fill a recipient, budget or activation choice.
function DraftOptions({ context, pageDraft, channel, input, choose }) {
    if (context && context.status !== 'completed') return null;
    const options = !context && channel === 'wordpress' ? Object.entries(pageDraft || {}).filter(([key]) => ['title', 'excerpt'].includes(key)) : [];
    for (const line of context?.result?.evidence || []) {
        if (channel === 'wordpress' && context.step === 'search_snippet') {
            const copy = line.match(/^Draft (title|description) — (.+)$/u);
            if (copy) options.push([copy[1] === 'title' ? 'title' : 'excerpt', copy[2]]);
        }
        if (channel === 'facebook' && context.step === 'test_headlines') {
            const copy = line.match(/^[AB] \(Headline \d+\) “(.+)”$/u);
            if (copy) options.push(['message', copy[1]]);
        }
    }
    if (input.experiment_goal !== undefined || !options.length) return null;
    return <div className="space-y-3 rounded-xl bg-stone-50 p-4">
        <h3 className="font-semibold">{context ? 'Start with your agent’s draft' : 'Drafts from Content Marketing Manager'}</h3>
        {options.map(([key, text], index) => <div key={index} className="space-y-1">
            <p>{text}</p>
            <button className={LINK} type="button" disabled={input[key] === text} onClick={() => choose(key, text)}>
                {key === 'message' ? 'Use as post ' + (index + 1) : key === 'title' ? 'Use as page title' : 'Use as excerpt'}
            </button>
        </div>)}
    </div>;
}

// Keep Mailchimp reads local to this view, outside browser history and the approval form.
function useMailchimp(url, version) {
    const [result, setResult] = useState({});
    useEffect(() => {
        if (!url) return;
        const controller = new AbortController();
        const { signal } = controller;
        fetchJson(url, { signal, cache: 'no-store' }).then(data => {
            if (!data?.checked_at) throw new Error();
            if (!signal.aborted) setResult({ url, version, data });
        }).catch(error => {
            if (signal.aborted) return;
            const message = error.status === 422 ? error.body?.message : error.status === 429
                ? 'Please wait a minute before checking Mailchimp again.'
                : 'Could not read Mailchimp. Check your sign-in, agent assignment and connection.';
            setResult({ url, version, error: message });
        });
        return () => controller.abort();
    }, [url, version]);
    return url === result.url && version === result.version ? result : { loading: !!url };
}

function MailchimpDrafts({ url, value, choose }) {
    const [page, setPage] = useState(1);
    const [version, setVersion] = useState(0);
    const { loading, data, error } = useMailchimp(url && (url + '?page=' + page), version);
    const load = next => {
        choose('');
        setPage(next);
        setVersion(version + 1);
    };
    return <div className="space-y-3">
        {loading && <p role="status">Finding Mailchimp drafts…</p>}
        {error && <p role="alert" className="text-amber-900">{error}</p>}
        {data?.series && <p className="text-sm text-slate-700">{data.series}</p>}
        {data && (data.drafts.length ?
            <label className={LABEL}>Mailchimp draft
                <select className={FIELD} value={value || ''} required onChange={event => choose(event.target.value)}>
                    <option value="">Select a draft</option>
                    {data.drafts.map(draft => <option key={draft.id} value={draft.id}>
                        {draft.subject} · {draft.count} subscribed · #{draft.id}
                    </option>)}
                </select>
            </label> :
            !data.series && <p role="status">No matching drafts on this page. Save a regular email in Mailchimp for the entire connected audience of up to {data.limit} subscribers.</p>)}
        {!loading && <div className="flex flex-wrap items-center gap-4 text-sm">
            {page > 1 && <button type="button" className={LINK} onClick={() => load(page - 1)}>Newer drafts</button>}
            {data?.more && <button type="button" className={LINK} onClick={() => load(page + 1)}>Older drafts</button>}
            <button type="button" className={LINK} onClick={() => load(1)}>Refresh drafts</button>
        </div>}
    </div>;
}

function MailchimpResults({ url }) {
    const [version, setVersion] = useState(0);
    const { loading, data, error } = useMailchimp(version ? url : null, version);
    return <section className="space-y-3 rounded-xl bg-stone-50 p-4">
        <div className="flex flex-wrap items-center justify-between gap-2">
            <h4 className="font-semibold">Mailchimp results</h4>
            <button type="button" className={LINK} disabled={loading} onClick={() => setVersion(version + 1)}>
                {loading ? 'Checking results…' : version ? 'Refresh email results' : 'Check email results'}
            </button>
        </div>
        {error && <p role="alert" className="text-amber-900">{error}</p>}
        {data && <div role="status" className="space-y-3">
            <p className="text-sm text-slate-600">Checked {date(data.checked_at)}</p>
            {data.status === 'sending' ? <p>Mailchimp is still sending. {data.sent} of {data.count} sent. Check again later.</p> : <>
                <dl className="grid grid-cols-2 gap-3 sm:grid-cols-3">
                    {Object.entries({
                        Sent: data.sent, 'Hard bounces': data.hard, 'Soft bounces': data.soft,
                        'Unique opens': data.opens, 'Unique clickers': data.clicks,
                        Unsubscribes: data.unsubscribed, Complaints: data.complaints,
                    }).map(([label, count]) => <div key={label}>
                        <dt className="text-sm text-slate-600">{label}</dt>
                        <dd className="font-semibold">{count ?? 'Not tracked'}</dd>
                    </div>)}
                </dl>
                <p className="text-sm text-slate-600">Mailchimp totals can change. Sent counts do not confirm inbox delivery. Privacy features can affect recorded opens.</p>
            </>}
        </div>}
    </section>;
}

function Preview({ channels, previewUrl, draftsUrl, hubspotUrl, landingEnabled, paid, context, pageDraft, showPageDraft }) {
    const [channel, select] = useState(showPageDraft && channels.wordpress ? 'wordpress' : Object.keys(channels)[0]);
    const form = useForm({ input: {} });
    const { input } = form.data;
    const field = key => ({
        value: input[key] ?? '',
        onChange: event => form.setData('input', { ...input, [key]: event.target.value }),
    });
    const submit = event => {
        event.preventDefault();
        if (form.processing || (channel === 'mailchimp' && !input.campaign_id)) return;
        const values = Object.fromEntries(Object.entries(input).filter(([, v]) => typeof v !== 'string' || v.trim() !== ''));
        form.transform(() => ({ channel, input: values, task: context?.uuid ?? null }));
        form.post(previewUrl, {
            onSuccess: ({ props }) => {
                form.reset();
                const review = props.history?.find(item => item.channel === channel && item.status === 'review');
                if (review) requestAnimationFrame(() => {
                    const target = document.getElementById('review-' + review.uuid);
                    target?.focus({ preventScroll: true });
                    target?.scrollIntoView?.({ block: 'start' });
                });
            },
        });
    };
    return <form className={BOX + ' space-y-5'} onSubmit={submit}>
        <h2 className="text-xl font-semibold">Prepare a change</h2>
        <fieldset disabled={form.processing} className="space-y-4">
            <label className={LABEL}>Destination
                <select className={FIELD} value={channel} onChange={event => {
                    select(event.target.value);
                    form.reset();
                    form.clearErrors();
                }}>{Object.entries(channels).map(([key, label]) => <option value={key} key={key}>{label}</option>)}</select>
            </label>
            <p className="leading-6 text-slate-600">{PROMPTS[channel]}</p>
            <DraftOptions context={context} pageDraft={pageDraft} channel={channel} input={input} choose={(key, value) => form.setData('input', { ...input, [key]: value })} />
            {channel === 'google_ads' && <CampaignFields input={input} field={field} limits={paid?.google_ads} setInput={value => form.setData('input', value)} />}
            {channel === 'google_search' && <SearchFields input={input} field={field} limits={paid?.google_search} setInput={value => form.setData('input', value)} />}
            {channel === 'facebook' && <label className={LABEL}>Post text
                <textarea rows={5} className={FIELD} required maxLength={2000} {...field('message')} />
            </label>}
            {channel === 'mailchimp' && <MailchimpDrafts url={draftsUrl} value={input.campaign_id}
                choose={id => form.setData('input', { campaign_id: id })} />}
            {channel === 'hubspot' && <HubSpotDeal url={hubspotUrl} input={input} onChange={value => form.setData('input', value)} />}
            {channel === 'wordpress' && <WordPressFields input={input} field={field} setInput={value => form.setData('input', value)}
                pageDraft={pageDraft} enabled={landingEnabled} />}
        </fieldset>
        <Errors errors={form.errors} />
        <button className={BUTTON} disabled={form.processing || (channel === 'mailchimp' && !input.campaign_id)} type="submit">{form.processing ? 'Checking destination…' : 'Preview only'}</button>
    </form>;
}

function Operation({ item, previewUrl }) {
    const form = useForm({ confirm: false });
    const review = item.status === 'review';
    function decide(decision) {
        if (form.processing || (decision === 'approve' && !form.data.confirm)) return;
        form.transform(({ confirm }) => ({ decision, confirm }));
        form.post(item.url, { preserveScroll: true });
    }
    return <article tabIndex={-1} id={'review-' + item.uuid} className={BOX + ' scroll-mt-8 space-y-4'}>
        <div className="flex flex-wrap items-center justify-between gap-3">
            <h3 className="text-lg font-semibold">{item.label}</h3>
            <p className={'text-sm font-semibold ' + (item.status === 'succeeded' ? 'text-emerald-800' : 'text-amber-900')}>{item.resultsUrl ? 'Send accepted' : STATUS[item.status]}</p>
        </div>
        <p className="text-sm text-slate-600">{date(item.created_at)}{item.linked && ' · Linked to an investigation'}</p>
        <details open={review}>
            <summary className="cursor-pointer font-semibold">Exact change</summary>
            <dl className="divide-y divide-stone-100">{Object.entries(item.preview).map(([key, value]) =>
                <div key={key} className="py-3">
                    <dt className="text-sm font-semibold text-slate-600">{key}</dt>
                    <dd dir="auto" className="mt-1 max-h-96 overflow-auto whitespace-pre-wrap break-words">{value}</dd>
                </div>)}</dl>
        </details>
        {item.receipt && <div className="break-words">
            {item.resultsUrl && <h4 className="font-semibold">At send time</h4>}
            <p>{item.receipt.summary}</p><p className="text-sm text-slate-600">{item.receipt.reference}</p>
        </div>}
        <ActionRecovery execution={item} status={item.status} />
        {item.paidResultsUrl && <PaidResults url={item.paidResultsUrl} />}
        {item.experimentUrl && <WordPressExperiment item={item} previewUrl={previewUrl} />}
        {item.resultsUrl && <MailchimpResults url={item.resultsUrl} />}
        {review && <div className="rounded-xl border border-amber-200 bg-amber-50 p-4">
            <p className="mb-3 text-sm">Approval expires {date(item.expires_at)}. Confirm the exact destination, content, permissions and impact above.</p>
            <label className="flex cursor-pointer items-start gap-3 font-semibold">
                <input type="checkbox" checked={form.data.confirm} onChange={e => form.setData('confirm', e.target.checked)}
                    className="mt-1 rounded border-amber-400 text-brand-dark focus:ring-brand-dark" />
                I authorise this exact live action now.
            </label>
        </div>}
        <Errors errors={form.errors} />
        {(review || item.status === 'queued') && <div className="flex flex-wrap gap-3">
            <button type="button" className={BUTTON} disabled={form.processing} onClick={() => decide('cancel')}>Cancel</button>
            {review && <button type="button" className={PRIMARY} disabled={form.processing || !form.data.confirm} onClick={() => decide('approve')}>{ACTIONS[item.channel]}</button>}
        </div>}
    </article>;
}

export default function Execution({ business, channels, context, pageDraft, showPageDraft, previewUrl, draftsUrl, hubspotUrl, landingEnabled, paid, workspaceUrl, history }) {
    return <AgentLayout businessUuid={business.uuid}>
        <Head title={'Live actions · ' + business.name} />
        <div className="mx-auto max-w-3xl space-y-6 break-words">
            <Link href={context?.source || workspaceUrl} className={LINK + ' inline-flex items-center gap-2'}><ArrowLeftIcon className="h-4 w-4" />{context ? 'Investigation' : business.name}</Link>
            <h1 className="text-4xl font-bold tracking-tight">Live actions</h1>
            <p className="flex items-start gap-3 leading-7 text-slate-600"><ShieldCheckIcon className="mt-1 h-5 w-5 shrink-0" />
                Preview changes for {business.name}. Only your separate approval here can send, publish or change a live account.</p>
            {showPageDraft && !Object.keys(pageDraft || {}).length && <p role="status" className="rounded-xl bg-amber-50 p-4 text-sm text-amber-900">
                These suggestions are no longer available. Check the latest Content Marketing Manager report and your WordPress connection.
            </p>}
            {context && <div className={BOX}>
                <h2 className="font-semibold">{context.title}</h2>
                {context.result && <div className="mt-2 space-y-2 leading-6 text-slate-700">
                    <p>{context.result.summary}</p>
                    <p>{context.result.next_step}</p>
                </div>}
                {context.status === 'needs_input' && <p className="mt-2 text-amber-900">Resolve the missing evidence before making any live decision.</p>}
                <p className="mt-2 text-sm text-slate-600">{context.from_plan
                    ? 'After approval, this action’s status appears in your marketing plan review.'
                    : 'After approval, the original AI connection can read this action’s channel and status.'}</p>
            </div>}
            {history.some(item => ['running','queued'].includes(item.status)) && <Updates />}
            {Object.keys(channels).length ? <Preview key={JSON.stringify([business.uuid, Object.keys(channels), context?.uuid, showPageDraft, paid, landingEnabled])} showPageDraft={showPageDraft} channels={channels} previewUrl={previewUrl} draftsUrl={draftsUrl} hubspotUrl={hubspotUrl} landingEnabled={landingEnabled} paid={paid} context={context} pageDraft={pageDraft} />
                : <p>No eligible destination is connected. Contact SiteToSpend to set up a verified destination.</p>}
            <h2 className="text-2xl font-semibold">Your reviews and results</h2>
            {!history.length && <p className="text-slate-600">Preview a change to see its full details here.</p>}
            {history.map(item => <Operation key={item.uuid} item={item} previewUrl={previewUrl} />)}
        </div>
    </AgentLayout>;
}
