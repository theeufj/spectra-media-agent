import { useState } from 'react';
import { router } from '@inertiajs/react';
import {
    ArrowDownTrayIcon, ArrowPathIcon, CheckCircleIcon, ClockIcon, ExclamationTriangleIcon, HeartIcon, PencilSquareIcon, SparklesIcon,
} from '@heroicons/react/24/outline';
import { BUTTON, LINK } from './StudioControls';

const stamp = (asset) => new Date(asset.createdAt).toLocaleString(undefined, { dateStyle: 'medium', timeStyle: 'short' });
const kinds = { generate: 'Generated', edit: 'Edit', upload: 'Upload' };

function EmptyCanvas({ colour, onExample }) {
    return <div className="max-w-sm px-3 text-center">
        <svg className="mx-auto mb-4 w-52 sm:w-64" viewBox="0 0 248 162" aria-hidden="true">
            <g transform="rotate(-14 105 92)">
                <rect x="32" y="23" width="110" height="111" rx="9" fill="#fff" stroke="#ddd6cb" />
                <rect x="39" y="30" width="96" height="97" rx="5" fill={colour} />
                <circle cx="69" cy="64" r="20" fill="#ffdd94" />
            </g>
            <g transform="rotate(9 129 78)">
                <rect x="74" y="17" width="133" height="128" rx="10" fill="#d6cbb9" opacity=".45" />
                <rect x="74" y="13" width="133" height="128" rx="10" fill="white" stroke="#ddd6cb" />
                <rect x="81" y="20" width="119" height="114" rx="6" fill="#ffe5bc" />
                <circle cx="145" cy="69" r="34" fill="#ff6438" />
                <path d="M81 93 111 70Q118 65 126 72L166 107H81Z" fill="#dc8a62" />
                <path d="M81 102Q115 111 153 83T200 65V128Q200 134 194 134H87Q81 134 81 128Z" fill={colour} />
                <path d="M81 123Q122 96 164 111T200 115V128Q200 134 194 134H87Q81 134 81 128Z" fill="#162435" />
                <path d="M94 43H114M103 49H126M166 54H187" stroke="white" strokeWidth="3" strokeLinecap="round" />
            </g>
            <path d="M215 4Q216 24 234 25Q216 27 215 46Q212 27 195 25Q212 24 215 4M36 107Q39 123 53 124Q38 125 36 141Q35 126 20 124Q35 122 36 107" fill="#ff5a17" />
        </svg>
        <h2 className="text-xl font-semibold tracking-tight">Your canvas is ready</h2>
        <p className="mx-auto mt-2 max-w-64 text-sm leading-6 text-slate-600">Describe an idea or upload a photo to create your first image.</p>
        <button className={BUTTON + ' mt-5'} onClick={onExample}><SparklesIcon className="h-4 w-4" />Try a sample prompt</button>
    </div>;
}

function Review({ asset }) {
    const [saving, setSaving] = useState(false);
    const toggle = (field) => {
        setSaving(true);
        router.post(asset.reviewUrl, { [field]: !asset[field] }, { preserveScroll: true, onFinish: () => setSaving(false) });
    };
    return <div className="flex gap-2">
        <button className={BUTTON + ' aria-pressed:text-rose-700'} aria-label="Favourite" aria-pressed={asset.favourite} disabled={saving} onClick={() => toggle('favourite')}>
            <HeartIcon className={'h-5 w-5 ' + (asset.favourite ? 'fill-current' : '')} />
        </button>
        <button className={BUTTON + ' aria-pressed:border-emerald-300 aria-pressed:text-emerald-800'} aria-pressed={asset.approved} disabled={saving} onClick={() => toggle('approved')}>
            <CheckCircleIcon className="h-5 w-5" />{asset.approved ? 'Approved' : 'Approve'}
        </button>
    </div>;
}

