import { useEffect, useRef, useState } from 'react';
import { CTA_PRIMARY, CTA_SIZE_COMPACT } from '@/Components/Marketing/Hero';
import { fetchJson, HttpError } from '@/utils/http';
import { rememberPreviewContact } from '@/utils/previewContact';

export default function PreviewFollowUp({ website, previewToken }) {
    const [open, setOpen] = useState(false);
    const [sending, setSending] = useState(false);
    const [sent, setSent] = useState(false);
    const [error, setError] = useState(null);
    const pending = useRef(null);

    useEffect(() => () => pending.current?.abort(), []);

    async function submit(event) {
        event.preventDefault();
        if (pending.current) return;

        const fields = new FormData(event.currentTarget);
        const firstName = fields.get('first_name').trim();
        const email = fields.get('email').trim().toLowerCase();
        const controller = new AbortController();
        pending.current = controller;
        setSending(true);
        setError(null);
        try {
            const response = await fetchJson('/api/demo/follow-up', {
                method: 'POST', signal: controller.signal,
                json: { preview_token: previewToken, first_name: firstName, email },
            });
            if (controller.signal.aborted) return;
            if (!response?.success) throw new Error('Follow-up failed');
            rememberPreviewContact(website, firstName, email);
            setSent(true);
        } catch (err) {
            if (controller.signal.aborted) return;
            const validation = err instanceof HttpError && err.status === 422
                ? Object.values(err.body?.errors ?? {}).flat()[0] : null;
            setError(err.status === 403 ? 'This preview link has expired. Preview your website again to request a follow-up.'
                : err.status === 429 ? 'Please wait a minute before requesting another follow-up.'
                : validation || 'We could not send your request. Please retry.');
        } finally {
            pending.current = null;
            if (!controller.signal.aborted) setSending(false);
        }
    }

    if (sent) return <p role="status" className="mt-4 font-medium text-emerald-800">Thanks. Our team will follow up by email.</p>;

    return (
        <div className="mt-5 border-t border-gray-200 pt-2 text-sm text-gray-700">
            <button type="button" aria-expanded={open} disabled={sending} onClick={() => setOpen(!open)}
                className="py-3 font-semibold text-brand-darker underline underline-offset-4 hover:text-brand-dark">
                {open ? 'Close form' : 'Request a follow-up'}
            </button>
            {open && (
                <form aria-label="Request a follow-up" onSubmit={submit} aria-busy={sending} className="mt-1 space-y-3 text-left">
                    <p>Our team will email you about this preview and your Google Ads campaign.</p>
                    <label className="block font-medium">
                        First name
                        <input name="first_name" type="text" autoComplete="given-name" required maxLength={100} disabled={sending}
                            className="mt-1 block w-full rounded-lg border-gray-300 text-base focus:border-brand-dark focus:ring-brand-dark" />
                    </label>
                    <label className="block font-medium">
                        Your email address
                        <input name="email" type="email" autoComplete="email" required maxLength={255} disabled={sending}
                            className="mt-1 block w-full rounded-lg border-gray-300 text-base focus:border-brand-dark focus:ring-brand-dark" />
                    </label>
                    {error && <p role="alert" className="text-red-700">{error}</p>}
                    <button type="submit" disabled={sending} className={`${CTA_PRIMARY} ${CTA_SIZE_COMPACT} w-full`}>
                        {sending ? 'Sending…' : 'Request a follow-up'}
                    </button>
                </form>
            )}
        </div>
    );
}
