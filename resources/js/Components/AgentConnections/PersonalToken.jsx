import { useEffect, useRef, useState } from 'react';
import { ClipboardDocumentIcon } from '@heroicons/react/24/outline';
import { BUTTON, LINK, Errors } from '@/Components/CreativeStudio/StudioControls';
import { FIELD, SUBMIT } from '@/Components/Forms';
import { fetchJson } from '@/utils/http';
import ConnectionPermissions, { useConnectionPermissions } from './ConnectionPermissions';

function TokenReceipt({ receipt, next }) {
    const field = useRef(null);
    const [visible, setVisible] = useState(false);
    const [feedback, setFeedback] = useState('');

    async function copy() {
        try {
            await navigator.clipboard.writeText(receipt.token);
            setFeedback('Token copied. Save it in your app’s credential settings.');
        } catch {
            setVisible(true);
            field.current?.focus();
            field.current?.select();
            setFeedback('Copy the selected token manually.');
        }
    }

    return <div className="space-y-3 rounded-xl border border-amber-200 bg-amber-50 p-4">
        <h3 className="font-semibold">Save your token now</h3>
        <p>This is the only time you can copy it. Anyone with the token can read the selected reports{receipt.can_investigate && ' and start Marketing Manager investigations'} until {new Date(receipt.expires_at).toLocaleDateString()} or until you revoke it.</p>
        {receipt.can_create && <p>Token holders can also view private Studio previews, captions and feedback and spend credits on new drafts and revisions.</p>}
        <input ref={field} aria-label="Personal access token" readOnly autoComplete="off" spellCheck={false}
            className={FIELD + ' font-mono'} type={visible ? 'text' : 'password'} value={receipt.token} onFocus={event => event.target.select()} />
        <div className="flex items-center gap-4">
            <button type="button" className={BUTTON} onClick={copy}><ClipboardDocumentIcon className="h-4 w-4" />Copy token</button>
            <button type="button" className={LINK} onClick={() => setVisible(!visible)}>{visible ? 'Hide' : 'Show'} token</button>
        </div>
        {feedback && <p role="status">{feedback}</p>}
        <p>Use the token only in your app’s secure credential field. Never paste it into a chat, URL or shared file.</p>
        <button type="button" className={SUBMIT} onClick={() => next(receipt.uuid)}>I’ve saved my token</button>
    </div>;
}

export default function PersonalToken({ business, tokenUrl, next, busy, setBusy, onCreated }) {
    const [name, setName] = useState('');
    const [days, setDays] = useState(30);
    const { agents, canInvestigate, canCreate, fields } = useConnectionPermissions(business.agents);
    const [errors, setErrors] = useState({});
    // Deliberately outside Inertia form state, page props, browser storage and downloads.
    const [receipt, setReceipt] = useState(null);

    useEffect(() => {
        const clear = () => setReceipt(null);
        window.addEventListener('pagehide', clear);
        return () => window.removeEventListener('pagehide', clear);
    }, []);

    async function issue() {
        if (busy || !name.trim() || !agents.length) return;
        setBusy(true);
        setErrors({});
        try {
            const result = await fetchJson(tokenUrl, { method: 'POST', json: {
                name: name.trim(), days, agents, can_investigate: canInvestigate, ...(canCreate && { can_create: true }),
            } });
            if (!result?.token || !result.uuid) throw new Error();
            setReceipt(result);
            onCreated();
        } catch (error) {
            const validation = error.body?.errors;
            setErrors(validation ? Object.fromEntries(Object.entries(validation).map(([key, value]) => [key, value[0]])) : {
                token: error.status === 429 ? 'Please wait a minute before creating another token.'
                    : 'Couldn’t confirm token creation. Refresh your connections and revoke any unsaved token before trying again.',
            });
        } finally {
            setBusy(false);
        }
    }

    if (receipt) return <TokenReceipt receipt={receipt} next={next} />;
    return <div className="space-y-4 border-t border-stone-200 pt-4">
        <h3 className="text-base font-semibold text-slate-950">Create a personal access token</h3>
        <div className="grid gap-3 sm:grid-cols-[1fr_auto]">
            <label className="font-medium">Connection name
                <input className={FIELD + ' mt-1'} placeholder="e.g. Work laptop" maxLength={80} disabled={busy}
                    value={name} onChange={e => setName(e.target.value)} />
            </label>
            <label className="font-medium">Expires in
                <select className={FIELD + ' mt-1'} value={days} disabled={busy} onChange={e => setDays(Number(e.target.value))}>
                    {[7, 30, 90].map(d => <option key={d} value={d}>{d} days</option>)}
                </select>
            </label>
        </div>
        <ConnectionPermissions {...fields} pending={busy} />
        <p>This token shares {business.name}’s name and the selected agents’ status, history and completed reports, including future reports. Reports may contain connected metrics and text informed by Business Knowledge.</p>
        <Errors errors={errors} />
        <button type="button" className={SUBMIT} disabled={busy || !name.trim() || !agents.length} onClick={issue}>
            {busy ? 'Creating token…' : canCreate
                ? (canInvestigate ? 'Create token with investigations and Creative Studio' : 'Create token with Creative Studio')
                : canInvestigate ? 'Create token with investigations' : 'Create read-only token'}
        </button>
    </div>;
}
