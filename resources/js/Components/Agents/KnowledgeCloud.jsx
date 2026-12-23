import { useEffect, useRef, useState } from 'react';
import { useForm } from '@inertiajs/react';
import {
    ArrowPathIcon, ChevronRightIcon, ClipboardDocumentIcon, CloudIcon, DocumentTextIcon,
    FolderIcon, LockClosedIcon, MagnifyingGlassIcon, RectangleStackIcon,
} from '@heroicons/react/24/outline';
import { FIELD, SUBMIT } from '@/Components/Forms';
import { BUTTON, Errors, LINK, StudioDialog } from '@/Components/CreativeStudio/StudioControls';
import { fetchJson } from '@/utils/http';
import KnowledgeDialog from './KnowledgeDialog';

const providers = {
    google: {
        icon: RectangleStackIcon,
        formats: 'Google Docs, Sheets and Slides as PDF, plus PDF, TXT, CSV and Markdown',
        remove: 'To revoke access in Drive, remove the Viewer address from each shared document.',
    },
    onedrive: {
        icon: CloudIcon,
        permission: 'Microsoft grants read access across your OneDrive. SiteToSpend uses it to list files and folders and sync the documents you select.',
        formats: 'Word, Excel and PowerPoint as PDF, plus PDF, TXT, CSV and Markdown',
        remove: 'You can also revoke SiteToSpend’s access in your Microsoft account settings.',
    },
    notion: {
        icon: DocumentTextIcon,
        permission: 'Choose which pages to share in Notion. Sharing a parent can give the connection read access to child pages. SiteToSpend syncs each selected page separately.',
        formats: 'Individual pages as Markdown, excluding subpages',
        remove: 'You can also remove the connection in Notion settings.',
    },
};

export function CloudConnections({ cloud, open }) {
    return <section className="mb-4 space-y-2 text-sm" aria-label="Cloud documents">
        <div className="flex flex-wrap items-center justify-between gap-2">
            <h3 className="font-semibold">Sync documents</h3>
            <span className="inline-flex items-center gap-1 text-xs font-medium text-emerald-800">
                <LockClosedIcon className="h-3.5 w-3.5" />Read only
            </span>
        </div>
        <p className="leading-5 text-slate-600">SiteToSpend checks for changes every hour. Sharing with agents is off by default.</p>
        <div className="grid gap-2 sm:grid-cols-3">
            {cloud.map((provider) => {
                const Icon = providers[provider.key].icon;
                const action = !provider.configured ? 'Setup needed' : !provider.connection ? 'Connect'
                    : !provider.browseUrl ? 'Manage' : provider.key === 'notion' ? 'Choose page' : 'Choose file';
                return <button key={provider.key} onClick={() => open({ provider: provider.key })}
                    className="flex items-center gap-2 rounded-xl border border-stone-200 p-3 text-left hover:border-brand-dark hover:bg-orange-50">
                    <Icon className="h-5 w-5 shrink-0 text-brand-darker" />
                    <span className="flex min-w-0 flex-1 flex-wrap items-center justify-between gap-x-2 sm:block">
                        <span className="block font-semibold">{provider.name}</span>{' '}
                        <span className="block text-xs leading-5 text-slate-600">{action}</span>
                    </span>
                    <ChevronRightIcon className="h-4 w-4 shrink-0 text-slate-500" />
                </button>;
            })}
        </div>
    </section>;
}

function ViewerAddress({ email }) {
    const field = useRef(null);
    const [feedback, setFeedback] = useState('');
    async function copy() {
        try {
            await navigator.clipboard.writeText(email);
            setFeedback('Viewer address copied.');
        } catch {
            field.current?.focus();
            field.current?.select();
            setFeedback('Copy the selected address manually.');
        }
    }
    return <div className="space-y-2 rounded-xl bg-stone-50 p-3 text-sm leading-5">
        <p>In Google Drive, share each file directly with this address as a <strong>Viewer</strong>. Allow downloads and keep editing off. Shared folders won’t appear.</p>
        <div className="flex flex-wrap items-center gap-2">
            <input readOnly aria-label="Google Drive Viewer address" ref={field} value={email} onFocus={(event) => event.target.select()}
                className={FIELD + ' min-w-0 flex-1'} />
            <button className={BUTTON} onClick={copy}><ClipboardDocumentIcon className="h-4 w-4" />Copy</button>
        </div>
        <p aria-live="polite" className="text-xs text-slate-600">{feedback}</p>
    </div>;
}

