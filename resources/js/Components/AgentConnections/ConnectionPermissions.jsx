import { useId, useState } from 'react';
import { CHECKBOX } from '@/Components/CreativeStudio/StudioControls';
import AgentSelection from './AgentSelection';

export function accessLabel(canInvestigate, canCreate) {
    if (canCreate) return canInvestigate ? 'Reports, investigations & Creative Studio' : 'Reports & Creative Studio';
    return canInvestigate ? 'Reports & investigations' : 'Read-only access';
}

export function ConnectionAccess({ canInvestigate, canCreate }) {
    return <span className={'inline-block rounded-full px-2.5 py-1 text-xs font-semibold '
        + (canInvestigate || canCreate ? 'bg-brand-tint-10 text-brand-darker' : 'bg-stone-100 text-slate-700')}>
        {accessLabel(canInvestigate, canCreate)}
    </span>;
}

function Permission({ checked, onChange, disabled, title, children }) {
    const hint = useId();
    return <div className={'rounded-xl border p-4 text-sm leading-6 '
        + (checked ? 'border-brand-dark bg-brand-tint-10' : 'border-stone-200')}>
        <label className="flex items-start gap-3 font-semibold text-slate-950">
            <input type="checkbox" className={CHECKBOX + ' mt-1 shrink-0'} aria-describedby={hint}
                checked={checked} disabled={disabled} onChange={(event) => onChange(event.target.checked)} />
            {title}
        </label>
        <p id={hint} className="mt-1 pl-7 text-slate-700">{children}</p>
    </div>;
}

// Keep OAuth and personal tokens on the same explicit, per-assignment consent path.
export function useConnectionPermissions(options = [], investigationRequested = true, creativeRequested = true) {
    const [selected, setSelected] = useState([]);
    const [allowRuns, setAllowRuns] = useState(false);
    const [allowStudio, setAllowStudio] = useState(false);
    const agents = options.map(({ uuid }) => uuid).filter((uuid) => selected.includes(uuid));
    const producer = creativeRequested && options.find(agent => agent.studio);
    const producerSelected = producer && agents.includes(producer.uuid);
    const canInvestigate = investigationRequested && !!agents.length && allowRuns;
    const canCreate = !!producerSelected && allowStudio;

    function select(ids) {
        setSelected(ids);
        if (!ids.length) setAllowRuns(false);
        if (!producer || !ids.includes(producer.uuid)) setAllowStudio(false);
    }

    return {
        agents, canInvestigate, canCreate, select,
        fields: { options, agents, select, investigationRequested, canInvestigate, setAllowRuns,
            producer, producerSelected, canCreate, setAllowStudio },
    };
}

export default function ConnectionPermissions({ options, agents, select, pending, investigationRequested, canInvestigate,
    setAllowRuns, producer, producerSelected, canCreate, setAllowStudio }) {
    return <>
        <AgentSelection options={options} selected={agents} pending={pending} setSelected={select} />
        {investigationRequested && <Permission title="Allow Marketing Manager investigations" checked={canInvestigate}
            onChange={setAllowRuns} disabled={pending || !agents.length}>
            Your AI app can start work with the selected active agents. Runs may use credits and create drafts.
            Your usual approvals apply. The app can’t publish or change ads.
            Questions appear in the business workspace. Other apps with access to these agents can read their new reports.
        </Permission>}
        {producer && <Permission title="Allow Creative Studio" checked={canCreate} onChange={setAllowStudio}
            disabled={pending || !producerSelected}>
            {!producerSelected && 'Select Ad Creative Producer to enable this option. '}
            Your AI app can read private image previews, captions and reviewer feedback from the Studio library.
            It can generate and revise private drafts using your credits. The image provider receives the brief and any reference images.
            You choose reviewers and confirm sharing in SiteToSpend. The app can’t publish.
        </Permission>}
    </>;
}
