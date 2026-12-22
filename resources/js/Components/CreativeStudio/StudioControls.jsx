import { DialogTitle } from '@headlessui/react';
import { XMarkIcon } from '@heroicons/react/24/outline';
import Modal from '@/Components/Modal';

export const BUTTON = 'inline-flex min-h-10 items-center justify-center gap-2 rounded-lg border border-stone-300 bg-white px-3 py-2 text-sm font-semibold text-slate-800 shadow-sm hover:bg-stone-50 disabled:opacity-50';
export const TEXTAREA = 'mt-2 block w-full rounded-xl border-stone-300 text-sm leading-6 shadow-sm placeholder:text-slate-500 focus:border-brand-dark focus:ring-brand-dark';
export const LINK = 'text-sm font-semibold text-brand-darker hover:underline disabled:opacity-50';
export const CHECKBOX = 'h-4 w-4 rounded border-stone-300 text-brand-dark focus:ring-brand-dark';
export const NOTICE = 'AI providers receive your prompts, brief, brand kit and selected images. Only use files you have permission to share.';

export function StudioDialog({ title, close, busy, children }) {
    return <Modal show onClose={close} closeable={!busy} maxWidth="xl">
        <div className="space-y-5 p-5 text-slate-950 sm:p-7">
            <div className="flex items-center justify-between gap-2">
                <DialogTitle className="text-2xl font-semibold tracking-tight">{title}</DialogTitle>
                <button type="button" className="rounded-full p-2 hover:bg-stone-100" aria-label="Close" disabled={busy} onClick={close}>
                    <XMarkIcon className="h-5 w-5" />
                </button>
            </div>
            {children}
        </div>
    </Modal>;
}

export function Errors({ errors }) {
    return Object.entries(errors).map(([field, message]) =>
        <p key={field} role="alert" className="rounded-lg bg-red-50 p-3 text-sm text-red-900">{message}</p>);
}

export function ImageField({ label, file, change, required = false }) {
    return <label className="block text-sm font-medium">
        {label}
        <input className="mt-2 block w-full rounded-lg border border-dashed border-stone-300 bg-stone-50 p-3 text-sm file:mr-2 file:rounded-lg file:border-0 file:bg-brand-tint-10 file:px-3 file:py-2 file:text-sm file:font-semibold file:text-brand-darker"
            type="file" accept="image/jpeg,image/png,image/webp" required={required}
            onChange={(event) => change(event.target.files?.[0] ?? null)} />
        <span className={'mt-2 block text-xs ' + (file?.size > 10 * 1024 * 1024 ? 'text-red-800' : 'text-slate-600')}>JPG, PNG or WebP · Up to 10 MB</span>
    </label>;
}

export function FormatPicker({ formats, value, change, label = 'Format' }) {
    return <label className="block min-w-0 flex-1 text-sm font-medium text-slate-800">{label}
        <select className="mt-1.5 block h-11 w-full rounded-lg border-stone-300 text-sm shadow-sm focus:border-brand-dark focus:ring-brand-dark"
            value={value} onChange={(event) => change(event.target.value)}>
            {Object.entries(formats).map(([key, { label, width, height }]) =>
                <option key={key} value={key}>{label} · {width} × {height}</option>)}
        </select>
    </label>;
}
