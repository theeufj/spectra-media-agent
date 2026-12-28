import { useEffect, useState } from 'react';
import { Head, Link, useForm, usePage, usePoll } from '@inertiajs/react';
import {
    ArrowLeftIcon, ArrowUpTrayIcon, BanknotesIcon, BookOpenIcon, DocumentTextIcon,
    MagnifyingGlassIcon, PaintBrushIcon, PencilSquareIcon, TrashIcon,
} from '@heroicons/react/24/outline';
import AgentLayout from '@/Layouts/AgentLayout';
import { FIELD, SUBMIT } from '@/Components/Forms';
import { BUTTON, Errors, LINK, StudioDialog, TEXTAREA } from '@/Components/CreativeStudio/StudioControls';
import KnowledgeDialog, { DeleteSource } from '@/Components/Agents/KnowledgeDialog';
import { Citation } from '@/Components/Agents/KnowledgeSources';
import { CloudConnections, CloudDialog, SyncStatus } from '@/Components/Agents/KnowledgeCloud';

const panel = 'min-w-0 rounded-2xl border border-stone-200 bg-white p-5 shadow-sm sm:p-6';
const date = (value) => new Date(value).toLocaleDateString(undefined, { dateStyle: 'medium', timeZone: 'UTC' });
const kinds = {
    note: { label: 'Add note', icon: PencilSquareIcon },
    document: { label: 'Upload document', icon: ArrowUpTrayIcon },
    rate: { label: 'Add rate', icon: BanknotesIcon },
};
const states = {
    ready: ['Ready', 'bg-emerald-50 text-emerald-900'],
    processing: ['Processing', 'bg-amber-50 text-amber-900'],
    failed: ['Failed', 'bg-red-50 text-red-800'],
    disabled: ['Disabled', 'bg-stone-100 text-slate-600'],
    draft: ['Private draft', 'bg-stone-100 text-slate-700'],
    unassigned: ['No eligible agents', 'bg-amber-50 text-amber-900'],
};

function ProcessingUpdates() {
    usePoll(4000, { only: ['sources'] });
    return null;
}

function Source({ source, agents, category, open, syncing, onSync }) {
    const { kind, rate, status, title, version } = source;
    const Icon = kind === 'document' ? DocumentTextIcon : kinds[kind].icon;
    const names = agents.filter((agent) => source.roles.includes(agent.role)).map((agent) => agent.name);
    const cited = agents.filter(agent => source.cloud?.citedRoles?.includes(agent.role)).map(agent => agent.name);
    const state = source.enabled ? (names.length ? status : 'unassigned') : (names.length ? 'disabled' : 'draft');
    const [label, colour] = states[state];
    return <li className="flex gap-3 py-5 last:pb-0">
        <div className="hidden h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-orange-50 text-brand-darker sm:flex">
            <Icon className="h-5 w-5" />
        </div>
        <div className="min-w-0 flex-1 space-y-1.5 break-words text-sm text-slate-600">
            <div className="flex flex-wrap items-center gap-2">
                <h3 className="min-w-0 text-base font-semibold text-slate-950">{title}</h3>
                <span className={'rounded-full px-2 py-1 text-xs font-medium ' + colour}>{label}</span>
            </div>
            <p className="text-xs">{category} · v{version}
                {kind === 'document' && (source.semantic ? ' · Search by meaning' : ' · Keyword search')}
            </p>
            {source.body && <p className="line-clamp-2 whitespace-pre-line">{source.body}</p>}
            {source.filename && <p>{source.filename}</p>}
            {rate && <p>{rate.offer} · {rate.currency} {rate.amount}<br />{date(rate.valid_from)} to {date(rate.valid_until)}</p>}
            <p className="text-xs leading-5">
                {state === 'draft' && 'No agents have access. Edit this source to select agents and enable it.'}
                {state === 'unassigned' && 'No eligible agents currently have access. A paused agent could regain access when it resumes. Edit to disable sharing.'}
                {names.length > 0 && (source.enabled ? 'Assigned to ' : 'Sharing off for ') + names.join(', ')}
            </p>
            {source.cloud && <SyncStatus source={source} key={version} syncing={syncing} onSync={onSync} />}
            {source.cloud && state === 'ready' && <p className="text-xs leading-5">
                {cited.length ? 'Cited in the latest completed report · v' + version + ' · ' + cited.join(', ')
                    : 'No citation for v' + version + ' in the latest reports. Syncing updates the document. Run the agent again to check relevant guidance.'}
            </p>}
            {source.error && <p role="alert" className="text-red-800">{source.error}</p>}
        </div>
        <div className="flex shrink-0 flex-col items-end gap-1 self-start sm:flex-row sm:items-center">
            {(!source.cloud || source.cloud.syncUrl) && <button className={LINK + ' min-h-10 px-2'} aria-label={'Edit ' + title} onClick={() => open({ kind, source })}>Edit</button>}
            <button className="rounded-lg p-2.5 hover:bg-red-50 hover:text-red-800" aria-label={'Delete ' + title} onClick={() => open({ remove: true, source })}>
                <TrashIcon className="h-4 w-4" />
            </button>
        </div>
    </li>;
}

