import { useState } from 'react';
import { useForm } from '@inertiajs/react';
import { BUTTON, CHECKBOX, Errors, LINK, StudioDialog } from '@/Components/CreativeStudio/StudioControls';
import { ChannelIcon, FIELD, PRIMARY, colours } from './Controls';

const providers = [
    { key: 'meta', name: 'Meta', channels: ['facebook', 'instagram'] },
    { key: 'google', name: 'Google', channels: ['google_business_profile'] },
];

function eligible(target) {
    return target?.assigned && !target.bound && !target.connected;
}

function Channel({ channel, target }) {
    return <div className="flex min-w-0 items-start gap-2">
        <span className={'rounded-md border p-1.5 ' + colours[channel]}><ChannelIcon channel={channel}/></span>
        <div className="min-w-0 text-sm">
            <p className="font-semibold">{target.label}</p>
            {target.destination && <p className="break-words text-slate-700">{target.destination}</p>}
            <p className="mt-0.5 text-xs leading-5 text-slate-600">{target.connected ? 'Ready for review' : 'Drafts only'} · {target.agent}</p>
        </div>
    </div>;
}

export function PublishingSummary({ channels, manage }) {
    return <>
        <div className="flex items-center justify-between gap-2">
            <h2 className="font-semibold">Publishing access</h2>
            {manage && <button className={LINK} onClick={manage}>Manage access</button>}
        </div>
        {Object.entries(channels).map(([channel, target]) => <Channel key={channel} channel={channel} target={target} />)}
        {!manage && Object.values(channels).some(c => !c.connected) && <p className="border-t border-stone-200 pt-4 text-sm leading-6 text-slate-600">
            Ask SiteToSpend to verify a destination and activate the listed agent to enable publishing.
        </p>}
    </>;
}

function ChooseAccounts({ channels, publishing, submit }) {
    const { pending } = publishing;
    const [selected, setSelected] = useState({});
    const groups = Object.keys(channels).filter(channel => eligible(channels[channel])).map(channel => ({
        channel, options: pending.options.filter(option => option.channel === channel),
    })).filter(group => group.options.length);
    const choices = groups.flatMap(({ channel, options }) =>
        options.filter(option => option.id === selected[channel]).map(option => option.id));

    return <>
        {groups.length ? <p>Choose one account per channel. Skip any you want to leave disconnected. Connecting an account never publishes a post.</p> :
            <p>No eligible accounts were found. Check your access and the active agent for each channel, then sign in again.</p>}
        {groups.map(({ channel, options }) => <div key={channel} className="space-y-2">
            <Channel channel={channel} target={channels[channel]} />
            <select className={FIELD} aria-label={channels[channel].label + ' destination'} value={selected[channel] || ''}
                onChange={event => setSelected({ ...selected, [channel]: event.target.value })}>
                <option value="">Skip this channel</option>
                {options.map(option => <option key={option.id} value={option.id}>{option.label}</option>)}
            </select>
            {selected[channel] && <p className="break-words text-slate-700">{options.find(option => option.id === selected[channel])?.label}</p>}
        </div>)}
        <div className="flex flex-wrap justify-end gap-3">
            <button className={BUTTON} onClick={() => submit(publishing.cancelUrl, { id: pending.id })}>Cancel</button>
            <button className={PRIMARY} disabled={!choices.length}
                onClick={() => submit(publishing.selectUrl, { id: pending.id, choices })}>Connect selected accounts</button>
        </div>
    </>;
}

