import { CHECKBOX, LINK } from '@/Components/CreativeStudio/StudioControls';

export default function AgentSelection({ options, selected, setSelected, pending }) {
    const available = options.map(({ uuid }) => uuid);
    const all = selected.length === available.length;
    if (!available.length) return <p role="status" className="text-sm text-slate-600">This business has no agents to share.</p>;

    return <fieldset disabled={pending}>
        <legend className="sr-only">Choose agents</legend>
        <div className="mb-2 flex items-center justify-between gap-3">
            <p className="text-sm font-semibold" aria-live="polite">{selected.length} of {available.length} selected</p>
            <button type="button" className={LINK + ' min-h-10'} onClick={() => setSelected(all ? [] : available)}>
                {all ? 'Clear selection' : 'Select all'}
            </button>
        </div>
        <div className="grid gap-2 sm:grid-cols-2">
            {options.map((agent) => <label key={agent.uuid}
                className={'flex min-h-11 cursor-pointer items-center gap-3 rounded-lg border px-3 py-2.5 text-sm font-medium '
                    + (selected.includes(agent.uuid) ? 'border-brand-dark bg-brand-tint-10' : 'border-stone-200 hover:bg-stone-50')}>
                <input type="checkbox" className={CHECKBOX + ' shrink-0'} checked={selected.includes(agent.uuid)}
                    onChange={(event) => setSelected(event.target.checked ? [...selected, agent.uuid] : selected.filter((id) => id !== agent.uuid))} />
                <span className="min-w-0 break-words">{agent.name}</span>{' '}
                {agent.status !== 'active' && <span className="ml-auto text-xs capitalize text-slate-600">{agent.status}</span>}
            </label>)}
        </div>
    </fieldset>;
}
