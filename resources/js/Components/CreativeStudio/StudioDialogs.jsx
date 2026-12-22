import { useState } from 'react';
import axios from 'axios';
import { useForm } from '@inertiajs/react';
import { ArrowDownTrayIcon, ArrowUpTrayIcon, SparklesIcon } from '@heroicons/react/24/outline';
import { Field, SUBMIT } from '@/Components/Forms';
import KnowledgeSources from '@/Components/Agents/KnowledgeSources';
import { BUTTON, CHECKBOX, Errors, FormatPicker, ImageField, LINK, NOTICE, StudioDialog, TEXTAREA } from './StudioControls';

export function UploadDialog({ url, close, onUpload }) {
    const { data, setData, errors, processing, post } = useForm({ image: null, title: '' });
    return <StudioDialog title="Upload a reference" close={close} busy={processing}>
        <p className="text-sm text-slate-600">Save a product shot or existing design in your library and use it as the starting point for a new image.</p>
        <form className="space-y-4" onSubmit={(event) => {
            event.preventDefault();
            post(url, { preserveScroll: true, onSuccess: ({ props }) => onUpload(props.assets.find((asset) => asset.kind === 'upload')) });
        }}>
            <ImageField label="Reference image" file={data.image} required change={(file) => setData('image', file)} />
            <Field id="upload-title" label="Image name (optional)" value={data.title} maxLength={100} onChange={(event) => setData('title', event.target.value)} />
            <Errors errors={errors} />
            <p className="text-xs leading-5 text-slate-600">{NOTICE}</p>
            <button className={SUBMIT + ' gap-2'} disabled={processing || !data.image || data.image.size > 10 * 1024 * 1024}>
                <ArrowUpTrayIcon className="h-4 w-4" />{processing ? 'Uploading…' : 'Upload and use'}
            </button>
        </form>
    </StudioDialog>;
}

