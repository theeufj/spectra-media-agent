import { useState } from 'react';
import { Link, router, useForm } from '@inertiajs/react';
import { BUTTON, CHECKBOX, Errors, LINK, StudioDialog, TEXTAREA } from '@/Components/CreativeStudio/StudioControls';
import { ChannelIcon, FIELD, limits, PRIMARY, colours } from './Controls';

function PhotoPicker({ value, onChange, assets, studioUrl }) {
    const [refreshing, setRefreshing] = useState(false);
    function refresh() {
        setRefreshing(true);
        router.reload({ only: ['assets'], onFinish: () => setRefreshing(false) });
    }
    return <fieldset className="space-y-2">
        <div className="flex items-center justify-between gap-3">
            <span className="font-semibold">Approved image</span>
            {studioUrl && <Link className={LINK} href={studioUrl} target="_blank" rel="noopener">Open Creative Studio ↗</Link>}
        </div>
        {assets.length > 0 ? <div className="flex gap-2 overflow-x-auto p-1">
            {assets.map(asset => <button type="button" key={asset.uuid} aria-label={asset.title} aria-pressed={asset.uuid === value}
                className={'h-20 w-20 shrink-0 overflow-hidden rounded-lg ' + (value === asset.uuid ? 'ring-2 ring-brand-dark ring-offset-2' : 'border border-stone-200')}
                onClick={() => onChange(value === asset.uuid ? '' : asset.uuid)}>
                <img src={asset.thumbnailUrl} alt="" loading="lazy" className="h-full w-full object-cover" />
            </button>)}
        </div> : <p className="text-sm leading-6 text-slate-600">{studioUrl ? 'Approve a photo in Creative Studio, then refresh images here.' :
            'An Ad Creative Producer with Creative Studio access is needed to add images.'}</p>}
        {studioUrl && <button type="button" className={LINK} onClick={refresh} disabled={refreshing}>
            {refreshing ? 'Refreshing…' : 'Refresh images'}
        </button>}
        {value && !assets.some(asset => asset.uuid === value) && <p role="alert" className="text-sm text-amber-900">This image is no longer available. Remove it or choose another.</p>}
        {value && <button type="button" className={LINK} onClick={() => onChange('')}>Remove image</button>}
    </fieldset>;
}