export function Canvas({ asset, formats, colour, onExample, onEdit, onReuse, onExport }) {
    const ready = asset?.status === 'ready';
    const failed = asset?.status === 'failed';
    const format = formats[asset?.format];
    return <div className="flex min-w-0 flex-col bg-stone-50">
        <div className="flex min-h-16 flex-wrap items-center justify-between gap-3 px-5 py-3">
            <h2 className="min-w-0 flex-1 basis-36 truncate font-semibold">{asset?.title || 'Preview'}</h2>
            {ready && <Review asset={asset} />}
            <p className="w-full text-xs text-slate-600">{asset ? [kinds[asset.kind], format?.label, stamp(asset)].filter(Boolean).join(' · ') : 'Your designs stay in this workspace until you download them.'}</p>
        </div>
        <div aria-live="polite" className="relative flex min-h-[20rem] flex-1 items-center justify-center border-y border-stone-200 bg-[#f5f3ee] px-4 py-8"
            style={{ backgroundImage: 'radial-gradient(#dcd9d1 0.9px, transparent 0.9px)', backgroundSize: '16px 16px' }}>
            {!asset ? <EmptyCanvas colour={colour} onExample={onExample} />
                : ready ? <a href={asset.imageUrl} target="_blank" rel="noopener noreferrer" aria-label="Open full-size image" className="cursor-zoom-in">
                    <img src={asset.imageUrl} alt={asset.title} className="max-h-[min(55vh,31rem)] max-w-full rounded-sm shadow-lg" />
                </a> : failed ? <div className="max-w-xs text-center" role="alert">
                    <ExclamationTriangleIcon className="mx-auto mb-3 h-8 w-8 text-amber-700" />
                    <h3 className="font-semibold">Image couldn’t be created</h3>
                    <p className="mt-2 break-words text-sm leading-6 text-slate-700">{asset.error || 'Check your prompt and try again.'}</p>
                    <button className={BUTTON + ' mt-4'} onClick={() => onReuse(asset)}>Review prompt</button>
                </div> : <div className="max-w-xs text-center" role="status">
                    <ArrowPathIcon className="mx-auto mb-4 h-8 w-8 text-brand-dark motion-safe:animate-spin" />
                    <h3 className="text-lg font-semibold">{asset.status === 'queued' ? 'Image queued' : 'Creating your image…'}</h3>
                    <p className="mt-2 text-sm leading-6 text-slate-700">You can keep working. The finished image will appear in your library.</p>
                </div>}
        </div>
        {asset && <div className="space-y-3 p-5">
            {asset.prompt && <details className="text-sm">
                <summary className="cursor-pointer font-semibold text-slate-700">View prompt</summary>
                <p className="mt-2 whitespace-pre-wrap break-words leading-6 text-slate-600">{asset.prompt}</p>
                <button className={LINK + ' mt-1'} onClick={() => onReuse(asset)}>Reuse prompt</button>
            </details>}
            {ready && <div className="flex flex-wrap gap-2">
                <button className={BUTTON + ' flex-1 whitespace-nowrap'} onClick={() => onEdit(asset)}>
                    <PencilSquareIcon className="h-4 w-4" />Edit image
                </button>
                <button className="inline-flex min-h-10 flex-1 items-center justify-center gap-2 rounded-lg bg-slate-900 px-3 text-sm font-semibold text-white hover:bg-slate-800" onClick={onExport}>
                    <ArrowDownTrayIcon className="h-4 w-4" />Export
                </button>
            </div>}
            {ready && <p className="text-xs text-slate-600">Approval marks this image for your team. Nothing is published.</p>}
        </div>}
    </div>;
}

// Follow the selected edit back to its original, even when other work is interleaved.
function history(assets, asset) {
    const byId = new Map(assets.map((item) => [item.uuid, item]));
    const versions = [];
    while (asset && byId.delete(asset.uuid)) {
        versions.push(asset);
        asset = byId.get(asset.parentUuid);
    }
    return versions;
}

export function Library({ assets, selected, select }) {
    const [filter, setFilter] = useState('all');
    const [limit, setLimit] = useState(12);
    const versions = history(assets, selected);
    const visible = filter === 'history' ? versions : assets.filter((asset) => filter === 'all' || asset[filter]);

    return <section aria-label="Creative library" className="mt-8">
        <div className="mb-4 flex flex-wrap items-center justify-between gap-4">
            <h2 className="text-xl font-semibold tracking-tight">Creative library <span className="ml-1 text-sm font-medium text-slate-500">{assets.length}</span></h2>
            <div className="flex flex-wrap items-center gap-1">
                {Object.entries({ all: 'All', favourite: 'Favourites', approved: 'Approved', history: 'Version history' }).map(([key, label]) =>
                    <button key={key} className="rounded-lg px-2.5 py-2 text-sm font-medium text-slate-600 hover:bg-stone-100 aria-pressed:bg-slate-900 aria-pressed:text-white"
                        aria-pressed={filter === key} onClick={() => { setFilter(key); setLimit(12); }}>{label}</button>)}
            </div>
        </div>
        {visible.length === 0 && <p className="rounded-xl border border-dashed border-stone-300 p-6 text-center text-sm text-slate-600">
            {assets.length ? 'No images match this filter yet.' : 'Your uploads, images and edits will appear here.'}
        </p>}
        <div className="grid grid-cols-2 gap-4 sm:grid-cols-3 md:grid-cols-4 lg:grid-cols-5">
            {visible.slice(0, limit).map((asset) => <button key={asset.uuid} onClick={() => select(asset)} aria-pressed={selected?.uuid === asset.uuid}
                className="min-w-0 overflow-hidden rounded-xl border border-stone-200 bg-white text-left shadow-sm hover:shadow-md aria-pressed:ring-2 aria-pressed:ring-brand-dark aria-pressed:ring-offset-2">
                <span className="relative flex aspect-square items-center justify-center bg-stone-100">
                    {asset.status === 'ready' ? <img className="h-full w-full object-cover" src={asset.thumbnailUrl || asset.imageUrl} loading="lazy" alt="" />
                        : <span className="flex items-center gap-1.5 text-xs font-semibold capitalize text-slate-700">
                            {asset.status === 'failed' ? <ExclamationTriangleIcon className="h-4 w-4 text-amber-700" /> : <ClockIcon className="h-4 w-4" />}{asset.status}
                        </span>}
                    {asset.favourite && <HeartIcon className="absolute right-2 top-2 h-6 w-6 rounded-full bg-white fill-rose-600 p-1 text-rose-600" aria-hidden="false" aria-label="Favourite" />}
                    {asset.approved && <CheckCircleIcon className="absolute left-2 top-2 h-6 w-6 rounded-full bg-white p-0.5 text-emerald-700" aria-hidden="false" aria-label="Approved" />}
                </span>
                <span className="block truncate px-3 pt-2 text-sm font-semibold">{asset.title}</span>
                <span className="block truncate px-3 pb-3 pt-0.5 text-xs text-slate-600">{kinds[asset.kind]} · {stamp(asset)}</span>
            </button>)}
        </div>
        {visible.length > limit && <button className={BUTTON + ' mt-4'} onClick={() => setLimit(limit + 12)}>Show more images</button>}
    </section>;
}
