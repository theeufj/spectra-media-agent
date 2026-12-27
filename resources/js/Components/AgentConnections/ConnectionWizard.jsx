import { useRef, useState } from 'react';
import {
    ArrowTopRightOnSquareIcon, ChatBubbleLeftRightIcon, CheckCircleIcon, ChevronRightIcon,
    ClipboardDocumentIcon, CodeBracketIcon, SparklesIcon, Squares2X2Icon,
} from '@heroicons/react/24/outline';
import { BUTTON, LINK } from '@/Components/CreativeStudio/StudioControls';
import { FIELD, SUBMIT } from '@/Components/Forms';
import ConfigurationDownload from './ConfigurationDownload';
import PersonalToken from './PersonalToken';
import { accessLabel, ConnectionAccess } from './ConnectionPermissions';

const apps = {
    chatgpt: { label: 'ChatGPT', icon: ChatBubbleLeftRightIcon, link: 'https://chatgpt.com/plugins', page: 'ChatGPT Plugins' },
    claude: { label: 'Claude', icon: SparklesIcon, link: 'https://claude.ai/customize/connectors', page: 'Claude Connectors' },
    vscode: { label: 'VS Code', icon: CodeBracketIcon },
    generic: { label: 'Other apps', icon: Squares2X2Icon },
};

function ServerAddress({ endpoint }) {
    const field = useRef(null);
    const [status, setStatus] = useState('');

    async function copy() {
        try {
            await navigator.clipboard.writeText(endpoint);
            setStatus('Server URL copied.');
        } catch {
            field.current?.focus();
            field.current?.select();
            setStatus('Copy the selected URL manually.');
        }
    }

    return <div className="rounded-xl bg-stone-50 p-3">
        <label htmlFor="mcp-url" className="font-semibold">MCP server URL</label>
        <div className="mt-2 flex flex-wrap gap-2">
            <input id="mcp-url" ref={field} readOnly value={endpoint} onFocus={(event) => event.target.select()}
                className="h-11 min-w-0 flex-[1_1_13rem] rounded-lg border-stone-300 px-2 font-mono text-xs sm:text-sm" />
            <button type="button" onClick={copy} className={BUTTON}>
                <ClipboardDocumentIcon className="h-4 w-4" />Copy URL
            </button>
        </div>
        {status && <p role="status" className="mt-2">{status}</p>}
    </div>;
}

function Setup({ app, endpoint, business, tokenUrl, next, refresh, busy, setBusy }) {
    const [mode, setMode] = useState('oauth');
    const { label, link, page } = apps[app];
    return <>
        <h2 className="text-xl font-semibold tracking-tight text-slate-950">Set up {app === 'generic' ? 'your app' : label}</h2>
        {app !== 'chatgpt' && <div role="group" aria-label="Connection method" className="flex flex-wrap gap-1 rounded-xl bg-stone-100 p-1">
            {['oauth', 'token'].map(method => <button key={method} type="button" disabled={busy} aria-pressed={method === mode}
                onClick={() => setMode(method)}
                className={'min-h-10 flex-1 whitespace-nowrap rounded-lg px-3 text-sm font-semibold ' + (method === mode ? 'bg-white text-brand-darker shadow-sm' : 'text-slate-600 hover:bg-white/60')}>
                {method === 'oauth' ? 'Sign in with OAuth' : 'Personal token'}
            </button>)}
        </div>}
        {link ? <p>Open <a href={link} target="_blank" rel="noopener noreferrer" className={LINK}>
            {page} <ArrowTopRightOnSquareIcon className="inline h-4 w-4" /></a> and choose
            {app === 'chatgpt' ? <strong> + → Add custom MCP server</strong> : <strong> Add custom connector</strong>}.
            Name it <strong>SiteToSpend</strong> and paste this URL.</p>
            : <p>Use a remote MCP connection over Streamable HTTP. Enter the URL or download a configuration file.</p>}
        <ServerAddress endpoint={endpoint} />
        {!link && <ConfigurationDownload endpoint={endpoint} mode={mode} format={app} />}
        {mode === 'oauth' ? <>
            <ol className="list-decimal space-y-2 pl-5 marker:font-semibold">
                <li>Choose <strong>OAuth</strong> and, if asked, <strong>Automatic registration (DCR)</strong>.
                    {app === 'chatgpt' && ' Create the plugin and install it.'}</li>
                <li>Connect and sign in to SiteToSpend. If there’s no sign-in prompt, select SiteToSpend in a new chat and ask it to list your agents.</li>
                <li>Check the return address, choose <strong>{business.name}</strong> and approve the agents you want to share.</li>
            </ol>
            <p>For new investigations, tick <strong>Allow Marketing Manager investigations</strong> when you connect.
                If that option is missing, check that your app requests both OAuth scopes
                {' '}<code className="text-xs">agents:read agents:investigate</code>.</p>
            {business.agents?.some(agent => agent.studio) && <p>For private drafts, select <strong>Ad Creative Producer</strong> and tick <strong>Allow Creative Studio</strong>.
                Your app needs <code className="text-xs">agents:read agents:creative</code>. Apps that support MCP Apps show image previews in the chat. Other apps return links.</p>}
            <p className="text-xs leading-5 text-slate-600">Your organisation may need to enable custom connections.</p>
            <button type="button" className={SUBMIT} onClick={() => next(null)}>I’ve connected my app</button>
        </> : <>
            <p>{app === 'claude'
                ? 'Choose API key and send it as Authorization: Bearer. Paste the token alone into Claude’s API key field.'
                : 'Use this option if your app accepts a bearer token. Keep it out of the JSON file.'}</p>
            <PersonalToken business={business} tokenUrl={tokenUrl} next={next} busy={busy} setBusy={setBusy} onCreated={refresh} />
        </>}
    </>;
}