export default function PostComposer({ post, duplicate, day, defaults, initialCaption, channels, assets, studioUrl, copy, timezone, indexUrl, close, saved }) {
    const editing = post && !duplicate;
    const initial = post?.channel || defaults;
    const [targets, setSelected] = useState(initial ? [initial] : []);
    const selected = targets.filter(key => channels[key]);
    const [caption, setCaption] = useState(post?.input.message || initialCaption || '');
    const [variants, setVariants] = useState({});
    const [custom, setCustom] = useState(false);
    const [asset, setAsset] = useState(post?.input.asset_uuid || '');
    const [link, setLink] = useState(post?.input.cta_url || '');
    const [schedule, setSchedule] = useState(editing ? post.schedule || '' : day ? day + 'T09:00' : '');
    const [timed, setTimed] = useState(!!schedule);
    const form = useForm({});
    const choices = [...(copy?.headlines || []), ...(copy?.descriptions || [])];
    const perChannel = custom && selected.length > 0;
    const length = Math.min(...selected.map(key => limits[key]), 2200);
    const toggle = key => {
        form.clearErrors();
        setSelected(selected.includes(key) ? selected.filter(c => c !== key) : [...selected, key]);
    };
    const submit = e => {
        e.preventDefault();
        if (form.processing || !selected.length) return;
        const posts = selected.map(channel => ({
            channel, message: (perChannel ? variants[channel] ?? caption : caption).trim(),
            ...(asset ? { asset_uuid: asset } : {}),
            ...(channel === 'google_business_profile' && link ? { cta_url: link.trim() } : {}),
        }));
        form.transform(() => ({ posts, schedule: timed ? schedule : null, ...(editing ? {revision: post.revision} : {}) }));
        form.submit(editing ? 'put' : 'post', editing ? post.url : indexUrl, { onSuccess: saved });
    };
    return <StudioDialog title={editing ? 'Edit draft' : 'New post'} close={close} busy={form.processing}>
        <form className="space-y-5" onSubmit={submit}>
            <fieldset disabled={form.processing} className="space-y-5">
                <div className="space-y-2">
                    <p className="font-semibold">{editing ? 'Channel' : 'Choose channels'}</p>
                    <div className="flex flex-wrap gap-2">
                        {Object.entries(channels).map(([key, item]) => <button key={key} type="button" aria-pressed={selected.includes(key)}
                            className={BUTTON + (selected.includes(key) ? ' ring-2 ring-current ring-inset ' + colours[key] : '')}
                            onClick={() => editing ? setSelected([key]) : toggle(key)}>
                            <ChannelIcon channel={key} />{item.label}{selected.includes(key) && <span aria-hidden>✓</span>}
                        </button>)}
                    </div>
                    {selected.some(key => !channels[key].connected) && <p className="text-sm text-amber-900">You can save drafts for disconnected channels. Connect them before review.</p>}
                </div>
                <div className="space-y-3">
                    <label className="block font-semibold">{perChannel ? 'Shared starting copy' : 'Caption'}
                        <textarea rows={4} required={!perChannel} className={TEXTAREA} value={caption} onChange={e => setCaption(e.target.value)}
                            placeholder="What would you like to share?" />
                    </label>
                    <div className="flex items-center justify-between gap-2 text-sm">
                        {choices.length > 0 && <select aria-label="Insert Creative Studio copy" className={FIELD + ' max-w-[65%]'} value=""
                            onChange={e => setCaption([caption, e.target.value].filter(Boolean).join('\n'))}>
                            <option value="" disabled>Insert studio copy</option>
                            {choices.map((value, i) => <option key={i} value={value}>{value}</option>)}
                        </select>}
                        {!perChannel && <span className={Array.from(caption).length > length ? 'text-red-700' : 'text-slate-500'}>{Array.from(caption).length} / {length}</span>}
                    </div>
                    {(custom || selected.length > 1) && <label className="flex items-center gap-2 text-sm font-medium">
                        <input type="checkbox" className={CHECKBOX} checked={custom} onChange={e => setCustom(e.target.checked)} />Tailor each caption
                    </label>}
                    {perChannel && selected.map(key => <label key={key} className="block text-sm font-semibold">{channels[key].label} caption
                        <textarea className={TEXTAREA} required rows={3} value={variants[key] ?? caption}
                            onChange={e => setVariants({...variants, [key]: e.target.value})} />
                    </label>)}
                    {selected.includes('google_business_profile') && <label className="block space-y-2 text-sm font-medium">
                        <span>Google Learn more link (optional)</span>
                        <input type="url" className={FIELD} value={link} onChange={e=>setLink(e.target.value)} placeholder="https://your-business.com/offer" />
                    </label>}
                </div>
                <PhotoPicker value={asset} onChange={setAsset} assets={assets} studioUrl={studioUrl} />
                {selected.includes('instagram') && !asset && <p className="text-sm text-amber-900">Instagram needs a photo before you can submit the post for approval.</p>}
                <div className="space-y-3 rounded-xl bg-stone-50 p-4">
                    <label className="flex items-center gap-2 font-semibold">
                        <input className={CHECKBOX} checked={timed} type="checkbox" onChange={e => setTimed(e.target.checked)} />Plan a publication time
                    </label>
                    {timed ? <label className="block space-y-2 text-sm">
                        <span>Publish on · {timezone}</span>
                        <input type="datetime-local" className={FIELD} required value={schedule} onChange={e=>setSchedule(e.target.value)} />
                    </label> : <p className="text-sm text-slate-600">A post without a time will publish as soon as you approve it.</p>}
                </div>
            </fieldset>
            <Errors errors={form.errors} />
            <p className="text-sm leading-6 text-slate-600">Each channel gets a separate draft. Saving never publishes a post.</p>
            <div className="sticky bottom-0 flex justify-end gap-3 border-t border-stone-100 bg-white py-3">
                <button type="button" className={BUTTON} disabled={form.processing} onClick={close}>Cancel</button>
                <button className={PRIMARY} disabled={form.processing || !selected.length}>{selected.length > 1 ? 'Save ' + selected.length + ' drafts' : 'Save draft'}</button>
            </div>
        </form>
    </StudioDialog>;
}