function ManageChannels({ channels, publishing, submit }) {
    const [selected, setSelected] = useState([]);
    const [businessPortfolio, setBusinessPortfolio] = useState(false);
    const [removing, setRemoving] = useState(null);
    if (removing && channels[removing]?.bound) {
        const target = channels[removing];
        return <>
            <Channel channel={removing} target={target}/>
            <p>Disconnecting {target.label} cancels pending reviews, queued posts and scheduled posts for this channel. Posts already in progress may still go live.</p>
            <p>Drafts and published posts stay in place. To remove the app’s permissions entirely, also revoke access in your provider’s settings.</p>
            <div className="flex flex-wrap justify-end gap-3">
                <button className={BUTTON} onClick={() => setRemoving(null)}>Keep connected</button>
                <button className={PRIMARY} onClick={() => submit(publishing.disconnectUrl, { channel: removing, revision: target.revision, confirm: true })}>Confirm disconnect</button>
            </div>
        </>;
    }

    return <>
        <p>Publishing needs more access than reporting. Sign in, then choose which accounts your agents can use. Each post still needs your approval.</p>
        {providers.map(provider => {
            const available = provider.channels.filter(key => channels[key]);
            if (!available.length) return null;
            const settings = publishing[provider.key];
            const meta = provider.key === 'meta';
            const canStart = settings?.ready && settings.url && available.some(key => eligible(channels[key]));
            const targets = available.filter(key => eligible(channels[key]) && (!meta || selected.includes(key)));
            return <section key={provider.key} className="space-y-3 rounded-xl border border-stone-200 p-4">
                <h3 className="font-semibold">{provider.name}</h3>
                {available.map(channel => {
                    const target = channels[channel];
                    return <div key={channel} className="space-y-2">
                        {meta && canStart && eligible(target) ?
                            <label className="flex cursor-pointer items-center gap-3">
                                <input type="checkbox" className={CHECKBOX} aria-label={target.label} checked={selected.includes(channel)}
                                    onChange={event => setSelected(event.target.checked ? [...selected, channel] : selected.filter(key => key !== channel))} />
                                <Channel channel={channel} target={target} />
                            </label> : <Channel channel={channel} target={target} />}
                        {!target.assigned && <p className="text-amber-900">Ask SiteToSpend to activate {target.agent} to publish here.</p>}
                        {target.bound && <button className={LINK} aria-label={'Disconnect ' + target.label} onClick={() => setRemoving(channel)}>Disconnect</button>}
                    </div>;
                })}
                {canStart ? <>
                    <p className="text-slate-600">{meta ?
                        'Choose one or both channels for a single sign-in. Meta can grant permission to manage posts. Instagram needs a professional account linked to a Facebook Page.' :
                        'Google grants permission to manage your Business Profiles. SiteToSpend uses it to verify the chosen location and publish approved updates.'}</p>
                    {meta && <div className="space-y-1">
                        <label className="flex cursor-pointer items-start gap-2 font-medium">
                            <input type="checkbox" className={CHECKBOX + ' mt-1 shrink-0'} checked={businessPortfolio}
                                aria-describedby="meta-portfolio-help" onChange={event => setBusinessPortfolio(event.target.checked)} />
                            Find Pages linked to a Meta business portfolio
                        </label>
                        <p id="meta-portfolio-help" className="text-sm text-slate-600">
                            This extra permission lets apps read and change business settings. SiteToSpend uses it only to find eligible Pages.
                            Select only your business and Page in Meta.
                        </p>
                    </div>}
                    <button className={BUTTON} disabled={!targets.length} onClick={() => submit(settings.url, {
                        channels: targets, ...(meta && businessPortfolio ? { business_portfolio: true } : {}),
                    })}>
                        Continue with {provider.name}
                    </button>
                </> : available.some(key => eligible(channels[key])) && <p className="text-amber-900">
                    Ask SiteToSpend to enable {provider.name} publishing. You can keep saving drafts.
                </p>}
            </section>;
        })}
    </>;
}

export default function PublishingAccess({ channels, publishing, error, close }) {
    const form = useForm({});
    const { pending } = publishing;
    function submit(url, data) {
        if (form.processing) return;
        form.transform(() => data);
        form.post(url, { preserveScroll: true, onSuccess: close });
    }
    return <StudioDialog title={pending ? 'Choose publishing accounts' : 'Publishing access'} busy={form.processing}
        close={pending ? () => submit(publishing.cancelUrl, { id: pending.id }) : close}>
        <fieldset className="min-w-0 space-y-4 text-sm leading-6" disabled={form.processing}>
            {error && <p role="alert" className="rounded-xl bg-red-50 p-3 text-red-900">{error}</p>}
            <Errors errors={form.errors} />
            {pending ? <ChooseAccounts channels={channels} publishing={publishing} submit={submit} /> :
                <ManageChannels channels={channels} publishing={publishing} submit={submit} />}
        </fieldset>
    </StudioDialog>;
}
