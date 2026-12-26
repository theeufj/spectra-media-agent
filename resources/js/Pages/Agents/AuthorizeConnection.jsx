import { useState } from 'react';
import { Head, router, usePage } from '@inertiajs/react';
import InvestigationPermission, { ConnectionAccess } from '@/Components/AgentConnections/InvestigationPermission';
import AgentLayout from '@/Layouts/AgentLayout';
import { FIELD, SUBMIT } from '@/Components/Forms';
import AgentSelection from '@/Components/AgentConnections/AgentSelection';
import { BUTTON, Errors } from '@/Components/CreativeStudio/StudioControls';

function Consent({ client, redirectUri, businesses, action, requestId, investigationRequested = false }) {
    const { auth, errors = {} } = usePage().props;
    const provider = client === 'Claude' ? 'Anthropic' : client === 'ChatGPT' ? 'OpenAI' : null;
    const [businessId, setBusinessId] = useState(businesses.length === 1 ? businesses[0].uuid : '');
    const [selected, setSelected] = useState([]);
    const [allowRuns, setAllowRuns] = useState(false);
    const canInvestigate = investigationRequested && allowRuns;
    const [pending, setPending] = useState(false);
    const business = businesses.find(({ uuid }) => uuid === businessId);
    const available = business?.agents.map(({ uuid }) => uuid) ?? [];
    const agents = available.filter((uuid) => selected.includes(uuid));

    function decide(decision) {
        if (pending || (decision === 'allow' && !agents.length)) return;
        setPending(true);
        router.post(action, {
            request_id: requestId, decision,
            ...(decision === 'allow' && { business: business.uuid, agents }),
            ...(decision === 'allow' && investigationRequested && { can_investigate: canInvestigate }),
        }, { onFinish: () => setPending(false) });
    }

    return <section className="mx-auto w-full max-w-2xl rounded-2xl border border-stone-200 bg-white p-5 shadow-sm sm:p-8">
        <ConnectionAccess canInvestigate={canInvestigate} />
        <h1 className="mt-2 break-words text-3xl font-semibold tracking-tight">Connect {client} to SiteToSpend?</h1>
        {auth?.user?.email && <p className="mt-2 break-all text-sm text-slate-600">Signed in as {auth.user.email}</p>}

        <div className="my-6 space-y-5">
            <div className={'rounded-xl px-4 py-3 text-sm leading-6 ' + (provider ? 'bg-stone-50' : 'bg-amber-50 text-amber-950')}>
                <p className="font-semibold">{provider ? provider + ' return address' : 'Unverified app'}</p>
                <code dir="ltr" className="block break-all text-xs leading-5">{redirectUri}</code>
                {!provider && <p className="mt-2">Only allow access if you started this connection and recognise the return address above.</p>}
            </div>
            {!businesses.length ? <p role="alert" className="rounded-xl bg-amber-50 p-4 text-sm text-amber-950">
                You need to own a business with an assigned agent to connect. Check that you’re signed in with the right account.
            </p> : businesses.length === 1 ? <div className="rounded-xl bg-stone-50 px-4 py-3">
                <p className="text-xs font-medium text-slate-600">Business</p>
                <p className="break-words font-semibold">{businesses[0].name}</p>
            </div> : <label className="block text-sm font-semibold">Business
                <select className={FIELD + ' mt-1.5 font-normal'} value={businessId} disabled={pending}
                    onChange={(event) => { setBusinessId(event.target.value); setSelected([]); setAllowRuns(false); }}>
                    <option value="">Choose a business</option>
                    {businesses.map((entry) => <option key={entry.uuid} value={entry.uuid}>{entry.name}</option>)}
                </select>
            </label>}

            {business && <AgentSelection options={business.agents} selected={agents} pending={pending}
                setSelected={(ids) => { setSelected(ids); if (!ids.length) setAllowRuns(false); }} />}
            {business && investigationRequested && <InvestigationPermission checked={canInvestigate}
                onChange={setAllowRuns} disabled={pending || !agents.length} />}

            <div className="space-y-2 break-words text-sm leading-6 text-slate-700">
                <p>For up to 90 days, {provider && provider + '’s '}{client} can read the business name and the selected agents’ names, roles,
                    status, work history and completed reports, including future reports.</p>
                <p>Reports may include totals from Google Analytics, Search Console, Tag Manager and other connected tools.
                    Generated text may reflect your Business Knowledge. Only share reports you’re authorised to send to {provider || 'this app'}.</p>
                <p>This connection can’t read credentials, open source files, see private guidance, {canInvestigate ? '' : 'run agents, '}approve work or change your accounts.</p>
                <p>You can revoke access in Connect your AI at any time. The app may keep information it has already received.</p>
            </div>
            <Errors errors={errors} />
        </div>

        <div className="grid gap-3 border-t border-stone-200 pt-5 sm:grid-cols-[1fr_2fr]">
            <button type="button" className={BUTTON} disabled={pending} onClick={() => decide('deny')}>Deny access</button>
            <button type="button" className={SUBMIT} disabled={pending || !agents.length} onClick={() => decide('allow')}>
                {canInvestigate ? 'Allow reports and investigations' : 'Allow read-only access'}
            </button>
        </div>
    </section>;
}

export default function AuthorizeConnection(props) {
    return <AgentLayout account>
        <Head title={'Connect ' + props.client} />
        <Consent key={props.requestId} {...props} />
    </AgentLayout>;
}
