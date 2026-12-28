import { useRef, useState } from 'react';
import { Head, Link, useForm, usePage, usePoll } from '@inertiajs/react';
import {
    ArrowLeftIcon, ArrowUpTrayIcon, BookOpenIcon, CalendarDaysIcon, ChatBubbleLeftRightIcon, DocumentTextIcon, SparklesIcon, XMarkIcon,
} from '@heroicons/react/24/outline';
import AgentLayout from '@/Layouts/AgentLayout';
import { Field, SUBMIT } from '@/Components/Forms';
import { BrandDialog, CopyDialog, ExportDialog, UploadDialog } from '@/Components/CreativeStudio/StudioDialogs';
import { BUTTON, CHECKBOX, Errors, FormatPicker, LINK, NOTICE, TEXTAREA } from '@/Components/CreativeStudio/StudioControls';
import { Canvas, Library } from '@/Components/CreativeStudio/StudioGallery';
import KnowledgeSources from '@/Components/Agents/KnowledgeSources';

const busy = (item) => ['queued', 'running'].includes(item.status);

function StudioUpdates() {
    usePoll(4000, { only: ['assets', 'quota', 'copy'] });
    return null;
}

function Composer({ form, submit, reference, formats, brand, modelLabel, quota, running, upload, promptRef, reset, suggest, suggested }) {
    const { data, setData, processing, errors } = form;
    const exhausted = quota.remaining < data.count;
    const waiting = running + data.count > 3;
    return <form className="min-w-0 space-y-5 p-5 sm:p-6" onSubmit={submit}>
        <div className="flex flex-wrap items-center justify-between gap-2">
            <h2 className="text-lg font-semibold tracking-tight">{reference ? 'Edit image' : 'Create image'}</h2>
            <span className="inline-flex items-center gap-1.5 rounded-full bg-orange-50 px-2.5 py-1 text-xs font-semibold text-brand-darker">
                <SparklesIcon className="h-4 w-4" />{modelLabel}
            </span>
        </div>
        <div>
            <div className="flex flex-wrap items-center justify-between gap-1">
                <label className="text-sm font-medium text-slate-800" htmlFor="image-prompt">{reference ? 'Edit instructions' : 'Image prompt'}</label>
                {!data.prompt && !reference && <button type="button" className={LINK} onClick={suggest}>{suggested ? 'Use ad concept' : 'Try an example'}</button>}
            </div>
            <textarea id="image-prompt" ref={promptRef} required className={TEXTAREA} rows={4} minLength={5} maxLength={2500}
                value={data.prompt} onChange={(event) => setData('prompt', event.target.value)}
                placeholder={reference ? 'What should change? Describe the details to keep.' : 'Describe your subject, setting, lighting and where you want space for copy.'} />
            {data.prompt.length > 2000 && <p className="mt-1 text-right text-xs text-slate-600">{data.prompt.length} / 2500</p>}
        </div>
        {reference ? <div className="flex items-center gap-3 rounded-xl bg-stone-50 p-3">
            <img className="h-12 w-12 rounded-lg object-cover" src={reference.thumbnailUrl || reference.imageUrl} alt="" />
            <div className="min-w-0 flex-1 text-sm">
                <p className="truncate font-semibold">{reference.title}</p>
                <p className="text-xs text-slate-600">Your original stays in the library.</p>
            </div>
            <button type="button" aria-label="Remove reference" className="p-2" onClick={() => setData('parent_uuid', null)}><XMarkIcon className="h-4 w-4" /></button>
        </div> : <button type="button" className={BUTTON + ' w-full border-dashed'} onClick={upload}>
            <ArrowUpTrayIcon className="h-4 w-4" />Upload a reference
        </button>}
        <div className="flex flex-wrap items-end gap-3">
            <FormatPicker formats={formats} value={data.format} change={(format) => setData('format', format)} />
            <fieldset>
                <legend className="mb-1.5 text-sm font-medium text-slate-800">Versions</legend>
                <div className="flex h-11 items-center rounded-lg border border-stone-300 bg-stone-50 p-1">
                    {[1, 2, 3].map((count) => <button key={count} type="button" aria-pressed={data.count === count}
                        onClick={() => setData('count', count)} className="h-full w-8 rounded-md text-sm font-semibold text-slate-600 hover:bg-white aria-pressed:bg-slate-900 aria-pressed:text-white">
                        {count}
                    </button>)}
                </div>
            </fieldset>
        </div>
        <Field id="image-title" label="Image name (optional)" value={data.title} maxLength={100} onChange={(event) => setData('title', event.target.value)} />
        {brand.logoUrl && <label className="flex items-center gap-2 text-sm font-medium text-slate-700">
            <input type="checkbox" className={CHECKBOX} checked={data.use_logo} onChange={(event) => setData('use_logo', event.target.checked)} />
            Include brand logo
            <img className="ml-auto h-7 w-14 object-contain" src={brand.logoUrl} alt="" />
        </label>}
        <div className="space-y-3">
            <Errors errors={errors} />
            {exhausted ? <p role="alert" className="text-sm text-amber-900">{quota.remaining ? 'Select fewer versions to stay within your monthly limit.' : 'This workspace has used all its attempts this month.'}</p>
                : waiting && <p role="status" className="text-sm text-amber-900">Up to three images can run at once. Wait for a version to finish or select fewer versions.</p>}
            <button className={SUBMIT + ' gap-2'} disabled={processing || exhausted || waiting || data.prompt.trim().length < 5 || (!!data.parent_uuid && !reference)}>
                <SparklesIcon className="h-5 w-5" />
                {processing ? 'Submitting…' : data.count > 1 ? 'Generate ' + data.count + ' versions' : reference ? 'Generate edit' : 'Generate image'}
            </button>
            <div className="flex items-center justify-between gap-2">
                <span className="text-xs font-medium tabular-nums text-slate-600">{quota.remaining} of {quota.limit} attempts left this month</span>
                {(reference || data.prompt) && <button type="button" disabled={processing} className={LINK} onClick={reset}>Start over</button>}
            </div>
            <p className="text-xs leading-5 text-slate-600">{NOTICE} Images may use shared notes and document excerpts. We exclude structured rates.</p>
        </div>
    </form>;
}