function Verify({ app, tokenId, connections, refresh, refreshing, test, verified }) {
    const [choice, setChoice] = useState('');
    const eligible = connections.filter(entry => {
        if (!entry.testUrl) return false;
        if (tokenId) return entry.uuid === tokenId;
        if (entry.type !== 'oauth') return false;
        return apps[app].link ? entry.client === apps[app].label : !['Claude', 'ChatGPT'].includes(entry.client);
    });
    const connection = eligible.find(entry => entry.uuid === choice) ?? eligible[0];
    return <>
        <h2 className="text-xl font-semibold tracking-tight text-slate-950">Check your connection</h2>
        {refreshing ? <p role="status">Checking approved connections…</p> : !connection ? <>
            <p role="status">No matching connection yet. Finish setup in your app and approve access to this business, then check again.</p>
            <button type="button" className={BUTTON} onClick={refresh}>Check again</button>
        </> : <>
            {eligible.length > 1 && <label className="block font-semibold">Choose a connection
                <select className={FIELD + ' mt-1'} value={connection.uuid} onChange={event => setChoice(event.target.value)}>
                    {eligible.map(entry => <option key={entry.uuid} value={entry.uuid}>
                        {entry.client} · {accessLabel(entry.can_investigate, entry.can_create)} · {new Date(entry.created_at).toLocaleString()}
                    </option>)}
                </select>
            </label>}
            <div className="rounded-xl bg-stone-50 p-4">
                <p className="break-words font-semibold">{connection.client}</p>
                <ConnectionAccess canInvestigate={connection.can_investigate} canCreate={connection.can_create} />
                <p>{connection.agents.join(' · ') || 'No eligible agents'}</p>
            </div>
            {verified === connection.uuid
                ? <p role="status" className="flex items-center gap-2 font-semibold text-emerald-800">
                    <CheckCircleIcon className="h-5 w-5" />Your app successfully listed your agents.</p>
                : <p>Start a test, then send the suggested prompt in your AI app. You can repeat this check from Approved connections.</p>}
            <button type="button" className={SUBMIT} onClick={() => test(connection)}>Test connection</button>
        </>}
    </>;
}

export default function ConnectionWizard({ business, endpoint, tokenUrl, connections, refresh, refreshing, test, verified }) {
    const [app, setApp] = useState(null);
    const [busy, setBusy] = useState(false);
    const [check, setCheck] = useState(false);
    const [tokenId, setTokenId] = useState(null);
    const step = !app ? 0 : check ? 2 : 1;

    function next(id) {
        setTokenId(id);
        setCheck(true);
        refresh();
    }

    return <div className="space-y-4 break-words text-sm leading-6 text-slate-700">
        <ol className="flex gap-2 border-b border-stone-200 pb-4" aria-label="Setup steps">
            {['Choose app', 'Set up', 'Test'].map((label, index) => <li key={label} aria-current={step === index ? 'step' : undefined}
                className={'flex flex-1 items-center gap-1.5 text-xs font-semibold sm:text-sm ' + (step >= index ? 'text-brand-darker' : 'text-slate-500')}>
                <span className={'grid h-6 w-6 shrink-0 place-items-center rounded-full ' + (step >= index ? 'bg-brand-dark text-white' : 'bg-stone-100')}>{index + 1}</span>
                {label}
            </li>)}
        </ol>
        {!app ? <>
            <h2 className="text-xl font-semibold tracking-tight text-slate-950">Which app do you use?</h2>
            <div className="grid gap-3 sm:grid-cols-2">
                {Object.entries(apps).map(([id, { label, icon: Icon }]) => <button type="button" key={id}
                    className="flex min-h-20 items-center gap-2 rounded-xl border border-stone-200 px-4 text-left text-base font-semibold text-slate-950 hover:border-brand-dark hover:bg-brand-tint-10"
                    onClick={() => setApp(id)}>
                    <Icon className="h-6 w-6 shrink-0 text-brand-darker" />{label}
                    <ChevronRightIcon className="ml-auto h-4 w-4 text-slate-500" />
                </button>)}
            </div>
            <p>Need a configuration file? Choose VS Code or Other apps to download JSON.</p>
            <p className="border-t border-stone-200 pt-4">Connections are read-only by default. To add investigations or Creative Studio, reconnect your app or create a new personal token and approve the extra access.</p>
        </> : <>
            {check
                ? <Verify {...{ app, tokenId, connections, refresh, refreshing, test, verified }} />
                : <Setup {...{ app, endpoint, business, tokenUrl, next, refresh, busy, setBusy }} />}
            <button type="button" disabled={busy} className={LINK + ' min-h-10'} onClick={() => { setApp(null); setCheck(false); }}>
                {check ? 'Connect another app' : 'Choose another app'}
            </button>
        </>}
    </div>;
}