function Browse({ provider, select }) {
    const [folders, setFolders] = useState([]);
    const [search, setSearch] = useState('');
    const [request, setRequest] = useState({});
    const [result, setResult] = useState(null);
    const folder = folders.at(-1);
    const notion = provider.key === 'notion';
    const google = provider.key === 'google';
    const move = (path) => {
        setFolders(path);
        setSearch('');
        setRequest({ folder: path.at(-1)?.id });
    };
    useEffect(() => {
        const controller = new AbortController();
        setResult(null);
        fetchJson(provider.browseUrl, { method: 'POST', json: request, signal: controller.signal })
            .then((data) => {
                if (!controller.signal.aborted) setResult(data);
            })
            .catch((error) => {
                if (controller.signal.aborted) return;
                const message = error.body?.errors?.cloud?.[0];
                setResult({ error: message || 'Could not load these documents. Try again or check your connection.' });
            });
        return () => controller.abort();
    }, [provider.browseUrl, request]);

    return <div className="space-y-3 text-sm">
        <form className="flex items-center gap-2" onSubmit={(event) => {
            event.preventDefault();
            setRequest({ folder: folder?.id, query: search.trim() || undefined });
        }}>
            <input type="search" className={FIELD + ' min-w-0 flex-1'} value={search} maxLength={100}
                aria-label={notion ? 'Search page titles' : 'Search files'}
                placeholder={google ? 'File name starts with…' : notion ? 'Search page titles' : folder ? 'Search this folder' : 'Search OneDrive'}
                onChange={(event) => setSearch(event.target.value)} />
            <button className={BUTTON} aria-label="Search"><MagnifyingGlassIcon className="h-4 w-4" /></button>
        </form>
        <div className="flex items-center justify-between gap-3">
            {folder ? <button className={LINK + ' min-w-0 truncate'} onClick={() => move(folders.slice(0, -1))}>← Back from {folder.title}</button>
                : <span className="font-semibold">{notion ? 'Shared pages' : google ? 'Shared files' : 'Files and folders'}</span>}
            <button className={LINK + ' inline-flex shrink-0 items-center gap-1'} disabled={!result} onClick={() => setRequest({ ...request })}>
                <ArrowPathIcon className="h-4 w-4" />Refresh list
            </button>
        </div>
        <div aria-live="polite">
            {!result && <p role="status" className="py-4 text-slate-600">Loading…</p>}
            {result?.error && <p role="alert" className="text-red-800">{result.error}</p>}
            {result?.items?.length === 0 && <p className="rounded-xl bg-stone-50 p-4 leading-6 text-slate-600">
                {request.query ? 'No matches here. Try another search.' : google ? 'No shared files found. After sharing a file, refresh the list.'
                    : notion ? 'No shared pages found. Check access in Notion, then refresh the list.' : 'No supported documents in this folder.'}
            </p>}
            {!!result?.items?.length && <ul className="max-h-64 divide-y divide-stone-200 overflow-y-auto rounded-xl border border-stone-200">
                {result.items.map((item) => {
                    const Icon = item.folder ? FolderIcon : DocumentTextIcon;
                    return <li key={item.id}>
                        <button className="flex min-h-11 w-full items-center gap-2 p-3 text-left hover:bg-orange-50 focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-brand-dark"
                            onClick={() => item.folder ? move([...folders, item]) : select(item)}>
                            <Icon className="h-5 w-5 shrink-0 text-brand-darker" />
                            <span className="min-w-0 flex-1 break-words">{item.title}</span>{' '}
                            {item.folder ? <ChevronRightIcon className="h-4 w-4 shrink-0" /> : <span className={LINK}>Select</span>}
                        </button>
                    </li>;
                })}
            </ul>}
        </div>
        {(request.cursor || result?.cursor) && <div className="flex flex-wrap justify-between gap-2">
            {request.cursor && <button className={LINK} onClick={() => setRequest({ ...request, cursor: undefined })}>First page</button>}
            {result?.cursor && <button className={LINK + ' ml-auto'} onClick={() => setRequest({ ...request, cursor: result.cursor })}>Next page</button>}
        </div>}
        <p className="text-xs leading-5 text-slate-600">{providers[provider.key].formats} · Up to 5 MB</p>
    </div>;
}