export default function CreativeStudio({ business, article, workspaceUrl, knowledgeUrl, contentUrl, brand, suggestions, formats, assets, quota, copy, urls, modelLabel }) {
    const { flash = {}, errors = {} } = usePage().props;
    const [dialog, setDialog] = useState(null);
    const [selectedId, setSelected] = useState(assets[0]?.uuid);
    const selected = assets.find((asset) => asset.uuid === selectedId) || assets[0];
    const close = () => setDialog(null);
    const promptRef = useRef(null);
    const canvasRef = useRef(null);
    const initial = { prompt: '', title: '', format: 'square', count: 1, parent_uuid: null, use_logo: false };
    const form = useForm(initial);
    const reference = assets.find((asset) => asset.uuid === form.data.parent_uuid && asset.status === 'ready');
    const running = assets.filter(busy).length;
    const direction = copy.directions[0];
    const focusPrompt = () => {
        close();
        requestAnimationFrame(() => promptRef.current?.focus());
    };
    const select = (asset) => {
        setSelected(asset?.uuid);
        requestAnimationFrame(() => canvasRef.current?.scrollIntoView?.({ block: 'nearest' }));
    };
    const submit = (event) => {
        event.preventDefault();
        form.post(urls.generate, { preserveScroll: true, onSuccess: ({ props }) => select(props.assets[0]) });
    };
    const edit = (asset, uploaded = false) => {
        setSelected(asset.uuid);
        form.clearErrors();
        form.setData({
            ...initial, parent_uuid: asset.uuid, prompt: uploaded ? form.data.prompt : '',
            format: !uploaded && formats[asset.format] ? asset.format : form.data.format,
        });
        focusPrompt();
    };
    const reuse = (asset) => {
        form.clearErrors();
        form.setData({ ...initial, prompt: asset.prompt, title: asset.title, format: asset.format, parent_uuid: asset.parentUuid });
        focusPrompt();
    };
    const applyDirection = (prompt) => {
        form.setData('prompt', prompt);
        focusPrompt();
    };
    const suggest = () => applyDirection(direction || 'Create a campaign image for ' + brand.name + '. Use warm morning light, a single focal point and subtle brand colours. Leave the upper third clear for a headline.');

    return <AgentLayout businessUuid={business.uuid}>
        <Head title={'Creative Studio · ' + business.name} />
        {(running > 0 || busy(copy)) && <StudioUpdates />}
        <div className="-my-5 min-w-0 sm:-my-10">
            <header className="mb-6 flex flex-wrap items-end justify-between gap-4">
                <div className="min-w-0">
                    <Link href={workspaceUrl} className={LINK + ' inline-flex max-w-full items-center gap-2'}>
                        <ArrowLeftIcon className="h-4 w-4 shrink-0" /><span className="truncate">{business.name}</span>
                    </Link>
                    <h1 className="mt-2 text-3xl font-semibold tracking-tight sm:text-4xl">Creative Studio</h1>
                </div>
                <div className="flex flex-wrap gap-2">
                    {urls.reviews && <Link className={BUTTON} href={urls.reviews}><ChatBubbleLeftRightIcon className="h-4 w-4" />Creative Review</Link>}
                    {contentUrl && <Link className={BUTTON} href={contentUrl}><CalendarDaysIcon className="h-4 w-4" />Content Studio</Link>}
                    {knowledgeUrl && <Link className={BUTTON} href={knowledgeUrl}><BookOpenIcon className="h-4 w-4" />Business Knowledge</Link>}
                    <button className={BUTTON} onClick={() => setDialog('brand')}>
                        <span className="h-4 w-4 rounded-full border border-black/10" style={{ backgroundColor: brand.colour }} />Brand kit
                    </button>
                    <button className={BUTTON} onClick={() => setDialog('copy')}>
                        <DocumentTextIcon className="h-4 w-4" />Ad copy
                        {busy(copy) && <span className="text-xs text-brand-darker">Drafting…</span>}
                    </button>
                </div>
            </header>
            {article && <aside className="mb-4 space-y-2 rounded-xl border border-stone-200 bg-white p-4 text-sm">
                <h2 className="font-semibold">Image brief from Content Marketing Manager</h2>
                {article.prompt ? <>
                    <p className="leading-6 text-slate-700">{article.prompt}</p>
                    {!reference && !form.data.prompt && <button type="button" className={LINK} onClick={() => applyDirection(article.prompt)}>Use image brief</button>}
                </> : <p role="status">This brief is unavailable. Check the latest article report and source access.</p>}
            </aside>}
            {flash.success && <p role="status" className="mb-4 rounded-lg bg-emerald-50 p-3 text-sm text-emerald-900">{flash.success}</p>}
            {errors.studio && !dialog && !form.errors.studio && <p role="alert" className="mb-4 rounded-lg bg-red-50 p-3 text-sm text-red-900">{errors.studio}</p>}
            <div className="grid min-w-0 divide-y divide-stone-200 overflow-hidden rounded-2xl border border-stone-200 bg-white shadow-sm md:grid-cols-[22rem_minmax(0,1fr)] md:divide-x md:divide-y-0 lg:grid-cols-[25rem_minmax(0,1fr)]">
                <Composer form={form} submit={submit} reference={reference} formats={formats} brand={brand} modelLabel={modelLabel} quota={quota}
                    running={running} upload={() => setDialog('upload')} promptRef={promptRef} reset={() => { form.clearErrors(); form.setData(initial); }}
                    suggest={suggest} suggested={direction} />
                <div ref={canvasRef} className="grid min-w-0 grid-rows-[1fr_auto]">
                    <Canvas asset={selected} formats={formats} colour={brand.colour} onExample={suggest} onEdit={edit} onReuse={reuse} onExport={() => setDialog('export')} />
                    {selected?.status === 'ready' && urls.reviews && <div className="flex flex-wrap items-center justify-end gap-3 border-t border-stone-200 p-4">
                        {selected.caption && <p className="min-w-0 flex-1 basis-48 whitespace-pre-wrap break-words text-sm text-slate-700">{selected.caption}</p>}
                        <Link className={BUTTON} href={urls.reviews + '?asset=' + encodeURIComponent(selected.uuid)}>
                            <ChatBubbleLeftRightIcon className="h-4 w-4" />Share for review
                        </Link>
                    </div>}
                    {selected?.warning && <p role="status" className="rounded-lg bg-amber-50 p-3 text-sm text-amber-900">{selected.warning}</p>}
                    <KnowledgeSources label="Image sources" sources={selected?.sources} />
                </div>
            </div>
            <Library assets={assets} selected={selected} select={select} />
        </div>
        {dialog === 'upload' && <UploadDialog url={urls.upload} close={close} onUpload={(asset) => edit(asset, true)} />}
        {dialog === 'brand' && <BrandDialog brand={brand} urls={urls} website={business.website} suggestions={suggestions} close={close} onSave={(next) => {
            if (!next.logoUrl) form.setData('use_logo', false);
            close();
        }} />}
        {dialog === 'copy' && <CopyDialog copy={copy} url={urls.brief} close={close} applyDirection={applyDirection} />}
        {dialog === 'export' && selected && <ExportDialog asset={selected} formats={formats} headlines={copy.headlines} close={close} />}
    </AgentLayout>;
}