export function BrandDialog({ brand, urls, website, suggestions, close, onSave }) {
    const { data, setData, errors, post, processing } = useForm({
        name: brand.name || '', colour: brand.colour, voice: brand.voice || '', logo: null, remove_logo: false,
    });
    const lookup = useForm({});
    const busy = processing || lookup.processing;
    return <StudioDialog title="Brand kit" close={close} busy={busy}>
        <p className="text-sm text-slate-600">Save your colours and direction for future images. Choose when to include your logo in the editor.</p>
        {website && <div className="space-y-3 rounded-xl bg-stone-50 p-4 text-sm">
            <p className="break-all text-slate-600">{website}</p>
            <button className={BUTTON} disabled={busy} onClick={() => lookup.post(urls.importBrand, { preserveScroll: true })}>
                <SparklesIcon className="h-4 w-4" />{lookup.processing ? 'Reading website…' : 'Suggest from website'}
            </button>
            <Errors errors={lookup.errors} />
            {suggestions && <div className="space-y-2 break-words border-t border-stone-200 pt-3">
                <p className="font-semibold">Website suggestions</p>
                <p>{suggestions.name} <span className="mx-1 inline-block h-3 w-3 rounded-full border" style={{ backgroundColor: suggestions.colour }} />{suggestions.colour}</p>
                <p className="whitespace-pre-wrap text-slate-700">{suggestions.voice}</p>
                <button className={LINK} disabled={busy} onClick={() => setData({
                    ...data, name: suggestions.name || data.name, colour: suggestions.colour || data.colour, voice: suggestions.voice || data.voice,
                })}>Apply suggestions to form</button>
            </div>}
        </div>}
        <form className="space-y-4" onSubmit={(event) => {
            event.preventDefault();
            post(urls.brand, { preserveScroll: true, onSuccess: ({ props }) => onSave(props.brand) });
        }}>
            <div className="grid gap-4 sm:grid-cols-[1fr_10rem]">
                <Field id="brand-name" label="Brand name" required maxLength={80} value={data.name} onChange={(event) => setData('name', event.target.value)} />
                <div className="relative">
                    <Field id="brand-colour" label="Primary colour" required pattern="#[0-9a-fA-F]{6}" maxLength={7} placeholder="#FF4D00"
                        className="pl-12" value={data.colour} onChange={(event) => setData('colour', event.target.value)} />
                    <input type="color" aria-label="Pick a colour" className="absolute bottom-1.5 left-2 h-8 w-8 cursor-pointer bg-white"
                        value={/^#[a-f\d]{6}$/i.test(data.colour) ? data.colour : '#000000'} onChange={(event) => setData('colour', event.target.value)} />
                </div>
            </div>
            <label className="block text-sm font-medium">Brand voice &amp; visual style
                <textarea className={TEXTAREA} value={data.voice} rows={4} maxLength={1500} placeholder="Warm, candid photography. Natural light, soft shadows and muted greens."
                    onChange={(event) => setData('voice', event.target.value)} />
            </label>
            {brand.logoUrl && <div className="flex items-center gap-3">
                <img src={brand.logoUrl} className="h-12 w-20 object-contain" alt="Saved logo" />
                {!data.logo && <label className="flex items-center gap-2 text-sm"><input type="checkbox" className={CHECKBOX} checked={data.remove_logo}
                    onChange={(event) => setData('remove_logo', event.target.checked)} />Remove logo</label>}
            </div>}
            <ImageField label={brand.logoUrl ? 'Replace logo' : 'Logo (optional)'} file={data.logo} change={(logo) => setData({ ...data, logo, remove_logo: false })} />
            <Errors errors={errors} />
            <p className="text-xs leading-5 text-slate-600">{NOTICE}</p>
            <button className={SUBMIT} disabled={busy || data.logo?.size > 10 * 1024 * 1024}>{processing ? 'Saving…' : 'Save brand kit'}</button>
        </form>
    </StudioDialog>;
}

export function ExportDialog({ asset, formats, headlines, close }) {
    const [format, setFormat] = useState(formats[asset.format] ? asset.format : 'square');
    const [overlay, setOverlay] = useState(false);
    const [headline, setHeadline] = useState(headlines.find((line) => line.length <= 30) || '');
    const [cta, setCta] = useState('Learn more');
    const [saving, setSaving] = useState(false);
    const [error, setError] = useState('');
    const valid = !overlay || (headline.trim() && cta.trim());
    const download = (size) => {
        const params = new URLSearchParams({ format: size, overlay: '0' });
        return asset.downloadUrl + (asset.downloadUrl.includes('?') ? '&' : '?') + params;
    };
    // The overlay endpoint returns binary data. Keep the user's text out of URLs and access logs.
    const downloadOverlay = async (size) => {
        setSaving(true);
        setError('');
        try {
            const { data } = await axios.post(asset.downloadUrl, {
                format: size, overlay: 1, headline: headline.trim(), cta: cta.trim(),
            }, { responseType: 'blob', headers: { Accept: 'application/json' } });
            if (!data.size || data.type.startsWith('text/') || data.type.includes('json')) throw new Error();
            const link = document.createElement('a');
            link.href = URL.createObjectURL(data);
            link.download = 'creative-' + asset.uuid + '-' + size + (size === 'pack' ? '.zip' : '.jpg');
            link.click();
            setTimeout(() => URL.revokeObjectURL(link.href), 30000);
        } catch (failure) {
            let message = 'Could not prepare the download. Please try again.';
            if (failure.response?.status === 422) {
                message = 'Check the headline and call to action, then try again.';
                try {
                    const body = JSON.parse(await failure.response.data.text());
                    message = Object.values(body.errors || {}).flat().join(' ') || message;
                } catch { /* Fall back to field guidance for a non-JSON error. */ }
            }
            setError(message);
        } finally {
            setSaving(false);
        }
    };

    return <StudioDialog title="Export creative" close={close} busy={saving}>
        <div className="flex items-center gap-4">
            <img className="h-16 w-16 rounded-lg object-cover" src={asset.thumbnailUrl || asset.imageUrl} alt="" />
            <div className="min-w-0">
                <p className="truncate font-semibold">{asset.title}</p>
                <a href={download('original')} download className={LINK}>Download original</a>
            </div>
        </div>
        <FormatPicker formats={formats} value={format} change={setFormat} label="JPG size" />
        <label className="flex items-center gap-2 text-sm font-semibold">
            <input type="checkbox" className={CHECKBOX} disabled={saving} checked={overlay} onChange={(event) => { setOverlay(event.target.checked); setError(''); }} />
            Add headline and call to action
        </label>
        {overlay && <div className="space-y-4 rounded-xl bg-stone-50 p-4">
            <Field id="headline" label="Headline" value={headline} maxLength={30} required list="saved-headlines"
                onChange={(event) => setHeadline(event.target.value)} hint={headline.length + ' / 30'} />
            <datalist id="saved-headlines">{headlines.filter((line) => line.length <= 30).map((line, index) => <option key={index} value={line} />)}</datalist>
            <Field id="cta" label="Call to action" value={cta} required maxLength={18} hint={cta.length + ' / 18'} onChange={(event) => setCta(event.target.value)} />
            {!valid && <p role="alert" className="text-sm text-red-800">Enter both lines of text to download with an overlay.</p>}
        </div>}
        {error && <p role="alert" className="text-sm text-red-800">{error}</p>}
        {saving && <p role="status" className="text-sm">Preparing download…</p>}
        <div className="flex flex-wrap gap-3">
            {[format, 'pack'].map((size) => {
                const pack = size === 'pack';
                const style = (pack ? BUTTON : SUBMIT) + ' flex-1 gap-2 whitespace-nowrap';
                const label = pack ? 'Download pack' : <><ArrowDownTrayIcon className="h-4 w-4" />Download JPG</>;
                return overlay
                    ? <button key={size} className={style} disabled={!valid || saving} onClick={() => downloadOverlay(size)}>{label}</button>
                    : <a key={size} className={style} download href={download(size)}>{label}</a>;
            })}
        </div>
        <p className="text-sm leading-5 text-slate-600">The pack includes the untouched original, all {Object.keys(formats).length} sizes and any saved ad copy. Check the crop and text before using your files.</p>
    </StudioDialog>;
}

export function CopyDialog({ copy, url, close, applyDirection }) {
    const { data, setData, errors, processing, post } = useForm({ brief: copy.brief || '' });
    const drafting = ['running', 'queued'].includes(copy.status);
    return <StudioDialog title="Ad copy" close={close} busy={processing}>
        {copy.warning && <p role="status" className="rounded-lg bg-amber-50 p-3 text-sm text-amber-900">{copy.warning}</p>}
        <KnowledgeSources label="Ad copy sources" sources={copy.sources} />
        {copy.metrics.length > 0 && <dl className="grid grid-cols-2 gap-3 rounded-xl bg-stone-50 p-4 sm:grid-cols-3">
            {copy.metrics.map(({ label, value }) => <div key={label} className="min-w-0 break-words">
                <dt className="text-xs text-slate-600">{label}</dt><dd className="font-semibold">{value}</dd>
            </div>)}
        </dl>}
        {[['Performance recommendations', copy.recommendations], ['Headlines', copy.headlines], ['Descriptions', copy.descriptions]].map(([label, lines]) =>
            lines.length > 0 && <section key={label}>
                <h3 className="font-semibold">{label}</h3>
                <ul className="mt-1 list-disc space-y-1 pl-5 text-sm leading-6 text-slate-700">
                    {lines.map((line, index) => <li className="break-words" key={index}>{line}</li>)}
                </ul>
            </section>)}
        {copy.directions.length > 0 && <section>
            <h3 className="font-semibold">Visual directions</h3>
            {copy.directions.map((direction, index) => <div key={index} className="mt-2 space-y-1 rounded-lg bg-stone-50 p-3">
                <p className="break-words text-sm leading-6">{direction}</p>
                <button className={LINK} disabled={processing} onClick={() => applyDirection(direction)}>Use as image prompt</button>
            </div>)}
        </section>}
        <form className="space-y-4" onSubmit={(event) => {
            event.preventDefault();
            post(url, { preserveScroll: true });
        }}>
            <label className="block font-semibold">Creative brief
                <textarea className={TEXTAREA + ' font-normal'} value={data.brief} required rows={5} minLength={5} maxLength={3000}
                    placeholder={'Spring collection\nDescribe the offer, audience and intended action.'} onChange={(event) => setData('brief', event.target.value)} />
            </label>
            <p className="text-sm text-slate-600">Start with the exact offer name on its own line. Your brief is the only source of claims and prices. If you share rates, include the currency code, amount with two decimals and any terms, or leave pricing out.</p>
            <p className="text-xs leading-5 text-slate-600">Sharing your brief gives the Ad Creative Producer access to draft copy. {NOTICE} AI providers may also receive relevant content from shared business knowledge.</p>
            {copy.error && <p role="alert" className="text-sm text-red-800">{copy.error}</p>}
            <Errors errors={errors} />
            <button className={SUBMIT} disabled={processing || drafting || data.brief.trim().length < 5}>
                {drafting ? 'Drafting ad copy…' : processing ? 'Sharing…' : 'Share brief and draft copy'}
            </button>
        </form>
    </StudioDialog>;
}
