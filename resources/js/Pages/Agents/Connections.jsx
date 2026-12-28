import { useState } from 'react';
import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import { ArrowLeftIcon, LinkIcon } from '@heroicons/react/24/outline';
import ConnectionWizard from '@/Components/AgentConnections/ConnectionWizard';
import ReportPrompt from '@/Components/AgentConnections/ReportPrompt';
import ConnectionTest from '@/Components/AgentConnections/ConnectionTest';
import { ConnectionAccess } from '@/Components/AgentConnections/ConnectionPermissions';
import AgentLayout from '@/Layouts/AgentLayout';
import { BUTTON, Errors, LINK, StudioDialog } from '@/Components/CreativeStudio/StudioControls';

const PANEL = 'min-w-0 rounded-2xl border border-stone-200 bg-white p-5 shadow-sm sm:p-6';
const date = (value) => new Date(value).toLocaleString(undefined, { dateStyle: 'medium', timeStyle: 'short' });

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

export default function Connections(props) {
    return <BusinessConnections key={props.business.uuid} {...props} />;
}

function BusinessConnections({ business, workspaceUrl, endpoint, tokenUrl, connections }) {
    const { flash = {} } = usePage().props;
    const [selected, setSelected] = useState(null);
    const [testing, setTesting] = useState(null);
    const [verified, setVerified] = useState(null);
    const [refreshing, setRefreshing] = useState(false);

    function refresh() {
        setRefreshing(true);
        router.reload({ only: ['connections', 'business'], onFinish: () => setRefreshing(false) });
    }

    const studioAvailable = business.agents?.some(agent => agent.studio);
    const checking = connections.find((entry) => entry.uuid === testing);
    function test(entry) {
        setVerified(null);
        setTesting(entry.uuid);
    }

    const revoking = connections.find((entry) => entry.uuid === selected);
    return <AgentLayout businessUuid={business.uuid}>
        <Head title={'Connect your AI · ' + business.name} />
        <div className="-my-5 min-w-0 sm:-my-10">
            <header className="mb-7">
                <Link href={workspaceUrl} className={LINK + ' inline-flex max-w-full items-center gap-2'}>
                    <ArrowLeftIcon className="h-4 w-4 shrink-0" /><span className="truncate">{business.name}</span>
                </Link>
                <h1 className="mt-2 text-3xl font-semibold tracking-tight sm:text-4xl">Connect your AI</h1>
                <p className="mt-2 text-sm leading-6 text-slate-600">Share agent reports and work history. You can also allow Marketing Manager investigations and private drafts in Creative Studio.</p>
            </header>
            {flash.success && <p role="status" className="mb-4 rounded-lg bg-emerald-50 p-3 text-sm text-emerald-900">{flash.success}</p>}
            <div className="grid items-start gap-5 lg:grid-cols-[minmax(0,1.25fr)_minmax(0,1fr)]">
                <section className={PANEL}>
                    <ConnectionWizard {...{ business, endpoint, tokenUrl, connections, refresh, refreshing, test, verified }} />
                </section>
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
                                <div className="flex gap-4">
                                    {entry.testUrl && <button type="button" className={LINK + ' min-h-10'} onClick={() => test(entry)}>Test</button>}
                                    <button type="button" className="min-h-10 font-semibold text-red-700 hover:underline" onClick={() => setSelected(entry.uuid)}>Revoke</button>
                                </div>
                            </div>
                            <ConnectionAccess canInvestigate={entry.can_investigate} canCreate={entry.can_create} />
                            <p className="mt-2 leading-6 text-slate-700">{entry.agents.join(' · ') || 'No eligible agents'}</p>
                            <div className="mt-3 space-y-1 text-xs leading-5 text-slate-600">
                                <p>{entry.type === 'token' ? 'Personal token' : 'OAuth'} · Approved {date(entry.created_at)}</p>
                                <p>{entry.last_used_at ? 'Last used ' + date(entry.last_used_at) : 'Not used yet'}</p>
                                {entry.expires_at && <p>Expires {date(entry.expires_at)}</p>}
                            </div>
                            <details className="mt-3 rounded-lg bg-stone-50 px-3 py-2 text-slate-700">
                                <summary className="cursor-pointer font-semibold">Check access in your AI app</summary>
                                <p className="mt-2 font-medium">{entry.client} · {entry.last_listed_at
                                    ? 'Agent list verified ' + date(entry.last_listed_at) : 'No successful agent list recorded yet'}</p>
                                <ol className="mt-2 list-decimal space-y-2 pl-5 leading-5">
                                    <li>{entry.testUrl ? 'Choose Test and ask the app to list agents.' : 'Ask the person who connected this app to run Test.'} Check that only the names above appear.</li>
                                    <li>Open one shared report and compare its date and warnings with the workspace. A newer failed run should flag old results.</li>
                                    <li>Ask for an unshared agent. Its work should be unavailable. New agents need new permission.</li>
                                    {entry.can_create && <li>Preview a private draft shared for review. Keep it unpublished.</li>}
                                    <li>Use a temporary connection to test revocation. Revoke it, then request the list again. Access should fail.</li>
                                </ol>
                                <p className="mt-2 text-xs">The timestamp confirms the list check only. If access looks wrong, revoke this connection and reconnect with the intended permissions.</p>
                            </details>
                            <ReportPrompt key={entry.agents.join(',')} agents={entry.agents}
                                canInvestigate={entry.can_investigate} canCreate={entry.can_create && studioAvailable} />
                        </li>)}
                    </ul>}
                </section>
            </div>
        </div>
        {checking && <ConnectionTest connection={checking} close={() => setTesting(null)}
            onVerified={() => { setVerified(checking.uuid); refresh(); }} />}
        {revoking && <Revoke connection={revoking} business={business} close={() => setSelected(null)} />}
    </AgentLayout>;
}