function ContextPreview({ agents, preview, url, sources }) {
    const creative = agents.find((agent) => agent.role === 'ad_creative_producer');
    const { data, setData, post, processing, errors } = useForm({
        role: preview?.role ?? creative?.role ?? agents[0]?.role ?? '', query: preview?.query ?? '',
    });
    const showResults = preview?.role === data.role && preview.query === data.query.trim() && !processing;
    // A sources-only poll can revoke a grant or replace content while a preview is open.
    const stale = showResults && preview.results.some((result) => !sources.some((source) =>
        source.uuid === result.uuid && source.version === result.version && source.roles.includes(data.role)
        && source.enabled && source.status === 'ready'));
    const semantic = sources.some((source) => source.enabled && source.semantic && source.roles.includes(data.role));
    const rates = sources.some((source) => source.enabled && source.kind === 'rate' && source.roles.includes(data.role));
    return <section className={panel}>
        <h2 className="text-lg font-semibold tracking-tight">Preview agent context</h2>
        <p className="mt-1 text-sm leading-6 text-slate-600">See what an agent can use for a task without starting a run.</p>
        <form className="mt-5 space-y-4" onSubmit={(event) => {
            event.preventDefault();
            post(url, { preserveScroll: true });
        }}>
            <label className="block text-sm font-medium">Agent
                <select className={FIELD + ' mt-1.5'} value={data.role} onChange={(event) => setData('role', event.target.value)}>
                    {agents.map((agent) => <option key={agent.role} value={agent.role}>{agent.name}</option>)}
                </select>
            </label>
            <div>
                <label className="block text-sm font-medium">Sample task
                    <textarea className={TEXTAREA + ' font-normal'} rows={4} maxLength={600} required value={data.query}
                        placeholder={'Summer collection\nDescribe our city bikes for commuters.'}
                        onChange={(event) => setData('query', event.target.value)} />
                </label>
                {rates && <p className="mt-1.5 text-xs leading-5 text-slate-600">
                    To check a rate, put the exact offer name on the first line.
                    {data.role !== creative?.role && ' Rates appear in previews only for this agent.'}
                </p>}
            </div>
            {semantic && <p className="text-xs leading-5 text-slate-600">Search by meaning can send this task to the AI provider for embeddings.</p>}
            <Errors errors={errors} />
            <button className={SUBMIT + ' gap-2'} disabled={processing || !data.role || !data.query.trim()}>
                <MagnifyingGlassIcon className="h-4 w-4" />{processing ? 'Checking…' : 'Preview context'}
            </button>
        </form>
        <div aria-live="polite">
            {stale && <p className="mt-4 text-sm text-amber-900">Sources changed. Preview again to check the latest context.</p>}
            {showResults && !stale && <div className="mt-5 space-y-3 border-t border-stone-200 pt-4 text-sm leading-6">
                {preview.warning && <p className="text-amber-900">{preview.warning}</p>}
                {!preview.results.length && <p>No matching sources. Check agent access, dates and processing status.</p>}
                {preview.results.map((result, index) => <div key={index} className="break-words rounded-xl bg-stone-50 p-3 text-slate-600">
                    <p className="text-xs leading-5"><Citation source={result} /></p>
                    <p className="mt-1 whitespace-pre-wrap">{result.excerpt}</p>
                </div>)}
            </div>}
        </div>
    </section>;
}

