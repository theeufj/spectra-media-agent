import { useRef, useState } from 'react';
import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import { ArrowLeftIcon, ArrowTopRightOnSquareIcon, ClipboardDocumentIcon, LinkIcon } from '@heroicons/react/24/outline';
import AgentLayout from '@/Layouts/AgentLayout';
import { BUTTON, Errors, LINK, StudioDialog } from '@/Components/CreativeStudio/StudioControls';

const PANEL = 'min-w-0 rounded-2xl border border-stone-200 bg-white p-5 shadow-sm sm:p-6';
const date = (value) => new Date(value).toLocaleString(undefined, { dateStyle: 'medium', timeStyle: 'short' });

function ConnectionSetup({ endpoint }) {
    const url = useRef(null);
    const [status, setStatus] = useState('');

    async function copy() {
        try {
            await navigator.clipboard.writeText(endpoint);
            setStatus('Server URL copied.');
        } catch {
            url.current?.focus();
            url.current?.select();
            setStatus('Copy the selected URL manually.');
        }
    }

    return <section className={PANEL}>
        <h2 className="text-xl font-semibold tracking-tight">Connect an AI app</h2>
        <p className="mt-2 text-sm leading-6 text-slate-600">
            Ask ChatGPT, Claude or another compatible app to summarise reports or compare findings across agents.
            You choose which agents to share. Reports can include metrics from your connected tools.
        </p>
        <div className="my-5 rounded-xl bg-stone-50 px-2 py-4 sm:px-4">
            <label htmlFor="mcp-url" className="block text-sm font-semibold">MCP server URL</label>
            <div className="mt-2 flex flex-wrap gap-2">
                <input id="mcp-url" ref={url} readOnly value={endpoint} onFocus={(event) => event.target.select()}
                    className="h-11 min-w-0 flex-[1_1_16rem] rounded-lg border-stone-300 px-2 font-mono text-xs sm:text-sm focus:border-brand-dark focus:ring-brand-dark" />
                <button type="button" onClick={copy} className={BUTTON}>
                    <ClipboardDocumentIcon className="h-4 w-4" />Copy URL
                </button>
            </div>
            {status && <p role="status" className="mt-2 text-sm text-slate-700">{status}</p>}
        </div>
        <ol className="ml-5 list-decimal space-y-3 text-sm leading-6 text-slate-700 marker:font-semibold marker:text-brand-darker">
            <li>In your AI app, add a remote MCP server called <strong>SiteToSpend</strong> and paste the URL above.
                <ul className="mt-2 space-y-2">
                    <li>
                        <a href="https://chatgpt.com/plugins" target="_blank" rel="noopener noreferrer"
                            className="inline-flex items-center gap-1 font-semibold text-brand-darker hover:underline">
                            ChatGPT Plugins <ArrowTopRightOnSquareIcon className="h-4 w-4" />
                        </a>
                        {' '}→ <strong>+</strong> → Add custom MCP server
                    </li>
                    <li>
                        <a href="https://claude.ai/customize/connectors" target="_blank" rel="noopener noreferrer"
                            className="inline-flex items-center gap-1 font-semibold text-brand-darker hover:underline">
                            Claude Connectors <ArrowTopRightOnSquareIcon className="h-4 w-4" />
                        </a>
                        {' '}→ Add custom connector
                    </li>
                </ul>
            </li>
            <li>Choose <strong>OAuth</strong> and, if prompted, <strong>Automatic registration (DCR)</strong>. Create the connection.</li>
            <li>Sign in to SiteToSpend. Check the app’s return address, choose one business and its agents, then allow read-only access.</li>
            <li>Enable SiteToSpend in a new chat and ask “Which agents are available, and what did they report most recently?”</li>
        </ol>
        <p className="mt-4 text-xs leading-5 text-slate-600">
            Your app needs remote MCP over Streamable HTTP and OAuth with dynamic client registration.
            Your organisation may need to enable custom connections.
        </p>
    </section>;
}