export function CloudDialog({ provider, close, categories, agents }) {
    const [selection, select] = useState(null);
    const [disconnecting, setDisconnecting] = useState(false);
    const form = useForm({});
    const { key, name, connection, configured, viewer, browseUrl, disconnectUrl } = provider;
    const details = providers[key];
    if (disconnecting) return <StudioDialog title={'Disconnect ' + name + '?'} close={close} busy={form.processing}>
        <p className="text-sm leading-6">This removes all {name} sources from this business and ends agent access to them.
            Existing reports and original documents stay unchanged. {details.remove}</p>
        <Errors errors={form.errors} />
        <div className="flex flex-wrap justify-end gap-3">
            <button className={BUTTON} disabled={form.processing} onClick={() => setDisconnecting(false)}>Cancel</button>
            <button className="rounded-lg bg-red-700 px-4 py-2 text-sm font-semibold text-white hover:bg-red-800" disabled={form.processing}
                onClick={() => form.delete(disconnectUrl, { preserveScroll: true, onSuccess: close })}>Disconnect {name}</button>
        </div>
    </StudioDialog>;
    if (selection) return <KnowledgeDialog kind="document" cloud={{ name, selection }} store={provider.importUrl}
        close={close} agents={agents} categories={categories} changeFile={() => select(null)} />;
    return <StudioDialog title={name} close={close} busy={form.processing}>
        {!configured ? <p className="text-sm leading-6">Ask SiteToSpend to enable {name} for this business. You can still use <strong>Upload document</strong> to add a copy.</p>
            : connection && !browseUrl ? <p className="text-sm leading-6">Only the owner who connected {name} can browse and select documents.</p>
                : <>
                    {viewer && <ViewerAddress email={viewer} />}
                    {connection ? <Browse provider={provider} select={select} /> : <>
                        <div className="space-y-2 text-sm leading-6">
                            {details.permission && <p>{details.permission}</p>}
                            <p>SiteToSpend can only read your documents. You choose which ones to sync and which agents can use them.</p>
                        </div>
                        <Errors errors={form.errors} />
                        <button className={SUBMIT} disabled={form.processing} onClick={() => form.post(provider.connectUrl, { preserveScroll: true })}>
                            {form.processing ? 'Connecting…' : 'Connect ' + name}
                        </button>
                    </>}
                </>}
        {disconnectUrl && <div className="border-t border-stone-200 pt-3">
            <button className="text-sm font-semibold text-red-800 hover:underline" onClick={() => setDisconnecting(true)}>Disconnect {name}</button>
        </div>}
    </StudioDialog>;
}

export function SyncStatus({ source, syncing, onSync }) {
    const { name, lastSyncedAt, issue, syncUrl } = source.cloud;
    const form = useForm({ version: source.version });
    return <div className="space-y-1 text-xs leading-5">
        <div className="flex flex-wrap items-center gap-x-3">
            <span>{name} · {source.status === 'processing' ? 'Processing' : lastSyncedAt
                ? 'Last synced ' + new Date(lastSyncedAt).toLocaleString(undefined, { dateStyle: 'medium', timeStyle: 'short' })
                : 'Awaiting first sync'}</span>
            {syncUrl && <button className={LINK + ' inline-flex min-h-9 items-center gap-1'} disabled={form.processing || syncing || source.status === 'processing'}
                aria-label={'Sync ' + source.title + ' now'} onClick={() => form.post(syncUrl, { preserveScroll: true, onSuccess: () => onSync(source) })}>
                <ArrowPathIcon className="h-4 w-4" />{form.processing || syncing ? 'Syncing…' : 'Sync now'}
            </button>}
        </div>
        {issue && issue !== source.error && <p role="alert" className="text-red-800">{issue}</p>}
        <Errors errors={form.errors} />
    </div>;
}