export default function BusinessKnowledge({ business, workspaceUrl, studioUrl, agents, categories, sources, urls, preview, cloud = [], cloudConnected }) {
    const { flash = {}, errors = {} } = usePage().props;
    const [dialog, open] = useState(() => cloudConnected ? { provider: cloudConnected } : null);
    const provider = cloud.find(({ key }) => key === dialog?.provider);
    const close = () => open(null);
    // Manual refresh leaves the current index available while the queue checks the provider.
    const [pending, setPending] = useState({});
    const track = (source) => setPending((items) => ({ ...items, [source.uuid]: source }));
    const syncing = (source) => {
        const before = pending[source.uuid];
        return before && source.cloud && before.version === source.version &&
            before.cloud.lastSyncedAt === source.cloud.lastSyncedAt && before.cloud.issue === source.cloud.issue;
    };
    useEffect(() => {
        if (!Object.keys(pending).length) return;
        const timeout = setTimeout(() => setPending({}), 60000);
        return () => clearTimeout(timeout);
    }, [pending]);
    const changed = dialog?.source && !sources.some(({ uuid, version }) => uuid === dialog.source.uuid && version === dialog.source.version);
    return <AgentLayout businessUuid={business.uuid}>
        <Head title={'Business Knowledge · ' + business.name} />
        {sources.some((source) => syncing(source) || ((source.enabled || source.cloud) && source.status === 'processing')) && <ProcessingUpdates />}
        <div className="-my-5 min-w-0 sm:-my-10">
            <header className="mb-7 flex flex-wrap items-end justify-between gap-4">
                <div className="min-w-0 max-w-2xl">
                    <Link href={workspaceUrl} className={LINK + ' inline-flex max-w-full items-center gap-2'}>
                        <ArrowLeftIcon className="h-4 w-4 shrink-0" /><span className="truncate">{business.name}</span>
                    </Link>
                    <h1 className="mt-2 text-3xl font-semibold tracking-tight sm:text-4xl">Business Knowledge</h1>
                    <p className="mt-2 text-sm leading-6 text-slate-600">
                        Choose what each agent can see. Agents use shared notes and documents to tailor recommendations in new reports.
                        {studioUrl && ' The Ad Creative Producer uses them for new copy and images.'}
                    </p>
                </div>
                {studioUrl && <Link className={BUTTON} href={studioUrl}><PaintBrushIcon className="h-4 w-4" />Open Creative Studio</Link>}
            </header>
            {flash.success && <p role="status" className="mb-4 rounded-lg bg-emerald-50 p-3 text-sm text-emerald-900">{flash.success}</p>}
            {!dialog && (flash.error || errors.cloud) && <p role="alert" className="mb-4 rounded-lg bg-red-50 p-3 text-sm text-red-900">{flash.error || errors.cloud}</p>}
            <div className={'grid items-start gap-5' + (agents.length ? ' lg:grid-cols-[minmax(0,1fr)_22rem]' : '')}>
                <section className={panel}>
                    <h2 className="text-lg font-semibold tracking-tight">Sources · {sources.length}</h2>
                    <div className="my-4 flex flex-wrap gap-2">
                        {Object.entries(kinds).map(([kind, { label, icon: Icon }]) => <button key={kind} className={BUTTON} onClick={() => open({ kind })}>
                            <Icon className="h-4 w-4" />{label}
                        </button>)}
                    </div>
                    {!agents.length && <p className="mb-4 rounded-xl bg-stone-50 p-4 text-sm leading-6 text-slate-700">
                        Your agents may be paused or unassigned. Save private drafts now. Once an agent is available,
                        edit a draft, select the agent and turn on <strong>Enable for new work</strong> to share it.
                    </p>}
                    {!!cloud.length && <CloudConnections cloud={cloud} open={open} />}
                    <details className="mb-4 text-sm leading-6 text-slate-600">
                        <summary className="cursor-pointer font-medium text-brand-darker">
                            {cloud.length ? 'How to upload a one-time copy' : 'Using Notion, Google Drive or OneDrive?'}
                        </summary>
                        <p className="mt-2">Export a Notion page as Markdown or PDF. If you get a ZIP, extract the .md or .pdf file first.
                            From Google Drive or OneDrive, save a document as a PDF with selectable text or a spreadsheet as CSV.</p>
                        <p className="mt-1">Choose Upload document and select a file up to 5 MB. Each upload is a snapshot. Changes don’t sync automatically.
                            To update a file, choose Edit and replace it.</p>
                    </details>
                    {!sources.length ? <div className="mt-5 rounded-xl border border-dashed border-stone-300 px-5 py-10 text-center">
                        <BookOpenIcon className="mx-auto h-8 w-8 text-brand-darker" />
                        <h3 className="mt-3 font-semibold">Start with your brand voice</h3>
                        <p className="mx-auto mt-2 max-w-sm text-sm leading-6 text-slate-600">Add a short note for rules to include directly. Upload longer guides for agents to search, or add a rate with dates and terms.</p>
                    </div> : <ul className="divide-y divide-stone-200 border-t border-stone-200">
                        {sources.map((source) => <Source key={source.uuid} source={source} agents={agents} open={open} onSync={track} syncing={syncing(source)}
                            category={categories.find((category) => category.key === source.category)?.label ?? source.category} />)}
                    </ul>}
                </section>
                {!!agents.length && <ContextPreview agents={agents} preview={preview} url={urls.preview} sources={sources} />}
            </div>
        </div>
        {provider && <CloudDialog key={[business.uuid, provider.key, provider.connection].join(':')} provider={provider}
            agents={agents} categories={categories} close={close} />}
        {changed ? <StudioDialog title="Source changed" close={close}>
            <p role="alert" className="text-sm leading-6">Another change was saved or this source was deleted. Close and reopen the source to review the latest version.</p>
        </StudioDialog> : dialog && !dialog.provider && (dialog.remove ? <DeleteSource source={dialog.source} close={close} />
            : <KnowledgeDialog {...dialog} agents={agents} categories={categories} store={urls.store} close={close} />)}
    </AgentLayout>;
}