function Revoke({ connection, business, close }) {
    const form = useForm({});
    return <StudioDialog title="Revoke access?" busy={form.processing} close={close}>
        <p className="break-words text-sm leading-6 text-slate-700">
            This connection will immediately lose access to {business.name}. Revoking access won’t remove
            information {connection.client} has already received.
        </p>
        <div className="break-words rounded-xl bg-stone-50 p-4 text-sm leading-6 text-slate-700">
            <p className="font-semibold">{connection.client} · {date(connection.created_at)}</p>
            <p>{connection.agents.join(' · ') || 'No eligible agents'}</p>
        </div>
        <Errors errors={form.errors} />
        <div className="flex flex-wrap justify-end gap-3">
            <button type="button" className={BUTTON} onClick={close} disabled={form.processing}>Cancel</button>
            <button type="button" className="min-h-10 rounded-lg bg-red-700 px-4 text-sm font-semibold text-white hover:bg-red-800 disabled:opacity-50"
                disabled={form.processing} onClick={() => form.delete(connection.revokeUrl, { preserveScroll: true, onSuccess: close })}>
                {form.processing ? 'Revoking…' : 'Revoke access'}
            </button>
        </div>
    </StudioDialog>;
}

export default function Connections({ business, workspaceUrl, endpoint, connections }) {
    const { flash = {} } = usePage().props;
    const [selected, setSelected] = useState(null);
    const [refreshing, setRefreshing] = useState(false);

    function refresh() {
        setRefreshing(true);
        router.reload({ only: ['connections'], onFinish: () => setRefreshing(false) });
    }

    const revoking = connections.find((entry) => entry.uuid === selected);
    return <AgentLayout businessUuid={business.uuid}>
        <Head title={'Connections · ' + business.name} />
        <div className="-my-5 min-w-0 sm:-my-10">
            <header className="mb-7">
                <Link href={workspaceUrl} className={LINK + ' inline-flex max-w-full items-center gap-2'}>
                    <ArrowLeftIcon className="h-4 w-4 shrink-0" /><span className="truncate">{business.name}</span>
                </Link>
                <h1 className="mt-2 text-3xl font-semibold tracking-tight sm:text-4xl">Connections</h1>
                <p className="mt-2 text-sm leading-6 text-slate-600">Manage read-only access to your agents, completed reports and work history.</p>
            </header>
            {flash.success && <p role="status" className="mb-4 rounded-lg bg-emerald-50 p-3 text-sm text-emerald-900">{flash.success}</p>}
            <div className="grid items-start gap-5 lg:grid-cols-[minmax(0,1.25fr)_minmax(0,1fr)]">
                <ConnectionSetup endpoint={endpoint} />
                <section className={PANEL}>
                    <div className="flex flex-wrap items-center justify-between gap-x-2">
                        <h2 className="text-xl font-semibold tracking-tight" aria-live="polite">Approved connections · {connections.length}</h2>
                        <button type="button" className={LINK + ' min-h-10'} disabled={refreshing} onClick={refresh}>
                            {refreshing ? 'Refreshing…' : 'Refresh'}
                        </button>
                    </div>
                    {!connections.length ? <div className="mt-5 rounded-xl border border-dashed border-stone-300 p-6 text-center">
                        <LinkIcon className="mx-auto h-7 w-7 text-brand-darker" />
                        <p className="mt-3 break-words text-sm leading-6 text-slate-600">
                            No connections to show for {business.name}. Select Refresh after connecting in your app.
                        </p>
                    </div> : <ul className="mt-4 divide-y divide-stone-200 border-t border-stone-200">
                        {connections.map((entry) => <li key={entry.uuid} className="break-words py-4 text-sm last:pb-0">
                            <div className="flex flex-wrap items-center justify-between gap-2">
                                <h3 className="min-w-0 text-base font-semibold">{entry.client}</h3>
                                <button type="button" className={LINK + ' min-h-10'} onClick={() => setSelected(entry.uuid)}>Revoke</button>
                            </div>
                            <p className="leading-6 text-slate-700">{entry.agents.join(' · ') || 'No eligible agents'}</p>
                            <div className="mt-3 space-y-1 text-xs leading-5 text-slate-600">
                                <p>Approved {date(entry.created_at)}</p>
                                <p>{entry.last_used_at ? 'Last used ' + date(entry.last_used_at) : 'Not used yet'}</p>
                                {entry.expires_at && <p>Expires {date(entry.expires_at)}</p>}
                            </div>
                        </li>)}
                    </ul>}
                </section>
            </div>
        </div>
        {revoking && <Revoke connection={revoking} business={business} close={() => setSelected(null)} />}
    </AgentLayout>;
}
