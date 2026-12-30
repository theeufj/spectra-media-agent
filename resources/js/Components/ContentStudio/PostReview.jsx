import ActionRecovery from '@/Components/Agents/ActionRecovery';
import { useState } from 'react';
import { useForm } from '@inertiajs/react';
import { BUTTON, CHECKBOX, Errors, LINK, StudioDialog } from '@/Components/CreativeStudio/StudioControls';
import { ChannelIcon, PRIMARY, Status, dayLabel } from './Controls';

export default function PostReview({ post, channels, assets, timezone, close, saved, edit, manage }) {
    const { status, input, execution, schedule, channel } = post;
    const target = channels[channel];
    const image = assets.find(asset => asset.uuid === input.asset_uuid);
    const imageUrl = post.reviewImageUrl || image?.imageUrl;
    const [loaded, setLoaded] = useState(null);
    const [failed, setFailed] = useState(null);
    const unavailable = (channel === 'instagram' || !!input.asset_uuid) && (!image || !imageUrl || failed === imageUrl);
    const awaitingPhoto = !!image && loaded !== imageUrl;
    const [confirm, setConfirm] = useState(false);
    const [removing, setRemoving] = useState(false);
    const form = useForm({});
    const submit = action => {
        if (form.processing || (action === 'approve' && (!confirm || unavailable || awaitingPhoto))) return;
        const decision = action === 'approve' || action === 'cancel';
        form.transform(() => decision ? {
            execution_uuid: execution.uuid, decision: action, confirm: action === 'approve' && confirm,
        } : { revision: post.revision });
        form.submit(action === 'delete' ? 'delete' : 'post',
            decision ? post.decideUrl : action === 'delete' ? post.url : post.previewUrl, {
                onSuccess: action === 'delete' ? close : saved,
            });
    };
    const performance = decision => {
        form.transform(() => ({ decision }));
        form.post(post.performanceUrl, { onSuccess: saved });
    };
    return <StudioDialog title={status === 'review' ? 'Review publication' : target.label + ' post'} close={close} busy={form.processing}>
        <div className="flex items-center justify-between gap-3">
            <span className="inline-flex items-center gap-2 font-semibold"><ChannelIcon channel={channel} />{target.label}</span>
            <Status status={status} />
        </div>
        {image && imageUrl && <img key={imageUrl} className="max-h-80 w-full rounded-lg bg-stone-50 object-contain"
            alt={image.title} src={imageUrl} onLoad={() => setLoaded(imageUrl)} onError={() => setFailed(imageUrl)} />}
        {unavailable && ['draft','review'].includes(status) && <p className="text-sm text-amber-900">Choose an available, approved Creative Studio image before publishing.</p>}
        {status === 'review' ? <dl className="divide-y divide-stone-200 rounded-xl border border-stone-200 px-4">
            {Object.entries(execution.preview).map(([key,value]) => <div key={key} className="py-3">
                <dt className="text-sm font-semibold text-slate-600">{key}</dt>
                <dd dir="auto" className="mt-1 whitespace-pre-wrap break-words">{value}</dd>
            </div>)}
        </dl> : <div className="space-y-3">
            <p className="whitespace-pre-wrap break-words">{input.message}</p>
            {input.cta_url && <p className="break-all text-sm text-slate-600">Learn more · {input.cta_url}</p>}
            <p className="text-sm font-medium text-slate-600">{schedule ? dayLabel(post.day, {dateStyle:'long'}) + ' · ' + schedule.slice(11) + ' · ' + timezone :
                status === 'draft' ? 'No time selected. Publishes on approval.' : 'No scheduled time'}</p>
        </div>}
        {execution?.receipt && <div className="rounded-xl bg-stone-50 p-4 text-sm leading-6">
            <p>{execution.receipt.summary}</p><p className="text-slate-600">{execution.receipt.reference}</p>
        </div>}
        <ActionRecovery execution={execution} status={status} />
        <Errors errors={form.errors} />
        <fieldset className="space-y-4" disabled={form.processing}>
            {status === 'succeeded' && post.performanceUrl && <section className="space-y-3 rounded-xl border border-stone-200 p-4 text-sm leading-6">
                <h3 className="font-semibold">Post performance</h3>
                {post.engagement && <p>{post.engagement.count} {post.engagement.metric} · checked {new Date(post.engagement.checked).toLocaleString('en-AU', {
                    timeZone: timezone, dateStyle: 'medium', timeStyle: 'short',
                })} · {timezone}</p>}
                {post.canReadPerformance && <p>Read this post’s {channel === 'instagram' ? 'like' : 'reaction'} count once from Meta. Social Media Manager can use it in future plans for up to 30 days. Connected AI apps with report access can see the count.</p>}
                <div className="flex flex-wrap items-center gap-3">
                    {post.canReadPerformance && <button type="button" className={BUTTON} onClick={() => performance('share')}>
                        {post.engagement ? 'Refresh shared count' : 'Read and share count'}
                    </button>}
                    {post.engagement && <button type="button" className={LINK} onClick={() => performance('remove')}>Remove from future plans</button>}
                </div>
            </section>}
            {status === 'draft' && <>
                {!target.connected && <p className="text-sm leading-6 text-amber-900">{manage ? <>
                    Check publishing access for {target.label} before review. <button className={LINK} onClick={manage}>Manage access</button>
                </> : <>Ask SiteToSpend to verify this destination and activate {target.agent} before review.</>}</p>}
                <div className="flex flex-wrap gap-3">
                    <button className={PRIMARY} disabled={unavailable || !target.connected} onClick={() => submit('preview')}>Preview for approval</button>
                    <button className={BUTTON} onClick={() => edit(false)}>Edit draft</button>
                    <button className={LINK} onClick={() => setRemoving(true)}>Delete draft</button>
                </div>
                {removing && <div className="space-y-2 rounded-xl bg-red-50 p-4">
                    <p>Delete this draft permanently?</p>
                    <button className={BUTTON} onClick={() => setRemoving(false)}>Keep draft</button>
                    <button className="ml-4 text-sm font-semibold text-red-800" onClick={() => submit('delete')}>Delete permanently</button>
                </div>}
            </>}
            {status === 'review' && <div className="space-y-3 rounded-xl bg-amber-50 p-4 text-sm leading-6">
                <p>Approve before {new Date(execution.expires_at).toLocaleString('en-AU', {timeZone: timezone, dateStyle: 'medium', timeStyle: 'short'})} · {timezone}.</p>
                <label className="flex cursor-pointer gap-3 font-semibold"><input className={CHECKBOX + ' mt-1 shrink-0'} type="checkbox"
                    checked={confirm} onChange={e=>setConfirm(e.target.checked)} />I approve this exact post, destination and publication time.</label>
            </div>}
            {['blocked','expired'].includes(status) && <p className="text-sm text-amber-900">This post did not publish. Check the destination, approved image and time before creating another draft.</p>}
            {status === 'unconfirmed' && !execution?.recovery && <p className="text-sm text-amber-900">This may already be live. Check the provider with SiteToSpend before posting again.</p>}
            {status === 'scheduled' && <p className="text-sm text-slate-600">Publication starts at the approved time. Cancel before the worker starts to prevent it.</p>}
            <div className="flex flex-wrap gap-3">
                {status === 'review' && <button className={PRIMARY} disabled={!target.connected || unavailable || awaitingPhoto || !confirm}
                    onClick={() => submit('approve')}>{schedule ? 'Approve and schedule' : 'Approve and publish now'}</button>}
                {['review','scheduled','queued'].includes(status) && <button className={BUTTON} onClick={() => submit('cancel')}>
                    {status === 'review' ? 'Cancel review' : 'Cancel publication'}
                </button>}
                {!['unconfirmed','running','queued','review'].includes(status) && <button className={LINK} onClick={() => edit(true)}>Copy to new draft</button>}
            </div>
        </fieldset>
    </StudioDialog>;
}
